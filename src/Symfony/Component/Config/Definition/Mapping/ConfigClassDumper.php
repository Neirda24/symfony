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
            $type = $members[$key]->type instanceof NullableType ? $members[$key]->type->getWrappedType() : $members[$key]->type;
            $itemClass = $type instanceof CollectionType ? self::getConfigClass($type->getCollectionValueType()) : null;

            if (\is_array($value) && $valueClass = self::getConfigClass($type)) {
                $value = self::dumpConfig($valueClass, $value, $indent.'    ');
            } elseif (\is_array($value) && $itemClass) {
                $items = '';
                foreach ($value as $k => $item) {
                    $items .= \sprintf("%s        %s%s,\n", $indent, array_is_list($value) ? '' : var_export($k, true).' => ', \is_array($item) ? self::dumpConfig($itemClass, $item, $indent.'        ') : self::export($item, $indent.'        '));
                }
                $value = "[\n".$items.$indent.'    ]';
            } else {
                $value = self::export($value, $indent.'    ');
            }

            $code .= \sprintf("%s    %s: %s,\n", $indent, $members[$key]->name, $value);
        }

        return $code.$indent.')';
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
     * @return class-string|null
     */
    private static function getConfigClass(Type $type): ?string
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        return $type instanceof ObjectType && !$type instanceof EnumType ? $type->getClassName() : null;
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

        if ($type instanceof BuiltinType && TypeIdentifier::MIXED === $type->getTypeIdentifier()) {
            return ['mixed', null];
        }

        if ($class = self::getConfigClass($type)) {
            // a section that can be enabled or disabled also takes a boolean, and null to disable it
            $types = [$name($class), 'Partial', 'array', ...($nullable ? ['bool'] : [])];
            $doc = \sprintf('%s|Partial<%1$s>|array<string, mixed>%s|%s', $name($class), $nullable ? '|bool|null' : '', $notSet);
        } elseif ($type instanceof EnumType) {
            $types = [$name($type->getClassName()), ...($type instanceof BackedEnumType ? [$type->getBackingType()->getTypeIdentifier()->value] : []), $param];
        } elseif ($type instanceof CollectionType) {
            $wrapped = array_intersect($member->node?->acceptAndWrap ?? [], ['string', 'int', 'bool']);
            $types = ['array', ...$wrapped, ...($wrapped ? [$param] : [])];
            $itemClass = self::getConfigClass($type->getCollectionValueType());
            $itemType = $itemClass ? \sprintf('%s|Partial<%1$s>|array<string, mixed>', $name($itemClass)) : (string) $type->getCollectionValueType();
            $doc = \sprintf('%s<%s>%s|%s', $type->isList() ? 'list' : 'array', $itemType, implode('', array_map(static fn ($t) => '|'.$t, [...$wrapped, ...($nullable ? ['null'] : [])])), $notSet);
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
}
