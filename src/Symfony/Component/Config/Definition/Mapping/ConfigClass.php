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
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\ConfigurableInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\NumericNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeIdentifier;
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
    private static TypeResolver $typeResolver;

    /**
     * @var array<class-string, true>
     */
    private array $classesBeingConfigured = [];

    /**
     * @param class-string<T> $class
     */
    public function __construct(
        private readonly string $class,
    ) {
    }

    /**
     * Returns the configuration class that the public loadConfig() method of the subject receives first, if it declares one.
     *
     * @return self<object>|null
     */
    public static function ofSubject(ConfigurableInterface $subject): ?self
    {
        if (!method_exists($subject, 'loadConfig') || !($method = new \ReflectionMethod($subject, 'loadConfig'))->isPublic() || $method->isStatic()) {
            return null;
        }

        $type = ($method->getParameters()[0] ?? null)?->getType();

        // a loadConfig() method that receives no class predates this convention and is left alone
        return $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? new self($type->getName()) : null;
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
        $this->configureClass($node, $this->class, null, true);
    }

    /**
     * Creates an instance of the class from a processed configuration.
     *
     * @param string $path The path of the processed configuration, for error messages
     *
     * @return T
     *
     * @throws InvalidConfigurationException when the configuration cannot fill the class
     */
    public function hydrate(array $config, string $path = ''): object
    {
        return self::hydrateClass($this->class, $config, $path);
    }

    /**
     * @param class-string $class
     * @param string|null  $keyFromMap The key of the member that the hydration fills with the key of the map holding the instance
     * @param bool         $toggled    Whether the node already has the "enabled" child of a section that can be enabled or disabled
     */
    private function configureClass(ArrayNodeDefinition $node, string $class, ?object $defaults, bool $requirable, ?string $keyFromMap = null, bool $toggled = false): void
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
        } finally {
            unset($this->classesBeingConfigured[$class]);
        }
    }

    private function appendMember(ArrayNodeDefinition $parent, string $class, Member $member, ?object $defaults, bool $requirable): void
    {
        [$hasDefault, $default] = null !== $defaults ? self::readMember($defaults, $member) : [false, null];

        if (!$hasDefault) {
            $hasDefault = $member->hasDefault;
            $default = $member->default;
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

            if (!$nullable) {
                $this->configureClass($node, $objectClass, $default instanceof $objectClass ? $default : null, $requirable);

                if ($hasDefault) {
                    $node->addDefaultsIfNotSet();
                } elseif ($requirable) {
                    $node->isRequired();
                }
            } elseif ($hasDefault && null === $default) {
                // the members are checked when the section is enabled, as a disabled section is finalized with its defaults
                $node->canBeEnabled();
                $this->configureClass($node, $objectClass, null, false, toggled: true);
            } elseif ($default instanceof $objectClass) {
                $node->canBeDisabled();
                $this->configureClass($node, $objectClass, $default, false, toggled: true);
            } else {
                throw new \LogicException(\sprintf('The nullable member "%s::$%s" must default to null, to be disabled by default, or to an instance, to be enabled by default.', $class, $member->name));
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
            $node->defaultValue(self::dehydrate($default));
        } elseif ($requirable) {
            $node->isRequired();
        }

        self::applyNodeAttribute($node, $member, $class);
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
            $this->configureClass($node->arrayPrototype(), $valueType->getClassName(), null, true, $keyAttribute);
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

        if ($attribute->acceptAndWrap) {
            if (!$node instanceof ArrayNodeDefinition) {
                throw new \LogicException(\sprintf('Only a list, a map or a class can accept and wrap other types, but "%s::$%s" is of type "%s".', $class, $member->name, $member->type));
            }

            $node->acceptAndWrap($attribute->acceptAndWrap, $attribute->wrapKey);
        }
    }

    /**
     * @param class-string $class
     */
    private static function hydrateClass(string $class, array $config, string $path): object
    {
        $values = [];

        foreach (self::getMembers($class) as $member) {
            $memberPath = '' === $path ? $member->key : $path.'.'.$member->key;

            if (!\array_key_exists($member->key, $config)) {
                if ($member->hasDefault) {
                    continue;
                }

                $e = new InvalidConfigurationException(\sprintf('The child config "%s" under "%s" must be configured.', $member->key, $path));
                $e->setPath($path);

                throw $e;
            }

            $values[$member->name] = self::hydrateValue($member->type, $config[$member->key], $memberPath, $class, $member, $member->node?->keyAttribute);
        }

        if ($envValues = array_filter($values, static fn (mixed $value) => $value instanceof EnvValue)) {
            return self::createLazyInstance($class, $values, $envValues, $path);
        }

        try {
            if ((new \ReflectionClass($class))->getConstructor()) {
                return new $class(...$values);
            }

            $object = new $class();
            foreach ($values as $name => $value) {
                $object->$name = $value;
            }

            return $object;
        } catch (\Exception|\TypeError|\ValueError $e) {
            $e = new InvalidConfigurationException(\sprintf('Invalid configuration for path "%s": ', $path).$e->getMessage(), 0, $e);
            $e->setPath($path);

            throw $e;
        }
    }

    private static function hydrateValue(Type $type, mixed $value, string $path, string $class, Member $member, ?string $keyAttribute = null): mixed
    {
        if (null === $value && $type->isNullable()) {
            return null;
        }

        $nullable = $type instanceof NullableType;
        if ($nullable) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof EnumType) {
            return \is_string($value) && BaseNode::isPlaceholder($value) ? self::createEnvValue($path, $class, $member) : $value;
        }

        if (null !== $member->node?->types && self::isClassType($type)) {
            return self::hydrateVariant($value, $path, $member);
        }

        if (null !== $factory = self::getValueFactory($type, $member->node)) {
            return self::hydrateValueObject($factory[0], $value, $path, $class, $member);
        }

        if ($type instanceof ArrayShapeType) {
            return self::hydrateShape($type, $value, $path, $class, $member);
        }

        if ($type instanceof ObjectType) {
            // a section that can be enabled or disabled is null when it is disabled
            if ($nullable && false === ($value['enabled'] ?? true)) {
                return null;
            }

            return self::hydrateClass($type->getClassName(), $value, $path);
        }

        if ($type instanceof CollectionType) {
            $itemType = $type->getCollectionValueType();
            $injectsKey = null !== $keyAttribute && self::declaresKey($itemType instanceof NullableType ? $itemType->getWrappedType() : $itemType, $keyAttribute);

            foreach ($value as $key => $item) {
                if ($injectsKey && \is_array($item)) {
                    $item[$keyAttribute] ??= $key;
                }

                $value[$key] = self::hydrateValue($itemType, $item, $path.'.'.$key, $class, $member);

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

        if (\is_string($value) && BaseNode::isPlaceholder($value)) {
            return self::createEnvValue($path, $class, $member);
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

        $array = [];
        foreach (self::getMembers($value::class) as $member) {
            [$readable, $memberValue] = self::readMember($value, $member);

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
     * @param class-string $class
     *
     * @return list<Member>
     */
    private static function getMembers(string $class): array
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
                    $subjects[] = [$property, $property, $property->hasDefaultValue(), $property->getDefaultValue()];
                }
            }
        }

        $members = [];
        foreach ($subjects as [$typeSubject, $attributeSubject, $hasDefault, $default]) {
            $node = ($attributeSubject->getAttributes(Node::class)[0] ?? null)?->newInstance();
            $key = $node?->name ?? strtolower(preg_replace(['/([A-Z]+)([A-Z][a-z])/', '/([a-z\d])([A-Z])/'], '\1_\2', $typeSubject->name));

            if (isset($members[$key])) {
                throw new \LogicException(\sprintf('The members "$%s" and "$%s" of the configuration class "%s" both map to the "%s" key.', $members[$key]->name, $typeSubject->name, $class, $key));
            }

            [$type, $refinement] = self::resolveType($typeSubject, $node, $class);
            $members[$key] = new Member($typeSubject->name, $key, $type, $hasDefault, $default, $node, $refinement);
        }

        return self::$members[$class] = array_values($members);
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
            $this->configureVariants($node, $type, $member, $class, \is_object($default) ? $default : null, !$hasDefault && $requirable);

            if (!$hasDefault && $requirable) {
                $node->isRequired();
            }
        } elseif (null !== $factory = self::getValueFactory($type, $member->node)) {
            $node = $children->node($member->key, $factory[1]);

            if ($hasDefault) {
                $described = self::describeValueObject($default);
                $node->defaultValue(\is_string($described) && is_numeric($described) ? match ($factory[1]) {
                    'integer' => (int) $described,
                    'float' => (float) $described,
                    default => $described,
                } : $described);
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
     */
    private function configureVariants(ArrayNodeDefinition $node, Type $type, Member $member, string $class, ?object $default, bool $required): void
    {
        $types = $member->node->types;
        $typeKey = $member->node->typeKey;
        $accepted = $type instanceof UnionType ? $type->getTypes() : [$type];

        foreach ($types as $name => $variant) {
            if (!array_filter($accepted, static fn (Type $t) => $t instanceof ObjectType && is_a($variant, $t->getClassName(), true))) {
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

        foreach ($types as $name => $variant) {
            $this->configureClass($children->arrayNode($name), $variant, $default instanceof $variant ? $default : null, true);
        }

        if (null !== $typeKey) {
            $defaultName = null !== $default ? array_search($default::class, $types, true) : false;
            $node->beforeNormalization()->ifArray()->then(static fn (array $v) => self::nestVariantOptions($v, $typeKey, $types, false === $defaultName ? null : $defaultName))->end();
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

    private static function hydrateVariant(mixed $value, string $path, Member $member): mixed
    {
        $types = $member->node->types;
        $name = (null !== $member->node->typeKey ? $value[$member->node->typeKey] ?? null : null) ?? array_key_first(array_intersect_key($value, $types));

        if (null === $name) {
            return $member->hasDefault ? $member->default : null;
        }

        return self::hydrateClass($types[$name], $value[$name] ?? [], $path.'.'.$name);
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
            $this->appendMember($node, $class, new Member($name.'['.$key.']', (string) $key, $itemType, \array_key_exists($key, $default), $default[$key] ?? null, null), null, !$optional);
        }

        if (!$type->isSealed()) {
            $node->ignoreExtraKeys(false);
        }
    }

    private static function hydrateShape(ArrayShapeType $type, mixed $value, string $path, string $class, Member $member): mixed
    {
        foreach ($type->getShape() as $key => ['type' => $itemType]) {
            if (\array_key_exists($key, $value)) {
                $value[$key] = self::hydrateValue($itemType, $value[$key], $path.'.'.$key, $class, new Member($member->name.'['.$key.']', (string) $key, $itemType, false, null, null));

                if ($value[$key] instanceof EnvValue) {
                    return $value[$key];
                }
            }
        }

        return $value;
    }

    /**
     * Returns the factory that creates a value object from a scalar, and the type of the node of the scalar.
     *
     * @return array{\Closure(mixed): object, 'string'|'integer'|'float'|'boolean'|'scalar'}|null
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
        } elseif (\in_array($class, [\DateTimeInterface::class, \DateTimeImmutable::class, \DateTime::class, \DateTimeZone::class, \DateInterval::class], true)) {
            return [match ($class) {
                \DateTimeZone::class => static fn (string $value) => new \DateTimeZone($value),
                \DateInterval::class => static fn (string $value) => str_starts_with($value, 'P') ? new \DateInterval($value) : \DateInterval::createFromDateString($value),
                \DateTime::class => static fn (string $value) => new \DateTime($value),
                default => static fn (string $value) => new \DateTimeImmutable($value),
            }, 'string'];
        } elseif (method_exists($class, 'fromString') && ($method = new \ReflectionMethod($class, 'fromString'))->isStatic() && $method->isPublic()) {
            // the convention of value objects such as Uuid or Dsn
            $closure = $method->getClosure();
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
        }];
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
     * Turns the default value of a value object into the scalar that the configuration tree describes.
     */
    private static function describeValueObject(mixed $value): mixed
    {
        return match (true) {
            null === $value, \is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
            $value instanceof \DateTimeZone => $value->getName(),
            $value instanceof \DateInterval && ($value->from_string ?? false) => $value->date_string,
            $value instanceof \DateInterval => rtrim(\sprintf('P%s%s%sT%s%s%s', ...array_map(static fn ($n, $unit) => $n ? $n.$unit : '', [$value->y, $value->m, $value->d, $value->h, $value->i, $value->s], ['Y', 'M', 'D', 'H', 'M', 'S'])), 'T'),
            $value instanceof \Stringable => (string) $value,
            default => throw new \LogicException(\sprintf('The default value of type "%s" cannot be described by the configuration tree, as it does not implement "Stringable".', get_debug_type($value))),
        };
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
                return [[]];
            }

            $name = array_search($value::class, $member->node->types, true);

            return [[$name => self::dehydrate($value)] + (null !== $member->node->typeKey ? [$member->node->typeKey => $name] : [])];
        }

        if ($type instanceof CollectionType && null !== self::getValueFactory($type->getCollectionValueType(), $member->node)) {
            return [array_map(self::describeValueObject(...), $value ?? [])];
        }

        return null !== self::getValueFactory($type, $member->node) ? [self::describeValueObject($value)] : null;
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

    private static function createEnvValue(string $path, string $class, Member $member): EnvValue
    {
        return new EnvValue(\sprintf('The value of "%s" is an env var, which the member "%s::$%s" of type "%s" cannot hold while the container is compiled. Read it from an instance created once the container runs, resolve it at compile time with #[Node(resolvesAtCompileTime: true)], or accept a string in the type of the member.', $path, $class, $member->name, $member->type));
    }

    /**
     * Creates an instance whose members that need the value of an env var throw when they are read.
     *
     * @param class-string             $class
     * @param array<string, EnvValue> $envValues
     */
    private static function createLazyInstance(string $class, array $values, array $envValues, string $path): object
    {
        $reflection = new \ReflectionClass($class);
        $message = implode(' ', array_map(static fn (EnvValue $value) => $value->message, $envValues));
        $properties = [];

        foreach (self::getMembers($class) as $member) {
            if (!$reflection->hasProperty($member->name) || ($reflection->getConstructor() && !$reflection->getProperty($member->name)->isPromoted())) {
                // the constructor needs the value of the env var to fill the member
                $e = new InvalidConfigurationException($message);
                $e->setPath($path);

                throw $e;
            }

            if (\array_key_exists($member->name, $values) && !isset($envValues[$member->name])) {
                $properties[$member->name] = $values[$member->name];
            } elseif (!isset($envValues[$member->name]) && $member->hasDefault) {
                $properties[$member->name] = $member->default;
            }
        }

        $instance = $reflection->newLazyGhost(static function () use ($message): never {
            throw new \LogicException($message);
        });

        foreach ($properties as $name => $value) {
            $reflection->getProperty($name)->setRawValueWithoutLazyInitialization($instance, $value);
        }

        return $instance;
    }

    private static function createUnmappableTypeException(string $class, Member $member): \LogicException
    {
        $type = $member->type instanceof NullableType ? $member->type->getWrappedType() : $member->type;
        $hint = $type instanceof UnionType && array_filter($type->getTypes(), static fn (Type $t) => $t instanceof ObjectType)
            ? ' Map a key to each class of the union with #[Node(types: [...])].'
            : '';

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
