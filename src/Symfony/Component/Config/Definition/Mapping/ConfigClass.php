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
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;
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
            $node = self::createLeaf($children, $member->key, $innerType) ?? throw new \LogicException(\sprintf('The type "%s" of "%s::$%s" cannot be mapped to a configuration node.', $type, $class, $member->name));
        }

        if ($hasDefault) {
            $node->defaultValue(self::dehydrate($default));
        } elseif ($requirable) {
            $node->isRequired();
        }

        self::applyNodeAttribute($node, $member, $class);
    }

    private function configurePrototype(ArrayNodeDefinition $node, CollectionType $type, ?Member $member, string $class): void
    {
        $valueType = $type->getCollectionValueType();
        $keyAttribute = $member?->node?->keyAttribute;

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

        if ($valueType instanceof ObjectType && !$valueType instanceof EnumType) {
            $this->configureClass($node->arrayPrototype(), $valueType->getClassName(), null, true, $keyAttribute);
        } elseif ($valueType instanceof CollectionType) {
            $this->configurePrototype($node->arrayPrototype(), $valueType, null, $class);
        } elseif ($valueType instanceof EnumType) {
            $node->enumPrototype()->enumFqcn($valueType->getClassName());
        } elseif ($valueType instanceof BuiltinType && TypeIdentifier::MIXED === $valueType->getTypeIdentifier()) {
            $node->variablePrototype();
        } elseif ($valueType instanceof BuiltinType && \in_array($identifier = $valueType->getTypeIdentifier(), self::SCALARS, true)) {
            $node->prototype(match ($identifier) {
                TypeIdentifier::INT => 'integer',
                TypeIdentifier::FLOAT => 'float',
                TypeIdentifier::STRING => 'string',
                default => 'boolean',
            });
        } elseif (self::isScalarUnion($valueType)) {
            $node->scalarPrototype();
        } else {
            throw new \LogicException(\sprintf('The type "%s" of the items of "%s::$%s" cannot be mapped to a configuration node.', $valueType, $class, $member?->name));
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

    private static function createLeaf(NodeBuilder $children, string $key, Type $type): ?NodeDefinition
    {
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
            return $value;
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
            }

            return $value;
        }

        if (\is_int($value) && $type instanceof BuiltinType && TypeIdentifier::FLOAT === $type->getTypeIdentifier()) {
            return (float) $value;
        }

        if ($type->accepts($value)) {
            return $value;
        }

        $message = \is_string($value) && BaseNode::isPlaceholder($value)
            ? \sprintf('The value of "%s" is an env var, which the member "%s::$%s" of type "%s" cannot hold while the container is compiled. Resolve it at compile time with #[Node(resolvesAtCompileTime: true)], or accept a string in the type of the member.', $path, $class, $member->name, $member->type)
            : \sprintf('Invalid type for path "%s". Expected "%s", but got "%s".', $path, $type, get_debug_type($value));

        $e = new InvalidConfigurationException($message);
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
            throw new \LogicException(\sprintf('The configuration class "%s" must be a user-defined class that can be instantiated.', $class));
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
            $nativeType = $typeSubject->getType();
            if (!class_exists(PhpDocParser::class) && $nativeType && str_contains((string) $nativeType, 'array')) {
                throw new \LogicException(\sprintf('Reading the type of the items of "%s::$%s" requires the PHPDoc parser. Try running "composer require phpstan/phpdoc-parser".', $class, $typeSubject->name));
            }

            $node = ($attributeSubject->getAttributes(Node::class)[0] ?? null)?->newInstance();
            $key = $node?->name ?? strtolower(preg_replace(['/([A-Z]+)([A-Z][a-z])/', '/([a-z\d])([A-Z])/'], '\1_\2', $typeSubject->name));

            if (isset($members[$key])) {
                throw new \LogicException(\sprintf('The members "$%s" and "$%s" of the configuration class "%s" both map to the "%s" key.', $members[$key]->name, $typeSubject->name, $class, $key));
            }

            $members[$key] = new Member($typeSubject->name, $key, (self::$typeResolver ??= TypeResolver::create())->resolve($typeSubject), $hasDefault, $default, $node);
        }

        return self::$members[$class] = array_values($members);
    }
}
