<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Mapping;

use PHPStan\PhpDocParser\Parser\PhpDocParser;
use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Definition\Attribute\Validate;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ExprBuilder;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\NumericNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Loader\ParamConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\TypedConfigExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeMismatch;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

/**
 * Derives a configuration tree from a class, and creates instances of the class from processed configurations.
 *
 * @template T of object
 */
final class ConfigClass
{
    private const SCALARS = [TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE, TypeIdentifier::INT, TypeIdentifier::FLOAT, TypeIdentifier::STRING];

    /**
     * @var array<class-string, list<Member>>
     */
    private static array $members = [];

    /**
     * @var array<class-string, list<array{string, list<string>}>>
     */
    private static array $validators = [];
    private static TypeResolver $typeResolver;

    /**
     * @var \WeakMap<object, array{string, array<array-key, mixed>, array<string, string>, 3?: \WeakReference<object>, 4?: list<array-key>}>|null The path and the processed configuration of each instance that hydrate() creates, why its uninitialized properties are unknown, and its root instance with the property path from it
     */
    private static ?\WeakMap $instances = null;

    /**
     * @var (\Closure(string): mixed)|null Resolves the parameters that a default of the tree names, while hydrate() runs
     */
    private static ?\Closure $parameterResolver = null;

    /**
     * @var array<class-string, true>
     */
    private array $classesBeingConfigured = [];

    /**
     * @param class-string<T>                                                                      $class
     * @param array<class-string, array<string, class-string|\Closure(ArrayNodeDefinition): void>> $types         The classes registered for each interface that a #[Node(types: ...)] names alone, by key, or the callbacks that define the sections no class describes
     * @param bool                                                                                 $canBeDisabled Whether the root node can be disabled, which makes hydrate() return null
     */
    public function __construct(
        private readonly string $class,
        private readonly array $types = [],
        private readonly bool $canBeDisabled = false,
    ) {
    }

    /**
     * Returns the class that the public loadConfig() method of a subject implementing TypedConfigExtensionInterface receives first, if it receives a configuration.
     *
     * @return self<object>|null
     */
    public static function ofSubject(object $subject): ?self
    {
        if (!$subject instanceof TypedConfigExtensionInterface) {
            return null;
        }

        if (!method_exists($subject, 'loadConfig') || !($method = new \ReflectionMethod($subject, 'loadConfig'))->isPublic() || $method->isStatic()) {
            throw new \LogicException(\sprintf('The "%s" class implements "%s", so it must declare a public non-static "loadConfig()" method.', $subject::class, TypedConfigExtensionInterface::class));
        }

        if (!$parameter = $method->getParameters()[0] ?? null) {
            return null;
        }

        $type = $parameter->getType();

        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            throw new \LogicException(\sprintf('The first parameter of "%s::loadConfig()" must be typed with the configuration class.', $subject::class));
        }

        // a bundle without configuration asks only for the objects that load services, and a nullable one can be disabled
        return \in_array($type->getName(), [ContainerConfigurator::class, ContainerBuilder::class], true) ? null : new self($type->getName(), canBeDisabled: $type->allowsNull());
    }

    /**
     * @return class-string<T>
     */
    public function getClass(): string
    {
        return $this->class;
    }

    /**
     * @return TreeBuilder<'array'>
     */
    public function createTreeBuilder(string $name): TreeBuilder
    {
        $treeBuilder = new TreeBuilder($name);
        $this->configure($treeBuilder->getRootNode());

        return $treeBuilder;
    }

    /**
     * Creates an array node to append to a tree that is not derived from a class.
     */
    public function createNode(string $name): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition($name);
        $this->configure($node);

        return $node;
    }

    /**
     * Adds to the node the children derived from the members of the class.
     */
    public function configure(ArrayNodeDefinition $node): void
    {
        if ($this->canBeDisabled) {
            $node->canBeDisabled();
        }

        $this->configureClass($node, $this->class, [], !$this->canBeDisabled, toggled: $this->canBeDisabled);
    }

    /**
     * Creates an instance of the class from a processed configuration; an instance whose members env vars give is created without its constructor, and leaves them uninitialized.
     *
     * @param string                         $path              The path of the processed configuration, for error messages
     * @param (\Closure(string): mixed)|null $resolveParameters Resolves the parameters that a default of the tree names, for the members that cannot hold the string naming them
     *
     * @return T|null Null when the root node is disabled
     *
     * @throws InvalidConfigurationException when the configuration cannot fill the class
     */
    public function hydrate(array $config, string $path = '', ?\Closure $resolveParameters = null): ?object
    {
        if ($this->canBeDisabled && false === ($config['enabled'] ?? true)) {
            return null;
        }

        $previous = self::$parameterResolver;
        self::$parameterResolver = $resolveParameters;

        try {
            $object = $this->hydrateClass($this->class, $config, $path);
        } finally {
            self::$parameterResolver = $previous;
        }

        self::trackRoot($object, \WeakReference::create($object), []);

        return $object;
    }

    /**
     * Walks a processed configuration as hydrate() does, but lets env placeholders through and creates each object with $instantiate, as well as the call to ConfigLeaf that converts and checks a leaf an env var gives.
     *
     * @param \Closure(class-string, array<array-key, mixed>, bool, array{class-string, string}|null, list<array{string, array<string, mixed>}>): object $instantiate Receives the class, the values by member name or the arguments by position, whether they are arguments rather than properties, the static method that creates the object instead of its constructor, and the #[Validate] methods to call once the object is created, with their arguments by name, as env vars give some of them
     */
    public function map(array $config, \Closure $instantiate, string $path = ''): ?object
    {
        if ($this->canBeDisabled && false === ($config['enabled'] ?? true)) {
            return null;
        }

        return $this->hydrateClass($this->class, $config, $path, $instantiate);
    }

    /**
     * Turns an instance into the configuration it stands for, every member it holds, or a Partial into the members it states.
     *
     * @param T|Partial<T> $config
     *
     * @throws InvalidConfigurationException when the object does not match its configuration class
     */
    public function toArray(object $config): array
    {
        $class = $config instanceof Partial ? $config->class : $config::class;

        if (!is_a($class, $this->class, true)) {
            throw new \InvalidArgumentException(\sprintf('Expected an instance of "%s" or a partial one, got "%s".', $this->class, $config instanceof Partial ? 'Partial<'.$class.'>' : get_debug_type($config)));
        }

        return $config instanceof Partial ? $this->exportPartial($config) : $this->exportObject($config);
    }

    /**
     * @param class-string               $class
     * @param list<array<string, mixed>> $defaults   The defaults of members that the node holding the class sets, by priority, over the ones of the class
     * @param string|null                $keyFromMap The key of the member that the hydration fills with the key of the map holding the instance
     * @param bool                       $toggled    Whether the node already has the "enabled" child of a section that can be enabled or disabled
     */
    private function configureClass(ArrayNodeDefinition $node, string $class, array $defaults, bool $requirable, ?string $keyFromMap = null, bool $toggled = false): void
    {
        if (isset($this->classesBeingConfigured[$class])) {
            throw new \LogicException(\sprintf('The configuration class "%s" cannot contain itself: a configuration tree is finite.', $class));
        }

        $this->classesBeingConfigured[$class] = true;

        try {
            foreach (self::getMembers($class) as $member) {
                if ($toggled && 'enabled' === $member->key) {
                    continue;
                }

                $this->appendMember($node, $class, $member, $defaults, $requirable && $member->key !== $keyFromMap);
            }

            self::applyClassAttribute($node, $class);
            // a wrong validation method is reported with the tree rather than with the first configuration it would check
            self::getValidators($class);
        } finally {
            unset($this->classesBeingConfigured[$class]);
        }
    }

    /**
     * @param list<array<string, mixed>> $defaults
     */
    private function appendMember(ArrayNodeDefinition $parent, string $class, Member $member, array $defaults, bool $requirable): void
    {
        [$hasDefault, $default] = self::getDefault($member, $defaults);

        if (null !== $member->node?->definition) {
            $this->appendDefinedMember($parent, $class, $member, $hasDefault, $default, $requirable);

            return;
        }

        if ($member->node?->inline) {
            $this->appendInlineMember($parent, $class, $member, $hasDefault, $default);

            return;
        }

        $type = $member->type;
        $nullable = $type instanceof NullableType;
        $innerType = $nullable ? $type->getWrappedType() : $type;
        $children = $parent->children();

        if ($this->appendTypedMember($children, $class, $member, $innerType, $hasDefault, $default, $requirable)) {
            return;
        }

        if ($innerType instanceof ObjectType && !$innerType instanceof EnumType) {
            $objectClass = $innerType->getClassName();
            $node = $children->arrayNode($member->key);
            $sectionDefaults = self::getSectionDefaults($member, $defaults, $class);

            // a section takes the defaults of its class, so that only the members its class requires are required
            if (!$nullable) {
                $this->configureClass($node, $objectClass, $sectionDefaults, $requirable);
                $node->addDefaultsIfNotSet();
            } else {
                // the members are checked when the section is enabled, as a disabled section is finalized with its defaults
                self::resolveEnabledByDefault($member, $class) ? $node->canBeDisabled() : $node->canBeEnabled();
                $this->configureClass($node, $objectClass, $sectionDefaults, false, toggled: true);
            }

            self::applyNodeAttribute($node, $member, $class);

            return;
        }

        if ($innerType instanceof CollectionType) {
            $node = $children->arrayNode($member->key, $member->node?->singular);
            $this->configurePrototype($node, $innerType, $member, $class);
        } else {
            $node = self::createLeaf($children, $member->key, $innerType, $member) ?? throw self::createUnmappableTypeException($class, $member);
        }

        if ($hasDefault) {
            $node->defaultValue(self::describeMemberValue($member, $default));
        } elseif ($requirable) {
            $node->isRequired();
        }

        self::applyNodeAttribute($node, $member, $class);
    }

    /**
     * Returns the default of a member in the tree: the one that a node holding its class sets, else its own.
     *
     * @param list<array<string, mixed>> $defaults
     *
     * @return array{bool, mixed}
     */
    private static function getDefault(Member $member, array $defaults): array
    {
        foreach ($defaults as $sectionDefaults) {
            if (\array_key_exists($member->key, $sectionDefaults)) {
                return [true, $sectionDefaults[$member->key]];
            }
        }

        return [$member->hasDefault, $member->default];
    }

    /**
     * Returns the defaults of the members of a section, the ones that the nodes holding it set first, then its own.
     *
     * @param list<array<string, mixed>> $defaults
     *
     * @return list<array<string, mixed>>
     */
    private static function getSectionDefaults(Member $member, array $defaults, string $class): array
    {
        $type = $member->type instanceof NullableType ? $member->type->getWrappedType() : $member->type;
        $keys = array_column(self::getMembers($type->getClassName()), 'key', 'key');
        $sectionDefaults = [];

        foreach ([...$defaults, [$member->key => $member->default]] as $parentDefaults) {
            if (!\array_key_exists($member->key, $parentDefaults)) {
                continue;
            }

            if (!\is_array($sectionDefault = $parentDefaults[$member->key])) {
                throw new \LogicException(\sprintf('The default of the section "%s::$%s" must be an array of the defaults of its members, "%s" given.', $class, $member->name, get_debug_type($sectionDefault)));
            }

            if ($unknown = array_diff_key($sectionDefault, $keys)) {
                throw new \LogicException(\sprintf('The default of the section "%s::$%s" sets "%s", which is no key of "%s": "%s".', $class, $member->name, implode('", "', array_keys($unknown)), $type->getClassName(), implode('", "', $keys)));
            }

            $sectionDefaults[] = $sectionDefault;
        }

        return $sectionDefaults;
    }

    /**
     * Tells whether a nullable section is enabled when no configuration sets it, which it is not unless its node says so.
     */
    private static function resolveEnabledByDefault(Member $member, string $class): bool
    {
        $enabledByDefault = $member->node?->enabledByDefault ?? false;

        if (\is_bool($enabledByDefault)) {
            return $enabledByDefault;
        }

        $subject = \sprintf('%s::$%s', $class, $member->name);
        $enabled = self::resolveHook($enabledByDefault, $class, $subject)[0]();

        return \is_bool($enabled) ? $enabled : throw new \LogicException(\sprintf('The "enabledByDefault" hook of "%s" must return a bool, "%s" returned.', $subject, get_debug_type($enabled)));
    }

    /**
     * @param Refinement|null $refinement The refinement of the collection, the one of the member by default
     */
    private function configurePrototype(ArrayNodeDefinition $node, CollectionType $type, ?Member $member, string $class, ?Refinement $refinement = null): void
    {
        $valueType = $type->getCollectionValueType();
        $keyAttribute = $member?->node?->keyAttribute;
        $itemRefinement = ($refinement ?? $member?->refinement)?->items;
        $prototype = null;

        if ($valueType instanceof NullableType) {
            $valueType = $valueType->getWrappedType();
        }

        if (!$type->isList()) {
            // the keys of a map are data, not names of options
            $node->normalizeKeys(false);
        }

        if (null !== $keyAttribute) {
            if ($type->isList()) {
                throw new \LogicException(\sprintf('The member "%s::$%s" names the key attribute "%s", but only a map has keys.', $class, $member->name, $keyAttribute));
            }

            // an item that declares the key attribute keeps it, and gets it from the key of the map when it does not set it
            $node->useAttributeAsKey($keyAttribute, !self::declaresKey($valueType, $keyAttribute));
        }

        if (null !== $member?->node?->types && self::isClassType($valueType)) {
            $this->configureVariants($node->arrayPrototype(), $valueType, $member, $class, null, true);
        } elseif (null !== $factory = self::getValueFactory($valueType, $member?->node)) {
            $prototype = $node->prototype($factory[1]);
        } elseif ($valueType instanceof ArrayShapeType) {
            $this->configureShape($node->arrayPrototype(), $valueType, [], $class, $member?->name ?? '');
        } elseif ($valueType instanceof ObjectType && !$valueType instanceof EnumType) {
            $this->configureClass($node->arrayPrototype(), $valueType->getClassName(), [], true, $keyAttribute);
        } elseif ($valueType instanceof CollectionType) {
            $this->configurePrototype($prototype = $node->arrayPrototype(), $valueType, null, $class, $itemRefinement);
        } elseif (null !== $values = $itemRefinement?->values) {
            $prototype = $node->enumPrototype()->values($values);
        } elseif ($valueType instanceof EnumType) {
            $node->enumPrototype()->enumFqcn($valueType->getClassName());
        } elseif ($valueType instanceof BuiltinType && TypeIdentifier::MIXED === $valueType->getTypeIdentifier()) {
            $node->variablePrototype();
        } elseif ($valueType instanceof BuiltinType && \in_array($identifier = $valueType->getTypeIdentifier(), self::SCALARS, true)) {
            $prototype = $node->prototype(match ($identifier) {
                TypeIdentifier::INT => 'integer',
                TypeIdentifier::FLOAT => 'float',
                TypeIdentifier::STRING => 'string',
                default => 'boolean',
            });
        } elseif (self::isScalarUnion($valueType)) {
            $prototype = $node->scalarPrototype();
        } elseif (self::isVariableUnion($valueType)) {
            self::validateVariable($node->variablePrototype(), $type->getCollectionValueType());
        } else {
            throw new \LogicException(\sprintf('The type "%s" of the items of "%s::$%s" cannot be mapped to a configuration node.', $valueType, $class, $member?->name));
        }

        if ($prototype && $itemRefinement) {
            self::applyRefinement($prototype, $itemRefinement);
        }
    }

    private static function declaresKey(Type $type, string $key): bool
    {
        if (!$type instanceof ObjectType || $type instanceof EnumType) {
            return false;
        }

        foreach (self::getMembers($type->getClassName()) as $member) {
            if ($key === $member->key) {
                return true;
            }
        }

        return false;
    }

    private static function createLeaf(NodeBuilder $children, string $key, Type $type, ?Member $member = null): ?NodeDefinition
    {
        if (null !== $values = $member?->node?->values ?? $member?->refinement?->values) {
            return $children->enumNode($key)->values($values);
        }

        if ($type instanceof EnumType) {
            return $children->enumNode($key)->enumFqcn($type->getClassName());
        }

        if (self::isScalarUnion($type)) {
            return $children->scalarNode($key);
        }

        if (self::isVariableUnion($type)) {
            return self::validateVariable($children->variableNode($key), $member?->type ?? $type);
        }

        if (!$type instanceof BuiltinType) {
            return null;
        }

        return match ($type->getTypeIdentifier()) {
            TypeIdentifier::STRING => $children->stringNode($key),
            TypeIdentifier::INT => $children->integerNode($key),
            TypeIdentifier::FLOAT => $children->floatNode($key),
            TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE => $children->booleanNode($key),
            TypeIdentifier::MIXED => $children->variableNode($key),
            default => null,
        };
    }

    private static function applyNodeAttribute(NodeDefinition $node, Member $member, string $class): void
    {
        if ($member->refinement) {
            self::applyRefinement($node, $member->refinement);
        }

        if (!$attribute = $member->node) {
            return;
        }

        if (null !== $attribute->info) {
            $node->info($attribute->info);
        }

        if (null !== $attribute->example) {
            $node->example($attribute->example);
        }

        if (null !== $attribute->docUrl) {
            $node->docUrl($attribute->docUrl);
        }

        if ($attribute->resolvesAtCompileTime) {
            $node->resolvesAtCompileTime();
        }

        if ($attribute->cannotBeEmpty) {
            $node->cannotBeEmpty();
        }

        if (null !== $attribute->min || null !== $attribute->max) {
            if (!$node instanceof NumericNodeDefinition) {
                throw new \LogicException(\sprintf('Only a number can have a minimum or a maximum, but "%s::$%s" is of type "%s".', $class, $member->name, $member->type));
            }

            if (null !== $attribute->min) {
                $node->min($attribute->min);
            }

            if (null !== $attribute->max) {
                $node->max($attribute->max);
            }
        }

        if (null !== $deprecated = $attribute->deprecated) {
            $node->setDeprecated(...$deprecated);
        }

        if (!$attribute->deepMerging) {
            if (!$node instanceof ArrayNodeDefinition) {
                throw new \LogicException(\sprintf('Only a list, a map or a class can merge several configurations, but "%s::$%s" is of type "%s".', $class, $member->name, $member->type));
            }

            $node->performNoDeepMerging();
        }

        if ($attribute->acceptAndWrap) {
            if (!$node instanceof ArrayNodeDefinition) {
                throw new \LogicException(\sprintf('Only a list, a map or a class can accept and wrap other types, but "%s::$%s" is of type "%s".', $class, $member->name, $member->type));
            }

            $node->acceptAndWrap($attribute->acceptAndWrap, $attribute->wrapKey);
        }

        self::applyHooks($node, $attribute, $class, $member->name);
    }

    /**
     * Appends the node that the definition hook of a member returns; the member still decides the default and how the value is hydrated.
     */
    private function appendDefinedMember(ArrayNodeDefinition $parent, string $class, Member $member, bool $hasDefault, mixed $default, bool $requirable): void
    {
        $subject = \sprintf('%s::$%s', $class, $member->name);

        if (null !== $member->node->keyAttribute) {
            throw new \LogicException(\sprintf('The member "%s" has a definition hook, which must set the key attribute of the node itself.', $subject));
        }

        [$definition] = self::resolveHook($member->node->definition, $class, $subject);
        $node = $definition($member->key);

        if (!$node instanceof NodeDefinition || $node !== ($parent->append($node)->getChildNodeDefinitions()[$member->key] ?? null)) {
            throw new \LogicException(\sprintf('The definition hook of "%s" must return a node definition named "%s", "%s" returned.', $subject, $member->key, get_debug_type($node)));
        }

        if (null !== $member->node->singular) {
            $parent->fixXmlConfig($member->node->singular, $member->key);
        }

        if (!$hasDefault) {
            if ($requirable) {
                $node->isRequired();
            }
        } elseif ($member->type instanceof ObjectType && !$member->type instanceof EnumType && null === self::getValueFactory($member->type, $member->node)) {
            // as for a derived node, the children of the node give the defaults of a class
            $node->addDefaultsIfNotSet();
        } else {
            $node->defaultValue(self::describeMemberValue($member, $default));
        }

        self::applyNodeAttribute($node, $member, $class);
    }

    /**
     * Appends a child next to the other members of the class for each key of the types of the map, which a configuration can leave out or unset.
     */
    private function appendInlineMember(ArrayNodeDefinition $parent, string $class, Member $member, bool $hasDefault, mixed $default): void
    {
        $itemType = $member->type instanceof CollectionType && !$member->type->isList() ? $member->type->getCollectionValueType() : null;

        if (!$itemType instanceof ObjectType || $itemType instanceof EnumType || null === $member->node->types || null !== $member->node->typeKey || !$hasDefault || [] !== $default) {
            throw new \LogicException(\sprintf('The inline member "%s::$%s" must be a map of classes named by #[Node(types: ...)] without a type key, and default to an empty array.', $class, $member->name));
        }

        $keys = array_column(self::getMembers($class), 'key');
        $children = $parent->children();

        foreach ($this->getTypes($member) as $name => $variant) {
            if (!$variant instanceof \Closure && !is_a($variant, $itemType->getClassName(), true)) {
                throw new \LogicException(\sprintf('The class "%s" of the "%s" key is not accepted by the type "%s" of "%s::$%s".', $variant, $name, $itemType, $class, $member->name));
            }

            if (\in_array($name, $keys, true)) {
                throw new \LogicException(\sprintf('The "%s" key of the types of "%s::$%s" is the key of another member of the class.', $name, $class, $member->name));
            }

            $section = $children->arrayNode($name)->canBeUnset();
            // a section that no class describes yet is defined by a callback, and hydrated as an array
            $variant instanceof \Closure ? $variant($section) : $this->configureClass($section, $variant, [], true);
        }
    }

    /**
     * Returns the classes that a member accepts by key, from its attribute or from the classes registered for the interface it names.
     *
     * @return array<string, class-string|\Closure(ArrayNodeDefinition): void>
     */
    private function getTypes(Member $member): array
    {
        $types = $member->node->types;

        return \is_array($types) ? $types : $this->types[$types] ?? [];
    }

    /**
     * Applies the #[Node] attribute of a class to its node, wherever the class is used, before the attribute of the member holding it.
     *
     * @param class-string $class
     */
    private static function applyClassAttribute(ArrayNodeDefinition $node, string $class): void
    {
        if (!$attribute = ((new \ReflectionClass($class))->getAttributes(Node::class)[0] ?? null)?->newInstance()) {
            return;
        }

        foreach (['name', 'singular', 'keyAttribute', 'min', 'max', 'definition', 'values', 'listOf', 'mapOf', 'types', 'typeKey', 'factory', 'enabledByDefault'] as $option) {
            if (null !== $attribute->$option) {
                throw new \LogicException(\sprintf('The "%s" option of the #[Node] attribute of the class "%s" describes a member: declare it on the members of this type.', $option, $class));
            }
        }

        foreach (['cannotBeEmpty' => $attribute->cannotBeEmpty, 'inline' => $attribute->inline, 'default' => NotSet::Value !== $attribute->default] as $option => $declared) {
            if ($declared) {
                throw new \LogicException(\sprintf('The "%s" option of the #[Node] attribute of the class "%s" describes a member: declare it on the members of this type.', $option, $class));
            }
        }

        self::applyNodeAttribute($node, new Member('', '', Type::object($class), false, null, $attribute), $class);
    }

    /**
     * @param string $memberName The member the attribute is declared on, empty for a class
     */
    private static function applyHooks(NodeDefinition $node, Node $attribute, string $class, string $memberName): void
    {
        $subject = '' === $memberName ? $class : \sprintf('%s::$%s', $class, $memberName);

        if (null !== $attribute->normalize) {
            [$normalizer, $reflection] = self::resolveHook($attribute->normalize, $class, $subject);
            $type = self::getHookParameterType($reflection, $subject);

            // the first expression normalizes the values its parameter accepts, the next ones declare its other types to the dumpers
            foreach (self::getAcceptedTypes($type) as $i => $acceptedType) {
                $expr = $node->beforeNormalization();

                if (0 < $i) {
                    $expr->ifTrue(static fn (): bool => false)->then(static fn (mixed $v): mixed => $v);
                } elseif (ExprBuilder::TYPE_ANY === $acceptedType) {
                    $expr->always($normalizer);
                } else {
                    $expr->ifTrue(static fn (mixed $v): bool => $type->accepts($v))->then($normalizer);
                }

                $expr->allowedTypes = $acceptedType;
            }
        }

        if (null !== $attribute->configure) {
            self::resolveHook($attribute->configure, $class, $subject)[0]($node);
        }
    }

    /**
     * Returns the type of the values that the normalization hook of an attribute receives, or null when it has no such hook.
     *
     * @param class-string $class      The class the attribute is declared on, or the class of the member it is declared on
     * @param string       $memberName The member the attribute is declared on, empty for a class
     *
     * @internal
     */
    public static function getNormalizationType(Node $attribute, string $class, string $memberName = ''): ?Type
    {
        if (null === $attribute->normalize) {
            return null;
        }

        $subject = '' === $memberName ? $class : \sprintf('%s::$%s', $class, $memberName);

        return self::getHookParameterType(self::resolveHook($attribute->normalize, $class, $subject)[1], $subject);
    }

    private static function getHookParameterType(\ReflectionFunctionAbstract $reflection, string $subject): Type
    {
        $parameter = $reflection->getParameters()[0] ?? throw new \LogicException(\sprintf('The normalization hook of "%s" must take the value to normalize as its first parameter.', $subject));

        return $parameter->hasType() ? (self::$typeResolver ??= TypeResolver::create())->resolve($parameter) : Type::mixed();
    }

    /**
     * @param string|array{class-string, string}|\Closure $hook  A static method of the class, given by name, or a callable
     * @param class-string                                $class
     *
     * @return array{\Closure, \ReflectionFunctionAbstract}
     */
    private static function resolveHook(string|array|\Closure $hook, string $class, string $subject): array
    {
        if ($hook instanceof \Closure) {
            return [$hook, new \ReflectionFunction($hook)];
        }

        try {
            $method = match (true) {
                \is_array($hook) => new \ReflectionMethod(...$hook),
                str_contains($hook, '::') => \ReflectionMethod::createFromMethodName($hook),
                default => new \ReflectionMethod($class, $hook),
            };
        } catch (\ReflectionException|\ArgumentCountError|\TypeError $e) {
            throw new \LogicException(\sprintf('The hook "%s" of "%s" must be a static method: "%s"', \is_array($hook) ? implode('::', $hook) : $hook, $subject, $e->getMessage()), 0, $e);
        }

        if (!$method->isStatic()) {
            throw new \LogicException(\sprintf('The hook "%s::%s()" of "%s" must be static, as it runs before the class has any instance.', $method->class, $method->name, $subject));
        }

        // a private method can be a hook, so that hooks are not part of the API of the class
        return [$method->getClosure(), $method];
    }

    /**
     * @return non-empty-list<ExprBuilder::TYPE_*>
     */
    private static function getAcceptedTypes(Type $type): array
    {
        $acceptedTypes = [];
        foreach ($type instanceof UnionType ? $type->getTypes() : [$type] as $innerType) {
            $acceptedTypes[] = match (true) {
                $innerType instanceof BackedEnumType => ExprBuilder::TYPE_BACKED_ENUM,
                $innerType instanceof CollectionType, $innerType->isIdentifiedBy(TypeIdentifier::ARRAY, TypeIdentifier::ITERABLE) => ExprBuilder::TYPE_ARRAY,
                $innerType->isIdentifiedBy(TypeIdentifier::STRING) => ExprBuilder::TYPE_STRING,
                $innerType->isIdentifiedBy(TypeIdentifier::INT) => ExprBuilder::TYPE_INT,
                $innerType->isIdentifiedBy(TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE) => ExprBuilder::TYPE_BOOL,
                $innerType->isIdentifiedBy(TypeIdentifier::NULL) => ExprBuilder::TYPE_NULL,
                default => ExprBuilder::TYPE_ANY,
            };
        }

        // a hook that accepts any value is declared once, so that it is the expression that normalizes
        return \in_array(ExprBuilder::TYPE_ANY, $acceptedTypes, true) ? [ExprBuilder::TYPE_ANY] : array_values(array_unique($acceptedTypes));
    }

    /**
     * @param class-string $class
     */
    private function hydrateClass(string $class, array $config, string $path, ?\Closure $instantiate = null): object
    {
        $values = [];

        foreach (self::getMembers($class) as $member) {
            $memberPath = '' === $path ? $member->key : $path.'.'.$member->key;

            if ($member->node?->inline) {
                $values[$member->name] = [];

                // the configured keys of the types are set next to the other members, in the order of the types
                foreach ($this->getTypes($member) as $name => $variant) {
                    if (\is_array($config[$name] ?? null)) {
                        $values[$member->name][$name] = $variant instanceof \Closure ? $config[$name] : $this->hydrateClass($variant, $config[$name], '' === $path ? $name : $path.'.'.$name, $instantiate);
                    }
                }

                continue;
            }

            if (\array_key_exists($member->key, $config)) {
                $value = $config[$member->key];
            } elseif ($member->hasDefault) {
                // no PHP default fills what the configuration leaves out, so the default of the tree does
                $value = self::describeDefault($member, $class);
            } else {
                $e = new InvalidConfigurationException(\sprintf('The child config "%s" under "%s" must be configured.', $member->key, $path));
                $e->setPath($path);

                throw $e;
            }

            $values[$member->name] = $this->hydrateValue($member->type, $value, $memberPath, $class, $member, $member->node?->keyAttribute, $instantiate);
        }

        [$checks, $deferredChecks] = self::prepareValidators($class, $config, $values);

        if ($instantiate) {
            return $instantiate($class, $values, null !== (new \ReflectionClass($class))->getConstructor(), null, $deferredChecks);
        }

        $unknown = array_filter($values, static fn (mixed $value): bool => $value instanceof EnvValue);
        $object = null;
        $messages = [];

        if (!$unknown) {
            try {
                $object = self::instantiate($class, $values);
            } catch (\Exception|\TypeError|\ValueError $e) {
                throw self::createInvalidConfigurationException($path, $e);
            } catch (\Error $e) {
                // a constructor that reads what a nested instance knows only at runtime can run only at runtime too
                if (null === self::describeUnknownRead($e)) {
                    throw $e;
                }
            }
        }

        if (!$object) {
            [$object, $messages] = self::createPartialInstance($class, $values, $unknown, $path);
        }

        foreach ($checks as [$method, $arguments]) {
            try {
                $class::$method(...$arguments);
            } catch (\Exception|\TypeError|\ValueError $e) {
                throw self::createInvalidConfigurationException($path, $e);
            }
        }

        self::$instances ??= new \WeakMap();
        self::$instances[$object] = [$path, $config, $messages];

        return $object;
    }

    /**
     * Splits the #[Validate] methods of a class into the ones that check known values, and the ones that check a member an env var gives.
     *
     * @param class-string $class
     *
     * @return array{list<array{string, array<string, mixed>}>, list<array{string, array<string, mixed>}>} The methods with their arguments by name
     */
    private static function prepareValidators(string $class, array $config, array $values): array
    {
        $members = array_column(self::getMembers($class), null, 'name');
        $checks = [[], []];

        foreach (self::getValidators($class) as [$method, $names]) {
            $arguments = [];
            $deferred = false;

            foreach ($names as $name) {
                $arguments[$name] = $values[$name];
                $deferred = $deferred || self::holdsEnv($config[$members[$name]->key] ?? null);
            }

            $checks[(int) $deferred][] = [$method, $arguments];
        }

        return $checks;
    }

    /**
     * @param class-string $class
     *
     * @return list<array{string, list<string>}> The #[Validate] methods of the class, with the members that each one checks
     */
    private static function getValidators(string $class): array
    {
        if (isset(self::$validators[$class])) {
            return self::$validators[$class];
        }

        $members = array_column(self::getMembers($class), null, 'name');
        $validators = [];

        foreach ((new \ReflectionClass($class))->getMethods() as $method) {
            if (!$method->getAttributes(Validate::class)) {
                continue;
            }

            if (!$method->isStatic() || !$method->isPublic()) {
                throw new \LogicException(\sprintf('The validation method "%s::%s()" must be public and static: it receives the members it checks, and the container calls it once the env vars that give them are resolved.', $class, $method->name));
            }

            $names = [];
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->isVariadic() || !isset($members[$parameter->name])) {
                    throw new \LogicException(\sprintf('The parameter "$%s" of the validation method "%s::%s()" must be named after a member of the class: "$%s".', $parameter->name, $class, $method->name, implode('", "$', array_keys($members))));
                }

                $names[] = $parameter->name;
            }

            $validators[] = [$method->name, $names];
        }

        return self::$validators[$class] = $validators;
    }

    private static function holdsEnv(mixed $value): bool
    {
        return \is_array($value) ? array_any($value, self::holdsEnv(...)) : \is_string($value) && BaseNode::isPlaceholder($value);
    }

    private static function createInvalidConfigurationException(string $path, \Throwable $previous): InvalidConfigurationException
    {
        $e = new InvalidConfigurationException(\sprintf('Invalid configuration for path "%s": ', $path).$previous->getMessage(), 0, $previous);
        $e->setPath($path);

        return $e;
    }

    /**
     * @param class-string $class
     */
    private static function instantiate(string $class, array $values): object
    {
        if ((new \ReflectionClass($class))->getConstructor()) {
            return new $class(...$values);
        }

        $object = new $class();
        foreach ($values as $name => $value) {
            $object->$name = $value;
        }

        return $object;
    }

    private function hydrateValue(Type $type, mixed $value, string $path, string $class, Member $member, ?string $keyAttribute = null, ?\Closure $instantiate = null): mixed
    {
        if (null === $value && $type->isNullable()) {
            return null;
        }

        $nullable = $type instanceof NullableType;
        if ($nullable) {
            $type = $type->getWrappedType();
        }

        if (null !== $member->node?->types && self::isClassType($type) && \is_array($value)) {
            return $this->hydrateVariant($value, $path, $member, $instantiate);
        }

        if (null !== $factory = self::getValueFactory($type, $member->node)) {
            return $instantiate ? self::mapValueObject($factory, $value, $path, $class, $member, $type, $instantiate) : self::hydrateValueObject($factory[0], $value, $path, $class, $member);
        }

        if (\is_string($value) && BaseNode::isPlaceholder($value)) {
            if ($instantiate) {
                return self::mapEnvLeaf($type, $value, $path, $member, $instantiate);
            }

            return $type->accepts($value) ? $value : self::createEnvValue($path, $class, $member);
        }

        if ($type instanceof EnumType) {
            return $value;
        }

        if ($type instanceof ArrayShapeType && \is_array($value)) {
            return $this->hydrateShape($type, $value, $path, $class, $member, $instantiate);
        }

        if ($type instanceof ObjectType && \is_array($value)) {
            // a section that can be enabled or disabled is null when it is disabled
            if ($nullable && false === ($value['enabled'] ?? true)) {
                return null;
            }

            return $this->hydrateClass($type->getClassName(), $value, $path, $instantiate);
        }

        if ($type instanceof CollectionType && \is_array($value)) {
            $itemType = $type->getCollectionValueType();
            $injectsKey = null !== $keyAttribute && self::declaresKey($itemType instanceof NullableType ? $itemType->getWrappedType() : $itemType, $keyAttribute);

            foreach ($value as $key => $item) {
                if ($injectsKey && \is_array($item)) {
                    $item[$keyAttribute] ??= $key;
                }

                $value[$key] = $this->hydrateValue($itemType, $item, $path.'.'.$key, $class, $member, instantiate: $instantiate);

                // a collection holding an env var is known at runtime only, as a whole
                if ($value[$key] instanceof EnvValue) {
                    return $value[$key];
                }
            }

            return $value;
        }

        if (\is_int($value) && $type instanceof BuiltinType && TypeIdentifier::FLOAT === $type->getTypeIdentifier()) {
            return (float) $value;
        }

        if ($type->accepts($value)) {
            return $value;
        }

        // only a default of the tree can still name a parameter, as MergeExtensionConfigurationPass resolves the values of the user
        if (\is_string($value) && str_contains($value, '%')) {
            if ($instantiate) {
                // the container resolves it in the definition
                return $value;
            }

            if (self::$parameterResolver && $value !== $resolved = (self::$parameterResolver)($value)) {
                return $this->hydrateValue($type, $resolved, $path, $class, $member, $keyAttribute);
            }
        }

        if (self::holdsEnv($value)) {
            // an env var nested in the array of a variable union is known at runtime only
            return $instantiate ? $value : self::createEnvValue($path, $class, $member);
        }

        $e = new InvalidConfigurationException(\sprintf('Invalid type for path "%s". Expected "%s", but got "%s".', $path, $type, get_debug_type($value)));
        $e->setPath($path);

        throw $e;
    }

    /**
     * Turns a default value into the array the configuration tree describes.
     */
    private static function dehydrate(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map(self::dehydrate(...), $value);
        }

        if (!\is_object($value) || $value instanceof \UnitEnum) {
            return $value;
        }

        $hasConstructor = null !== (new \ReflectionClass($value))->getConstructor();
        $array = [];
        foreach (self::getMembers($value::class) as $member) {
            [$readable, $memberValue] = self::readMember($value, $member);

            if (!$readable && !$hasConstructor && property_exists($value, $member->name)) {
                continue;
            }

            if (!$readable) {
                throw new \LogicException(\sprintf('The default value of type "%s" cannot be described by the configuration tree, as its member "$%s" cannot be read.', $value::class, $member->name));
            }

            if (null !== $described = self::describeTypedMember($member, $memberValue)) {
                $array[$member->key] = $described[0];

                continue;
            }

            $array[$member->key] = self::dehydrate($memberValue);

            if ($member->type instanceof NullableType && $member->type->getWrappedType() instanceof ObjectType && !$member->type->getWrappedType() instanceof EnumType) {
                $array[$member->key] = null === $memberValue ? ['enabled' => false] : ['enabled' => true] + $array[$member->key];
            }
        }

        return $array;
    }

    /**
     * Exports every member that the object holds, as an object states all of them.
     */
    private function exportObject(object $object): array
    {
        $hasConstructor = null !== (new \ReflectionClass($object))->getConstructor();
        $array = [];

        foreach (self::getMembers($object::class) as $member) {
            [$readable, $value] = self::readMember($object, $member);

            if (!$readable) {
                // a property that no constructor sets and that the object leaves uninitialized is not stated
                if (!$hasConstructor && property_exists($object, $member->name)) {
                    continue;
                }

                throw new InvalidConfigurationException(\sprintf('The object of type "%s" cannot be turned into a configuration, as its member "$%s" cannot be read.', $object::class, $member->name));
            }

            if ($member->node?->inline) {
                $array += $this->exportInline($member, $value);

                continue;
            }

            $array[$member->key] = $this->exportMember($member, $value);
        }

        return $array;
    }

    private function exportPartial(Partial $partial): array
    {
        $members = array_column(self::getMembers($partial->class), null, 'name');
        $array = [];

        foreach ($partial->values as $name => $value) {
            if (!$member = $members[$name] ?? null) {
                throw new InvalidConfigurationException(\sprintf('The configuration class "%s" has no member "$%s", it has "$%s".', $partial->class, $name, implode('", "$', array_keys($members))));
            }

            if ($member->node?->inline) {
                $array += $this->exportInline($member, $value);

                continue;
            }

            $array[$member->key] = $this->exportMember($member, $value);
        }

        return $array;
    }

    /**
     * Turns the map of an inline member into the keys of its types, next to the other members of the class.
     */
    private function exportInline(Member $member, mixed $value): array
    {
        $types = $this->getTypes($member);
        $array = [];

        foreach (\is_array($value) ? $value : [] as $name => $item) {
            // a with() method collects the keys it does not declare as named arguments, in camel case
            $name = self::toKey($name);

            if (($types[$name] ?? null) instanceof \Closure && \is_array($item)) {
                $array[$name] = $this->exportValue($item);

                continue;
            }

            $class = $item instanceof Partial ? $item->class : get_debug_type($item);

            if (!isset($types[$name]) || !is_a($class, $types[$name], true)) {
                throw new InvalidConfigurationException(\sprintf('The "%s" key of the member "$%s" does not accept "%s", the registered keys are "%s".', $name, $member->name, $class, implode('", "', array_keys($types))));
            }

            $array[$name] = $item instanceof Partial ? $this->exportPartial($item) : $this->exportObject($item);
        }

        return $array;
    }

    private function exportMember(Member $member, mixed $value): mixed
    {
        $nullable = $member->type instanceof NullableType;
        $type = $nullable ? $member->type->getWrappedType() : $member->type;

        if (null === $value) {
            return $nullable && self::isSection($member) ? ['enabled' => false] : null;
        }

        if (null !== $member->node?->types && self::isClassType($type)) {
            return $this->exportVariant($member, $value);
        }

        if (null !== $factory = self::getValueFactory($type, $member->node)) {
            return \is_array($value) || $value instanceof ParamConfigurator ? $this->exportValue($value) : self::describeValueObject($value, $factory[1]);
        }

        if ($type instanceof CollectionType && \is_array($value)) {
            $itemType = $type->getCollectionValueType();
            $item = new Member($member->name, $member->key, $itemType instanceof NullableType ? $itemType->getWrappedType() : $itemType, false, null, $member->node);

            foreach ($value as $key => $itemValue) {
                $value[$key] = $this->exportMember($item, $itemValue);
            }

            return $value;
        }

        if (!self::isSection($member)) {
            return $this->exportValue($value);
        }

        $class = $type->getClassName();

        if ($value instanceof Partial && is_a($value->class, $class, true)) {
            $array = $this->exportPartial($value);
        } elseif ($value instanceof $class) {
            $array = $this->exportObject($value);
        } else {
            return $this->exportValue($value);
        }

        return $nullable ? ['enabled' => true] + $array : $array;
    }

    /**
     * Turns the value of a polymorphic member into the configuration of its type, under the key of the type.
     */
    private function exportVariant(Member $member, mixed $value): mixed
    {
        if (!\is_object($value) || $value instanceof ParamConfigurator) {
            return $this->exportValue($value);
        }

        $class = $value instanceof Partial ? $value->class : $value::class;

        if (false === $name = array_search($class, $this->getTypes($member), true)) {
            throw new InvalidConfigurationException(\sprintf('The class "%s" has no key in #[Node(types: [...])] of the member "$%s".', $class, $member->name));
        }

        $array = [$name => $value instanceof Partial ? $this->exportPartial($value) : $this->exportObject($value)];

        return $array + (null !== $member->node->typeKey ? [$member->node->typeKey => $name] : []);
    }

    private function exportValue(mixed $value): mixed
    {
        if (\is_array($value)) {
            // an item left to the configurations this one is merged with is no statement
            return array_map($this->exportValue(...), array_filter($value, static fn (mixed $item): bool => NotSet::Value !== $item));
        }

        if (!\is_object($value) || $value instanceof \UnitEnum || $value instanceof \Stringable || $value instanceof \Closure) {
            return $value;
        }

        // no member types the object, so the members of its own class describe it
        return (new self($value instanceof Partial ? $value->class : $value::class, $this->types))->toArray($value);
    }

    /**
     * @return array{bool, mixed}
     */
    private static function readMember(object $object, Member $member): array
    {
        if (!property_exists($object, $member->name)) {
            return [false, null];
        }

        $property = new \ReflectionProperty($object, $member->name);

        return $property->isInitialized($object) ? [true, $property->getValue($object)] : [false, null];
    }

    private static function isScalarUnion(Type $type): bool
    {
        if (!$type instanceof UnionType) {
            return false;
        }

        foreach ($type->getTypes() as $innerType) {
            if (!$innerType instanceof BuiltinType || !\in_array($innerType->getTypeIdentifier(), self::SCALARS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tells whether a type is a union of scalars and arrays, whose node holds the value as the configuration states it.
     *
     * @internal
     */
    public static function isVariableUnion(Type $type): bool
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        if (!$type instanceof UnionType) {
            return false;
        }

        $hasArray = false;
        foreach ($type->getTypes() as $innerType) {
            if ($innerType->isIdentifiedBy(TypeIdentifier::ARRAY)) {
                $hasArray = true;
            } elseif (!$innerType instanceof BuiltinType || !\in_array($innerType->getTypeIdentifier(), self::SCALARS, true)) {
                return false;
            }
        }

        return $hasArray;
    }

    /**
     * Checks the merged value of a variable node against the type of its member, items included.
     */
    private static function validateVariable(VariableNodeDefinition $node, Type $type): VariableNodeDefinition
    {
        $node->validate()->always(static function (mixed $value) use ($type): mixed {
            if (self::holdsEnv($value) || [] === $mismatches = $type->getMismatches($value)) {
                return $value;
            }

            throw new \InvalidArgumentException(implode(' ', array_map(static fn (TypeMismatch $m): string => \sprintf('Expected "%s"%s, but got %s.', $m->expectedType, '' === $m->path ? '' : ' at "'.$m->path.'"', null === $m->actualType ? 'nothing' : '"'.$m->actualType.'"'), $mismatches)));
        })->end();

        return $node;
    }

    /**
     * Returns the type of the node of the scalar that creates a value object of the given type, or null when the type is no value object.
     *
     * @return 'string'|'integer'|'float'|'boolean'|'scalar'|null
     *
     * @internal
     */
    public static function getValueObjectNodeType(Type $type, ?Node $node): ?string
    {
        return self::getValueFactory($type, $node)[1] ?? null;
    }

    /**
     * @param class-string $class
     *
     * @return list<Member>
     *
     * @internal
     */
    public static function getMembers(string $class): array
    {
        if (isset(self::$members[$class])) {
            return self::$members[$class];
        }

        if (!class_exists(TypeResolver::class)) {
            throw new \LogicException(\sprintf('Deriving the configuration tree from the "%s" class requires the TypeInfo component. Try running "composer require symfony/type-info".', $class));
        }

        $reflection = new \ReflectionClass($class);

        if ($reflection->isInternal() || !$reflection->isInstantiable()) {
            throw new \LogicException(\sprintf('The configuration class "%s" must be a user-defined class that can be instantiated.', $class).($reflection->isInterface() || $reflection->isAbstract() ? ' Map a key to each class that implements it with #[Node(types: [...])].' : ''));
        }

        $subjects = [];
        if ($constructor = $reflection->getConstructor()) {
            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->isVariadic()) {
                    throw new \LogicException(\sprintf('The variadic parameter "$%s" of the configuration class "%s" cannot be mapped to a configuration node.', $parameter->name, $class));
                }

                $hasDefault = $parameter->isDefaultValueAvailable();
                $subjects[] = [$parameter->isPromoted() ? $reflection->getProperty($parameter->name) : $parameter, $parameter, $hasDefault, $hasDefault ? $parameter->getDefaultValue() : null];
            }
        } else {
            foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if (!$property->isStatic() && !$property->isReadOnly()) {
                    $default = $property->hasDefaultValue() ? $property->getDefaultValue() : null;
                    // an untyped property defaults to null without declaring it
                    $subjects[] = [$property, $property, $property->hasDefaultValue() && ($property->hasType() || null !== $default), $default];
                }
            }
        }

        $members = [];
        foreach ($subjects as [$typeSubject, $attributeSubject, $hasPhpDefault, $phpDefault]) {
            $node = ($attributeSubject->getAttributes(Node::class)[0] ?? null)?->newInstance();
            $key = $node?->name ?? self::toKey($typeSubject->name);

            if (isset($members[$key])) {
                throw new \LogicException(\sprintf('The members "$%s" and "$%s" of the configuration class "%s" both map to the "%s" key.', $members[$key]->name, $typeSubject->name, $class, $key));
            }

            [$type, $refinement] = self::resolveType($typeSubject, $node, $class);
            $subject = \sprintf('%s::$%s', $class, $typeSubject->name);
            [$hasDefault, $default] = self::getTreeDefault($subject, $type, $node, $hasPhpDefault, $phpDefault);
            $members[$key] = new Member($typeSubject->name, $key, $type, $hasDefault, $default, $node, $refinement);
        }

        return self::$members[$class] = array_values($members);
    }

    /**
     * Returns the default of a member in the tree, which its node declares, as an instance cannot tell a PHP default from a written value.
     *
     * @return array{bool, mixed}
     */
    private static function getTreeDefault(string $subject, Type $type, ?Node $node, bool $hasPhpDefault, mixed $phpDefault): array
    {
        $innerType = $type instanceof NullableType ? $type->getWrappedType() : $type;
        $isSection = self::isSectionType($innerType, $node);

        // exporting an empty array that merges deeply changes nothing in the merge
        if ($hasPhpDefault && ([] !== $phpDefault || !$innerType instanceof CollectionType || !($node?->deepMerging ?? true))) {
            throw new \LogicException(\sprintf('The member "%s" has a PHP default, which an object cannot tell from a written value: ', $subject).match (true) {
                !$isSection => 'declare it with #[Node(default: ...)].',
                $type instanceof NullableType => 'a nullable section is disabled by default, which #[Node(enabledByDefault: true)] changes, and takes the defaults of its class, over which #[Node(default: [...])] sets the ones of the member.',
                default => 'a section takes the defaults of its class, over which #[Node(default: [...])] sets the ones of the member.',
            });
        }

        if (null !== $node && NotSet::Value !== $node->default) {
            if ($isSection && !\is_array($node->default)) {
                throw new \LogicException(\sprintf('The default of the section "%s" must be an array of the defaults of its members, "%s" given.', $subject, get_debug_type($node->default)));
            }

            return [true, $node->default];
        }

        return match (true) {
            // an empty collection merges as nothing, and a section takes the defaults of its class
            $hasPhpDefault, $isSection => [true, []],
            $type->isNullable() => [true, null],
            default => [false, null],
        };
    }

    private static function toKey(string $name): string
    {
        return strtolower(preg_replace(['/([A-Z]+)([A-Z][a-z])/', '/([a-z\d])([A-Z])/'], '\1_\2', $name));
    }

    /**
     * Resolves the type of a member from #[Node(listOf/mapOf)], or else from its native type and its PHPDoc.
     *
     * @return array{Type, Refinement|null}
     */
    private static function resolveType(\ReflectionProperty|\ReflectionParameter $subject, ?Node $node, string $class): array
    {
        $nativeType = $subject->getType();

        if (null !== $itemType = $node?->listOf ?? $node?->mapOf) {
            if (!preg_match('/\b(array|iterable)\b/', (string) $nativeType)) {
                throw new \LogicException(\sprintf('Only an array can declare the type of its items, but "%s::$%s" is of type "%s".', $class, $subject->name, $nativeType));
            }

            $itemType = match ($itemType) {
                'string' => Type::string(),
                'int' => Type::int(),
                'float' => Type::float(),
                'bool' => Type::bool(),
                'mixed' => Type::mixed(),
                'scalar' => Type::union(Type::int(), Type::float(), Type::string(), Type::bool()),
                default => enum_exists($itemType) ? Type::enum($itemType) : (class_exists($itemType) || interface_exists($itemType) ? Type::object($itemType) : throw new \LogicException(\sprintf('The type "%s" of the items of "%s::$%s" must be a class, an enum, "string", "int", "float", "bool", "scalar" or "mixed".', $itemType, $class, $subject->name))),
            };
            $type = null !== $node->listOf ? Type::list($itemType) : Type::dict($itemType);

            // the PHPDoc of the member is not read, so that the tree does not depend on the PHPDoc parser
            return [$nativeType?->allowsNull() ? Type::nullable($type) : $type, null];
        }

        if (!class_exists(PhpDocParser::class) && (preg_match('/\b(array|iterable)\b/', (string) $nativeType) || Refinement::hasRefinedDocType($subject))) {
            throw new \LogicException(\sprintf('Reading the PHPDoc type of "%s::$%s" requires the PHPDoc parser. Try running "composer require phpstan/phpdoc-parser", or declare the type of the items with #[Node(listOf: ...)] or #[Node(mapOf: ...)].', $class, $subject->name));
        }

        $resolveClass = static function (string $name) use ($subject): ?string {
            try {
                $type = self::$typeResolver->resolve($name, (new TypeContextFactory(new StringTypeResolver()))->createFromReflection($subject));
            } catch (\Throwable) {
                return null;
            }

            return $type instanceof ObjectType ? $type->getClassName() : null;
        };

        return [(self::$typeResolver ??= TypeResolver::create())->resolve($subject), Refinement::fromMember($subject, $resolveClass)];
    }

    /**
     * Appends the members that are polymorphic, value objects or array shapes, and tells whether the member is one of them.
     */
    private function appendTypedMember(NodeBuilder $children, string $class, Member $member, Type $type, bool $hasDefault, mixed $default, bool $requirable): bool
    {
        if (null !== $member->node?->types && self::isClassType($type)) {
            $node = $children->arrayNode($member->key);
            $this->configureVariants($node, $type, $member, $class, $hasDefault ? self::describeMemberValue($member, $default) : null, !$hasDefault && $requirable);

            if (!$hasDefault && $requirable) {
                $node->isRequired();
            }
        } elseif (null !== $factory = self::getValueFactory($type, $member->node)) {
            $node = $children->node($member->key, $factory[1]);

            if ($hasDefault) {
                $node->defaultValue(self::describeValueObject($default, $factory[1]));
            } elseif ($requirable) {
                $node->isRequired();
            }
        } elseif ($type instanceof ArrayShapeType) {
            $node = $children->arrayNode($member->key);
            $this->configureShape($node, $type, $hasDefault && \is_array($default) ? $default : [], $class, $member->name);

            if ($hasDefault) {
                $node->addDefaultsIfNotSet();
            } elseif ($requirable) {
                $node->isRequired();
            }
        } else {
            return false;
        }

        self::applyNodeAttribute($node, $member, $class);

        return true;
    }

    /**
     * Adds a child to the node for each class that the member accepts, and a validation that keeps only the selected one.
     *
     * @param array<string, mixed>|null $default The configuration of the type that the member defaults to
     */
    private function configureVariants(ArrayNodeDefinition $node, Type $type, Member $member, string $class, ?array $default, bool $required): void
    {
        $types = $this->getTypes($member);
        $typeKey = $member->node->typeKey;
        $accepted = $type instanceof UnionType ? $type->getTypes() : [$type];

        foreach ($types as $name => $variant) {
            if (!$variant instanceof \Closure && !array_filter($accepted, static fn (Type $t) => $t instanceof ObjectType && is_a($variant, $t->getClassName(), true))) {
                throw new \LogicException(\sprintf('The class "%s" of the "%s" key is not accepted by the type "%s" of "%s::$%s".', $variant, $name, $type, $class, $member->name));
            }
        }

        foreach ($type instanceof UnionType ? $accepted : [] as $t) {
            if (!\in_array($t->getClassName(), $types, true)) {
                throw new \LogicException(\sprintf('The class "%s" accepted by "%s::$%s" has no key in #[Node(types: [...])].', $t->getClassName(), $class, $member->name));
            }
        }

        if (null !== $typeKey && isset($types[$typeKey])) {
            throw new \LogicException(\sprintf('The type key "%s" of "%s::$%s" cannot be a key of its types too.', $typeKey, $class, $member->name));
        }

        $children = $node->children();

        if (null !== $typeKey) {
            $children->enumNode($typeKey)->values(array_keys($types))->info('Selects the type, whose options are set next to this key or under the key of the type.');
        }

        $defaultName = null !== $default ? self::getVariantName($default, $types, $typeKey) : null;

        foreach ($types as $name => $variant) {
            // the type that the member defaults to takes the defaults of the member over the ones of its class
            $defaults = $name === $defaultName && \is_array($default[$name] ?? null) ? [$default[$name]] : [];
            $variant instanceof \Closure ? $variant($children->arrayNode($name)) : $this->configureClass($children->arrayNode($name), $variant, $defaults, true);
        }

        if (null !== $typeKey) {
            $node->beforeNormalization()->ifArray()->then(static fn (array $v) => self::nestVariantOptions($v, $typeKey, $types, $defaultName))->end();
            $node->attribute('type_key', $typeKey)->attribute('types', array_keys($types));
        }

        $node->validate()->always(static fn (array $v) => self::selectVariant($v, $typeKey, $types, $required))->end();
    }

    /**
     * Moves the options set next to the type key under the key of the type, the default one when the configuration does not select any.
     *
     * @param array<string, class-string> $types
     */
    private static function nestVariantOptions(array $value, string $typeKey, array $types, ?string $defaultName): array
    {
        $name = $value[$typeKey] ?? $defaultName;
        $options = array_diff_key($value, $types, [$typeKey => true]);

        if (!\is_string($name) || !isset($types[$name]) || (!$options && !isset($value[$typeKey]))) {
            // an unknown type is reported by the type node, and unknown options by the section
            return $value;
        }

        $value = array_diff_key($value, $options);
        $value[$name] = $options + (\is_array($value[$name] ?? null) ? $value[$name] : []);

        return $value;
    }

    /**
     * @param array<string, class-string> $types
     */
    private static function selectVariant(array $value, ?string $typeKey, array $types, bool $required): array
    {
        if (null !== $typeKey && isset($value[$typeKey])) {
            // the options of the other types come from earlier configurations, which a later one overrides by selecting its type
            return array_intersect_key($value, [$typeKey => true, $value[$typeKey] => true]);
        }

        $selected = array_keys(array_intersect_key($value, $types));

        if (1 < \count($selected)) {
            throw new \InvalidArgumentException(\sprintf('Only one of "%s" can be configured, but "%s" are.', implode('", "', array_keys($types)), implode('", "', $selected)));
        }

        if (!$selected && $required) {
            throw new \InvalidArgumentException(\sprintf('One of "%s" must be configured.', implode('", "', array_keys($types))));
        }

        if (null !== $typeKey && $selected) {
            $value[$typeKey] = $selected[0];
        }

        return $value;
    }

    /**
     * Returns the key of the type that a configuration of a polymorphic member selects, if any.
     *
     * @param array<string, class-string|\Closure> $types
     */
    private static function getVariantName(array $value, array $types, ?string $typeKey): ?string
    {
        $name = (null !== $typeKey ? $value[$typeKey] ?? null : null) ?? array_key_first(array_intersect_key($value, $types));

        return \is_string($name) && isset($types[$name]) ? $name : null;
    }

    /**
     * Returns the key of the type that a polymorphic member defaults to, if any.
     *
     * @internal
     */
    public static function getDefaultVariantName(Member $member): ?string
    {
        if (!$member->hasDefault || !\is_array($types = $member->node?->types) || !\is_array($default = self::describeMemberValue($member, $member->default))) {
            return null;
        }

        return self::getVariantName($default, $types, $member->node->typeKey);
    }

    private function hydrateVariant(mixed $value, string $path, Member $member, ?\Closure $instantiate = null): mixed
    {
        $types = $this->getTypes($member);
        $name = self::getVariantName($value, $types, $member->node->typeKey);

        // a configuration that selects no type gets the one of the default, as the tree gives a section no default
        if (null === $name && $member->hasDefault && \is_array($default = self::describeMemberValue($member, $member->default))) {
            [$value, $name] = [$default, self::getVariantName($default, $types, $member->node->typeKey)];
        }

        if (null === $name) {
            return null;
        }

        // a section that a callback defines stays an array, under its key
        return $types[$name] instanceof \Closure ? [$name => $value[$name] ?? []] : $this->hydrateClass($types[$name], $value[$name] ?? [], $path.'.'.$name, $instantiate);
    }

    /**
     * @param array<array-key, mixed> $default
     */
    private function configureShape(ArrayNodeDefinition $node, ArrayShapeType $type, array $default, string $class, string $name): void
    {
        if ($type->isList()) {
            throw new \LogicException(\sprintf('The list shape "%s" of "%s::$%s" cannot be mapped to a configuration node: use a class.', $type, $class, $name));
        }

        foreach ($type->getShape() as $key => ['type' => $itemType, 'optional' => $optional]) {
            $this->appendMember($node, $class, new Member($name.'['.$key.']', (string) $key, $itemType, \array_key_exists($key, $default), $default[$key] ?? null, null), [], !$optional);
        }

        if (!$type->isSealed()) {
            $node->ignoreExtraKeys(false);
        }
    }

    private function hydrateShape(ArrayShapeType $type, mixed $value, string $path, string $class, Member $member, ?\Closure $instantiate = null): mixed
    {
        foreach ($type->getShape() as $key => ['type' => $itemType]) {
            if (\array_key_exists($key, $value)) {
                $value[$key] = $this->hydrateValue($itemType, $value[$key], $path.'.'.$key, $class, new Member($member->name.'['.$key.']', (string) $key, $itemType, false, null, null), instantiate: $instantiate);

                if ($value[$key] instanceof EnvValue) {
                    return $value[$key];
                }
            }
        }

        return $value;
    }

    /**
     * Returns the factory that creates a value object from a scalar, the type of the node of the scalar, and the class and the method the factory calls.
     *
     * @return array{\Closure(mixed): object, 'string'|'integer'|'float'|'boolean'|'scalar', array{class-string, string}}|null
     */
    private static function getValueFactory(Type $type, ?Node $node): ?array
    {
        if (!$type instanceof ObjectType || $type instanceof EnumType) {
            return null;
        }

        $class = $type->getClassName();

        if (null !== $factory = $node?->factory) {
            $method = \is_array($factory) ? new \ReflectionMethod(...$factory) : new \ReflectionMethod($class, $factory);

            if ('__construct' !== $factory && !$method->isStatic()) {
                throw new \LogicException(\sprintf('The factory "%s::%s()" of the value objects of type "%s" must be static.', $method->class, $method->name, $class));
            }

            $closure = '__construct' === $factory ? static fn (mixed $value): object => new $class($value) : $method->getClosure();
            $callable = \is_array($factory) ? $factory : [$class, $factory];
        } elseif (\in_array($class, [\DateTimeInterface::class, \DateTimeImmutable::class, \DateTime::class, \DateTimeZone::class, \DateInterval::class], true)) {
            $created = \DateTimeInterface::class === $class ? \DateTimeImmutable::class : $class;

            return [match ($class) {
                \DateTimeZone::class => static fn (string $value) => new \DateTimeZone($value),
                \DateInterval::class => ConfigLeaf::interval(...),
                \DateTime::class => static fn (string $value) => new \DateTime($value),
                default => static fn (string $value) => new \DateTimeImmutable($value),
            }, 'string', \DateInterval::class === $class ? [ConfigLeaf::class, 'interval'] : [$created, '__construct']];
        } elseif (method_exists($class, 'fromString') && ($method = new \ReflectionMethod($class, 'fromString'))->isStatic() && $method->isPublic()) {
            // the convention of value objects such as Uuid or Dsn
            $closure = $method->getClosure();
            $callable = [$class, 'fromString'];
        } else {
            return null;
        }

        $parameterType = ($method->getParameters()[0] ?? null)?->getType();

        return [$closure, match ($parameterType instanceof \ReflectionNamedType ? $parameterType->getName() : null) {
            'string' => 'string',
            'int' => 'integer',
            'float' => 'float',
            'bool' => 'boolean',
            default => 'scalar',
        }, $callable];
    }

    private static function hydrateValueObject(\Closure $factory, mixed $value, string $path, string $class, Member $member): mixed
    {
        if (\is_string($value) && BaseNode::isPlaceholder($value)) {
            return self::createEnvValue($path, $class, $member);
        }

        try {
            return $factory($value) ?: throw new \InvalidArgumentException(\sprintf('"%s" is not a valid value.', get_debug_type($value)));
        } catch (\Exception|\TypeError|\ValueError $e) {
            $e = new InvalidConfigurationException(\sprintf('Invalid configuration for path "%s": ', $path).$e->getMessage(), 0, $e);
            $e->setPath($path);

            throw $e;
        }
    }

    /**
     * Describes a value object with $instantiate, as the call of its factory with the scalar of its node.
     *
     * @param array{\Closure(mixed): object, string, array{class-string, string}} $factory
     */
    private static function mapValueObject(array $factory, mixed $value, string $path, string $class, Member $member, ObjectType $type, \Closure $instantiate): object
    {
        [$create, , [$factoryClass, $method]] = $factory;

        if (!\is_string($value) || !BaseNode::isPlaceholder($value)) {
            // a value known while the container is compiled is checked by its factory
            self::hydrateValueObject($create, $value, $path, $class, $member);

            // a known interval is created natively, so that only the intervals that env vars give call the helper
            if (ConfigLeaf::class === $factoryClass && \is_string($value)) {
                [$factoryClass, $method] = [\DateInterval::class, str_starts_with($value, 'P') ? '__construct' : 'createFromDateString'];
            }
        }

        return '__construct' === $method ? $instantiate($factoryClass, [$value], true, null) : $instantiate($type->getClassName(), [$value], true, [$factoryClass, $method]);
    }

    /**
     * Turns a value object into the scalar of the node that its factory reads.
     *
     * @param 'string'|'integer'|'float'|'boolean'|'scalar' $nodeType
     */
    private static function describeValueObject(mixed $value, string $nodeType): mixed
    {
        $described = match (true) {
            null === $value, \is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
            $value instanceof \DateTimeZone => $value->getName(),
            $value instanceof \DateInterval && ($value->from_string ?? false) => $value->date_string,
            $value instanceof \DateInterval => rtrim(\sprintf('P%s%s%sT%s%s%s', ...array_map(static fn ($n, $unit) => $n ? $n.$unit : '', [$value->y, $value->m, $value->d, $value->h, $value->i, $value->s], ['Y', 'M', 'D', 'H', 'M', 'S'])), 'T'),
            $value instanceof \Stringable => (string) $value,
            default => throw new \LogicException(\sprintf('The default value of type "%s" cannot be described by the configuration tree, as it does not implement "Stringable".', get_debug_type($value))),
        };

        return \is_string($described) && is_numeric($described) ? match ($nodeType) {
            'integer' => (int) $described,
            'float' => (float) $described,
            default => $described,
        } : $described;
    }

    /**
     * Describes a value of a member as the configuration tree holds it, as its default for instance.
     */
    private static function describeMemberValue(Member $member, mixed $value): mixed
    {
        return (self::describeTypedMember($member, $value) ?? [self::dehydrate($value)])[0];
    }

    /**
     * Describes the default of a member as the tree holds it when no configuration sets the member.
     */
    private static function describeDefault(Member $member, string $class): mixed
    {
        if (!self::isSection($member)) {
            return self::describeMemberValue($member, $member->default);
        }

        return $member->type instanceof NullableType ? ['enabled' => self::resolveEnabledByDefault($member, $class)] + $member->default : $member->default;
    }

    /**
     * Tells whether a member holds an instance of a configuration class, rather than a value object or one of several classes.
     */
    private static function isSection(Member $member): bool
    {
        return self::isSectionType($member->type instanceof NullableType ? $member->type->getWrappedType() : $member->type, $member->node);
    }

    private static function isSectionType(Type $type, ?Node $node): bool
    {
        return $type instanceof ObjectType && !$type instanceof EnumType && null === $node?->types && null === self::getValueFactory($type, $node);
    }

    /**
     * Describes the value of a polymorphic or value object member, or returns null when the member is none of them.
     *
     * @return array{mixed}|null
     */
    private static function describeTypedMember(Member $member, mixed $value): ?array
    {
        $type = $member->type instanceof NullableType ? $member->type->getWrappedType() : $member->type;

        if (null !== $member->node?->types && self::isClassType($type)) {
            if (!\is_object($value)) {
                return [\is_array($value) ? $value : []];
            }

            if (!\is_array($member->node->types)) {
                throw new \LogicException(\sprintf('The member "$%s" leaves its types to the ConfigClass instance, so it cannot default to an instance.', $member->name));
            }

            $name = array_search($value::class, $member->node->types, true);

            return [[$name => self::dehydrate($value)] + (null !== $member->node->typeKey ? [$member->node->typeKey => $name] : [])];
        }

        if ($type instanceof CollectionType && null !== $factory = self::getValueFactory($type->getCollectionValueType(), $member->node)) {
            return [array_map(static fn (mixed $item): mixed => self::describeValueObject($item, $factory[1]), $value ?? [])];
        }

        return null !== ($factory = self::getValueFactory($type, $member->node)) ? [self::describeValueObject($value, $factory[1])] : null;
    }

    private static function applyRefinement(NodeDefinition $node, Refinement $refinement): void
    {
        if ($refinement->cannotBeEmpty) {
            $node->cannotBeEmpty();
        }

        if ($node instanceof NumericNodeDefinition) {
            if (null !== $refinement->min) {
                $node->min($refinement->min);
            }

            if (null !== $refinement->max) {
                $node->max($refinement->max);
            }
        }

        if ($refinement->requiresAtLeastOneElement && $node instanceof ArrayNodeDefinition) {
            $node->requiresAtLeastOneElement();
        }

        if (null !== $classOf = $refinement->classOf) {
            $node->validate()->always(static function (mixed $value) use ($classOf): mixed {
                if (!\is_string($value) || BaseNode::isPlaceholder($value)) {
                    return $value;
                }

                if (!class_exists($value) && !interface_exists($value)) {
                    throw new \InvalidArgumentException(\sprintf('The class "%s" does not exist.', $value));
                }

                if ('object' !== $classOf && !is_a($value, $classOf, true)) {
                    throw new \InvalidArgumentException(\sprintf('The class "%s" must extend or implement "%s".', $value, $classOf));
                }

                return $value;
            })->end();
        }
    }

    /**
     * Describes a leaf that an env var gives with $instantiate, as the call that converts it to the type of the member and replays the constraints of its node once the container runs.
     */
    private static function mapEnvLeaf(Type $type, string $value, string $path, Member $member, \Closure $instantiate): mixed
    {
        // the node and the refinement of the member constrain the member itself, the refinement of its items constrains each item
        $isMember = $type === ($member->type instanceof NullableType ? $member->type->getWrappedType() : $member->type);
        $node = $isMember ? $member->node : null;
        $refinement = $isMember ? $member->refinement : $member->refinement?->items;
        $values = $node?->values ?? $refinement?->values;
        [$min, $max] = [$node?->min ?? $refinement?->min, $node?->max ?? $refinement?->max];

        [$method, $arguments] = match (true) {
            $type instanceof BackedEnumType => ['enum', [$value, $path, $type->getClassName()]],
            !$type instanceof BuiltinType => [null, []],
            default => match ($type->getTypeIdentifier()) {
                TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE => ['bool', [$value, $path]],
                TypeIdentifier::INT => ['int', [$value, $path, $min, $max, $values]],
                TypeIdentifier::FLOAT => ['float', [$value, $path, $min, $max, $values]],
                TypeIdentifier::STRING => ['string', [$value, $path, $node?->cannotBeEmpty || $refinement?->cannotBeEmpty, $values]],
                default => [null, []],
            },
        };

        while (\in_array(end($arguments), [null, false], true) && \count($arguments) > 2) {
            array_pop($arguments);
        }

        // a string without constraints, a union or a value of mixed type is passed as the env var gives it
        if (null === $method || ('string' === $method && 2 === \count($arguments))) {
            return $value;
        }

        return $instantiate(ConfigLeaf::class, $arguments, true, [ConfigLeaf::class, $method]);
    }

    private static function createEnvValue(string $path, string $class, Member $member): EnvValue
    {
        return new EnvValue(\sprintf('The value of "%s" is an env var, which the member "%s::$%s" of type "%s" cannot hold while the container is compiled, so the member stays uninitialized until the container runs. Resolve it at compile time with #[Node(resolvesAtCompileTime: true)], or accept a string in the type of the member.', $path, $class, $member->name, $member->type));
    }

    /**
     * Creates an instance without its constructor, whose properties that env vars give or that the constructor sets stay uninitialized.
     *
     * @param class-string            $class
     * @param array<string, EnvValue> $unknown
     *
     * @return array{object, array<string, string>} The instance, and why each uninitialized property is unknown
     */
    private static function createPartialInstance(string $class, array $values, array $unknown, string $path): array
    {
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $object = $constructor ? $reflection->newInstanceWithoutConstructor() : new $class();
        $messages = [];

        foreach (self::getMembers($class) as $member) {
            $property = $reflection->hasProperty($member->name) ? $reflection->getProperty($member->name) : null;

            if (!$property || ($constructor && !$property->isPromoted())) {
                // a parameter that is not promoted reaches the instance through the constructor only
                continue;
            }

            if (isset($unknown[$member->name])) {
                $messages[$member->name] = $unknown[$member->name]->message;

                if (!$constructor) {
                    unset($object->{$member->name});
                }
            } else {
                $property->setValue($object, $values[$member->name]);
            }
        }

        foreach ($reflection->getProperties() as $property) {
            if (!$property->isStatic() && !isset($messages[$property->name]) && !$property->isInitialized($object)) {
                $messages[$property->name] = \sprintf('The property "%s::$%s" is set by the constructor, which runs only once the container runs, as the configuration of "%s" holds env vars whose values are unknown while the container is compiled.', $class, $property->name, $path);
            }
        }

        return [$object, $messages];
    }

    /**
     * Returns the path and the processed configuration that hydrate() created an instance from.
     *
     * @return array{string, array<array-key, mixed>}|null
     *
     * @internal
     */
    public static function getSource(object $instance): ?array
    {
        if (!isset(self::$instances[$instance])) {
            return null;
        }

        [$path, $config] = self::$instances[$instance];

        return [$path, $config];
    }

    /**
     * Returns the root instance that hydrate() created an instance under, and the properties and keys that lead from the root to it.
     *
     * @return array{object, list<array-key>}|null
     *
     * @internal
     */
    public static function getRoot(object $instance): ?array
    {
        $entry = isset(self::$instances[$instance]) ? self::$instances[$instance] : [];

        return ($root = ($entry[3] ?? null)?->get()) ? [$root, $entry[4]] : null;
    }

    /**
     * Tells whether a property of a configuration object holds its value while the container is compiled, rather than an env var resolved at runtime.
     */
    public static function knows(object $config, string $property): bool
    {
        if (!property_exists($config, $property)) {
            throw new \InvalidArgumentException(\sprintf('The configuration object "%s" has no "$%s" property.', $config::class, $property));
        }

        $reflection = new \ReflectionProperty($config, $property);

        return $reflection->isInitialized($config) && !self::holdsEnv($reflection->getValue($config));
    }

    /**
     * Explains an error thrown when reading a property that an instance created by hydrate() knows only once the container runs.
     *
     * @internal
     */
    public static function describeUnknownRead(\Error $error): ?string
    {
        if (!self::$instances || !preg_match('/^Typed property (.+)::\$(\w+) must not be accessed before initialization$/', $error->getMessage(), $matches)) {
            return null;
        }

        $messages = [];
        foreach (self::$instances as $instance => [$path, , $unknown]) {
            if (isset($unknown[$matches[2]]) && $instance instanceof $matches[1]) {
                $messages[$path] = $unknown[$matches[2]];
            }
        }

        // the error does not say which instance was read, so a path is named only when it is the only candidate
        return match (\count($messages)) {
            0 => null,
            1 => reset($messages),
            default => \sprintf('The property "%s::$%s" is unknown while the container is compiled in the configurations of "%s", as an env var gives it or the constructor sets it.', $matches[1], $matches[2], implode('", "', array_keys($messages))),
        };
    }

    /**
     * @param \WeakReference<object> $root
     * @param list<array-key>        $propertyPath
     */
    private static function trackRoot(mixed $value, \WeakReference $root, array $propertyPath): void
    {
        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                self::trackRoot($item, $root, [...$propertyPath, $key]);
            }

            return;
        }

        if (!\is_object($value) || !isset(self::$instances[$value]) || isset(self::$instances[$value][3])) {
            return;
        }

        $entry = self::$instances[$value];
        $entry[3] = $root;
        $entry[4] = $propertyPath;
        self::$instances[$value] = $entry;
        $reflection = new \ReflectionObject($value);

        foreach (self::getMembers($value::class) as $member) {
            if ($reflection->hasProperty($member->name) && ($property = $reflection->getProperty($member->name))->isInitialized($value)) {
                self::trackRoot($property->getValue($value), $root, [...$propertyPath, $member->name]);
            }
        }
    }

    private static function createUnmappableTypeException(string $class, Member $member): \LogicException
    {
        $type = $member->type instanceof NullableType ? $member->type->getWrappedType() : $member->type;
        $classes = $type instanceof UnionType ? array_filter($type->getTypes(), static fn (Type $t) => $t instanceof ObjectType && !$t instanceof EnumType) : [];
        $hint = match (true) {
            1 === \count($classes) => ' Type the member with the class alone, and let the class accept the scalar with #[Node(acceptAndWrap: [...], wrapKey: ...)].',
            [] !== $classes => ' Map a key to each class of the union with #[Node(types: [...])].',
            default => '',
        };

        return new \LogicException(\sprintf('The type "%s" of "%s::$%s" cannot be mapped to a configuration node.', $member->type, $class, $member->name).$hint);
    }

    /**
     * Tells whether a type is a class that is not an enum, or a union of them.
     */
    private static function isClassType(Type $type): bool
    {
        foreach ($type instanceof UnionType ? $type->getTypes() : [$type] as $t) {
            if (!$t instanceof ObjectType || $t instanceof EnumType) {
                return false;
            }
        }

        return true;
    }
}
