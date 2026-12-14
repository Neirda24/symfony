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

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Loader\ParamConfigurator;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * Dumps the with() method that types the partial configurations of a class, and the PHP code that writes a configuration with it.
 */
final class ConfigClassDumper
{
    /**
     * Returns the code of the with() method to declare in the given configuration class.
     *
     * @param class-string $class
     */
    public static function dumpWithMethod(string $class): string
    {
        $parameters = $docs = [];
        $name = self::getNamer($class);
        foreach (ConfigClass::getMembers($class) as $member) {
            [$type, $doc] = self::getInputType($member, $name);
            $parameters[] = \sprintf("        %s \$%s = NotSet::Value,\n", $type, $member->name);

            if (null !== $doc) {
                $docs[] = \sprintf("     * @param %s \$%s\n", $doc, $member->name);
            }
        }

        return "    /**\n     * States the members to set, and leaves the other ones to the configurations this one is merged with.\n     *\n"
            .implode('', $docs).($docs ? "     *\n" : '')
            ."     * @return Partial<self>\n     */\n"
            .\sprintf("    public static function with(\n%s    ): Partial {\n        return Partial::of(self::class, ...get_defined_vars());\n    }\n", implode('', $parameters));
    }

    /**
     * Returns the classes that the file of a configuration class imports for its with() method.
     *
     * @return list<class-string>
     */
    public static function getWithMethodImports(): array
    {
        return [NotSet::class, Partial::class, ParamConfigurator::class];
    }

    /**
     * Tells whether the given configuration class declares the with() method that matches its members.
     *
     * @param class-string $class
     */
    public static function isWithMethodFresh(string $class): bool
    {
        if (!method_exists($class, 'with')) {
            return false;
        }

        $method = new \ReflectionMethod($class, 'with');
        $lines = \array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);

        return self::dumpWithMethod($class) === '    '.$method->getDocComment()."\n".implode('', $lines);
    }

    /**
     * Returns the PHP expression that states the given configuration array with the given class.
     *
     * @param class-string $class
     */
    public static function dumpConfig(string $class, array $config, string $indent = ''): string
    {
        $members = array_column(ConfigClass::getMembers($class), null, 'key');

        if (array_diff_key($config, $members)) {
            // a key that is no member is a shortcut that only the tree knows how to normalize
            return self::export($config, $indent);
        }

        $code = method_exists($class, 'with') ? \sprintf("\\%s::with(\n", $class) : \sprintf("\\%s::of(\\%s::class,\n", Partial::class, $class);

        foreach ($config as $key => $value) {
            $code .= \sprintf("%s    %s: %s,\n", $indent, $members[$key]->name, self::dumpValue($members[$key], $members[$key]->type, $value, $indent.'    '));
        }

        return $code.$indent.')';
    }

    /**
     * Returns the PHP expression that states the value of a member, or of an item of a member, with the classes of its type.
     */
    private static function dumpValue(Member $member, Type $type, mixed $value, string $indent): string
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        if (!\is_array($value) || self::isNormalized($member, $type)) {
            return self::export($value, $indent);
        }

        if (null !== $member->node?->types && self::isClassType($type)) {
            return self::dumpVariant($member, $value, $indent);
        }

        if (null !== $class = self::getSectionClass($type, $member->node)) {
            return self::dumpConfig($class, $value, $indent);
        }

        if (!$type instanceof CollectionType || !$value) {
            return self::export($value, $indent);
        }

        $items = '';
        foreach ($value as $key => $item) {
            $items .= \sprintf("%s    %s%s,\n", $indent, array_is_list($value) ? '' : var_export($key, true).' => ', self::dumpValue($member, $type->getCollectionValueType(), $item, $indent.'    '));
        }

        return "[\n".$items.$indent.']';
    }

    /**
     * Returns the PHP expression that states the options of the type that a configuration selects among the classes of a member.
     */
    private static function dumpVariant(Member $member, array $value, string $indent): string
    {
        $types = $member->node->types;
        $typeKey = $member->node->typeKey;
        $options = array_diff_key($value, $types, null !== $typeKey ? [$typeKey => true] : []);
        $selected = array_keys(array_intersect_key($value, $types));
        $name = null !== $typeKey ? $value[$typeKey] ?? null : null;

        if (null === $name && null !== $typeKey && $options && \is_object($member->default)) {
            // options set next to the type key go to the type of the default object
            $name = array_search($member->default::class, $types, true);
        }

        $name ??= 1 === \count($selected) ? $selected[0] : null;

        if (!\is_string($name) || !isset($types[$name]) || array_diff($selected, [$name]) || ($options && null === $typeKey) || !\is_array($value[$name] ?? [])) {
            // a configuration that selects no single type is left to the tree
            return self::export($value, $indent);
        }

        return self::dumpConfig($types[$name], $options + ($value[$name] ?? []), $indent);
    }

    /**
     * @return \Closure(class-string): string
     */
    private static function getNamer(string $class): \Closure
    {
        $reflection = new \ReflectionClass($class);
        $source = file_get_contents($reflection->getFileName());

        // a class of the same namespace, or one that the file imports, goes by its short name
        return static fn (string $name) => str_contains($source, 'use '.$name.';') || $reflection->getNamespaceName() === substr($name, 0, (int) strrpos($name, '\\'))
            ? substr($name, strrpos($name, '\\') + 1)
            : '\\'.$name;
    }

    /**
     * Returns the configuration class of a section, which a value object is not.
     *
     * @return class-string|null
     */
    private static function getSectionClass(Type $type, ?Node $node): ?string
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        return $type instanceof ObjectType && !$type instanceof EnumType && null === ConfigClass::getValueObjectNodeType($type, $node) ? $type->getClassName() : null;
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

    /**
     * Tells whether a hook lets the node of a member accept other values than the ones of its type.
     */
    private static function isNormalized(Member $member, Type $type): bool
    {
        if (null !== $member->node?->normalize || null !== $member->node?->definition) {
            return true;
        }

        $class = self::getSectionClass($type, $member->node);

        return null !== $class && null !== self::getClassNode($class)?->normalize;
    }

    /**
     * @param class-string $class
     */
    private static function getClassNode(string $class): ?Node
    {
        return ((new \ReflectionClass($class))->getAttributes(Node::class)[0] ?? null)?->newInstance();
    }

    private static function export(mixed $value, string $indent): string
    {
        if ($value instanceof \UnitEnum) {
            return '\\'.$value::class.'::'.$value->name;
        }

        if (!\is_array($value)) {
            return null === $value ? 'null' : var_export($value, true);
        }

        if (!$value) {
            return '[]';
        }

        $code = '';
        foreach ($value as $k => $v) {
            $code .= \sprintf("%s    %s%s,\n", $indent, array_is_list($value) ? '' : var_export($k, true).' => ', self::export($v, $indent.'    '));
        }

        return "[\n".$code.$indent.']';
    }

    /**
     * @return array{string, string|null} The native type that the parameter of the member accepts, and its PHPDoc type when it tells more
     */
    private static function getInputType(Member $member, \Closure $name): array
    {
        $nullable = $member->type instanceof NullableType;
        $type = $nullable ? $member->type->getWrappedType() : $member->type;
        $param = 'ParamConfigurator';
        $notSet = 'NotSet';
        $doc = null;

        if (($type instanceof BuiltinType && TypeIdentifier::MIXED === $type->getTypeIdentifier()) || self::isNormalized($member, $type)) {
            // a hook that normalizes or replaces the node accepts what it turns into the type
            return ['mixed', null];
        }

        $sectionClass = self::getSectionClass($type, $member->node);
        $wrapped = array_values(array_intersect([...$member->node?->acceptAndWrap ?? [], ...(null !== $sectionClass ? self::getClassNode($sectionClass)?->acceptAndWrap ?? [] : [])], ['string', 'int', 'bool']));

        if (null !== $member->node?->types && self::isClassType($type)) {
            $classes = array_values(array_unique($member->node->types));
            $types = [...array_map($name, $classes), 'Partial', 'array'];
            $doc = \sprintf('%s|array<string, mixed>%s|%s', self::describeObjects($classes, $name), $nullable ? '|null' : '', $notSet);
        } elseif (null !== $sectionClass) {
            // a section that can be enabled or disabled also takes a boolean, and null to disable it
            $types = [$name($sectionClass), 'Partial', 'array', ...$wrapped, ...($wrapped ? [$param] : []), ...($nullable ? ['bool'] : [])];
            $doc = \sprintf('%s|array<string, mixed>%s|%s', self::describeObjects([$sectionClass], $name), implode('', array_map(static fn ($t) => '|'.$t, array_unique([...$wrapped, ...($nullable ? ['bool', 'null'] : [])]))), $notSet);
        } elseif (null !== $nodeType = ConfigClass::getValueObjectNodeType($type, $member->node)) {
            $types = [$name($type->getClassName()), ...self::getScalarTypes($nodeType), $param];
        } elseif ($type instanceof EnumType) {
            $types = [$name($type->getClassName()), ...($type instanceof BackedEnumType ? [$type->getBackingType()->getTypeIdentifier()->value] : []), $param];
        } elseif ($type instanceof CollectionType) {
            $types = ['array', ...$wrapped, ...($wrapped ? [$param] : [])];
            $doc = \sprintf('%s<%s>%s|%s', $type->isList() ? 'list' : 'array', self::describeItemType($member, $type->getCollectionValueType(), $name), implode('', array_map(static fn ($t) => '|'.$t, [...$wrapped, ...($nullable ? ['null'] : [])])), $notSet);
        } else {
            $types = [$param];
            foreach ($type instanceof UnionType ? $type->getTypes() : [$type] as $scalar) {
                $identifier = $scalar->getTypeIdentifier();
                array_unshift($types, \in_array($identifier, [TypeIdentifier::TRUE, TypeIdentifier::FALSE], true) ? 'bool' : $identifier->value);
            }
        }

        if ($nullable) {
            $types[] = 'null';
        }

        return [implode('|', array_unique([...$types, $notSet])), $doc];
    }

    /**
     * Returns the PHPDoc type of the items of a collection member.
     *
     * @param \Closure(class-string): string $name
     */
    private static function describeItemType(Member $member, Type $type, \Closure $name): string
    {
        $nullable = $type instanceof NullableType;
        $wrappedType = $nullable ? $type->getWrappedType() : $type;
        $null = $nullable ? '|null' : '';

        if (null !== $member->node?->types && self::isClassType($wrappedType)) {
            return self::describeObjects(array_values(array_unique($member->node->types)), $name).'|array<string, mixed>'.$null;
        }

        if (null !== $class = self::getSectionClass($wrappedType, $member->node)) {
            return self::describeObjects([$class], $name).'|array<string, mixed>'.$null;
        }

        if (null !== $nodeType = ConfigClass::getValueObjectNodeType($wrappedType, $member->node)) {
            return implode('|', [$name($wrappedType->getClassName()), ...self::getScalarTypes($nodeType)]).$null;
        }

        if ($wrappedType instanceof EnumType) {
            return $name($wrappedType->getClassName()).($wrappedType instanceof BackedEnumType ? '|'.$wrappedType->getBackingType()->getTypeIdentifier()->value : '').$null;
        }

        return (string) $type;
    }

    /**
     * Returns the PHPDoc type of the instances and of the partial instances of the given classes.
     *
     * @param list<class-string>             $classes
     * @param \Closure(class-string): string $name
     */
    private static function describeObjects(array $classes, \Closure $name): string
    {
        $names = implode('|', array_map($name, $classes));

        return \sprintf('%s|Partial<%s>', $names, $names);
    }

    /**
     * @param 'string'|'integer'|'float'|'boolean'|'scalar' $nodeType
     *
     * @return list<string>
     */
    private static function getScalarTypes(string $nodeType): array
    {
        return match ($nodeType) {
            'integer' => ['int'],
            'float' => ['float'],
            'boolean' => ['bool'],
            'scalar' => ['string', 'int', 'float', 'bool'],
            default => ['string'],
        };
    }
}
