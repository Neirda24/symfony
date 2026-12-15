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
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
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
            [$type, $doc] = self::getInputType($class, $member, $name);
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
     * Tells whether the given configuration class declares the with() method that matches its members, whatever its formatting.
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

        return self::normalizeCode(self::dumpWithMethod($class)) === self::normalizeCode($method->getDocComment()."\n".implode('', $lines));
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
     * @param class-string $class
     *
     * @return array{string, string|null} The native type that the parameter of the member accepts, and its PHPDoc type when it tells more
     */
    private static function getInputType(string $class, Member $member, \Closure $name): array
    {
        $nullable = $member->type instanceof NullableType;
        $type = $nullable ? $member->type->getWrappedType() : $member->type;
        $param = 'ParamConfigurator';

        if (($type instanceof BuiltinType && TypeIdentifier::MIXED === $type->getTypeIdentifier()) || null !== $member->node?->definition) {
            // the node that a definition hook returns accepts what no type of the class tells
            return ['mixed', null];
        }

        $sectionClass = self::getSectionClass($type, $member->node);
        $classNode = null !== $sectionClass ? self::getClassNode($sectionClass) : null;
        $wrapped = array_values(array_intersect([...$member->node?->acceptAndWrap ?? [], ...$classNode?->acceptAndWrap ?? []], ['string', 'int', 'bool']));
        $docs = null;

        if (null !== $member->node?->types && self::isClassType($type)) {
            $classes = array_values(array_unique($member->node->types));
            $types = [...array_map($name, $classes), 'Partial', 'array'];
            $docs = [self::describeObjects($classes, $name), 'array<string, mixed>'];
        } elseif (null !== $sectionClass) {
            // a section that can be enabled or disabled also takes a boolean, and null to disable it
            $types = [$name($sectionClass), 'Partial', 'array', ...$wrapped, ...($wrapped ? [$param] : []), ...($nullable ? ['bool'] : [])];
            $docs = [self::describeObjects([$sectionClass], $name), 'array<string, mixed>', ...\array_slice($types, 3)];
        } elseif (null !== $nodeType = ConfigClass::getValueObjectNodeType($type, $member->node)) {
            $types = [$name($type->getClassName()), ...self::getScalarTypes($nodeType), $param];
        } elseif ($type instanceof EnumType) {
            $types = [$name($type->getClassName()), ...($type instanceof BackedEnumType ? [$type->getBackingType()->getTypeIdentifier()->value] : []), $param];
            $docs = [self::describeEnum($type, $name), $param];
        } elseif ($type instanceof CollectionType) {
            $types = ['array', ...$wrapped, ...($wrapped ? [$param] : [])];
            $docs = [self::describeCollection($member, $type, $member->refinement, $name), ...\array_slice($types, 1)];
        } elseif (ConfigClass::isVariableUnion($type)) {
            $types = [...array_map(static fn (Type $t): string => match (true) {
                $t->isIdentifiedBy(TypeIdentifier::ARRAY) => 'array',
                $t->isIdentifiedBy(TypeIdentifier::TRUE, TypeIdentifier::FALSE) => 'bool',
                default => (string) $t,
            }, $type->getTypes()), $param];
            // the PHPDoc tells the items of the arrays, when the member types them
            $docs = [...array_map(static fn (Type $t): string => (string) $t, $type->getTypes()), $param];
        } else {
            $types = [$param];
            foreach ($type instanceof UnionType ? $type->getTypes() : [$type] as $scalar) {
                $identifier = $scalar->getTypeIdentifier();
                array_unshift($types, \in_array($identifier, [TypeIdentifier::TRUE, TypeIdentifier::FALSE], true) ? 'bool' : $identifier->value);
            }
            $docs = [self::describeScalar($type, $member->refinement, $member->node, $name) ?? implode('|', \array_slice($types, 0, -1)), $param];
        }

        $docs ??= $types;
        $hookTypes = array_filter([
            null !== $member->node ? ConfigClass::getNormalizationType($member->node, $class, $member->name) : null,
            null !== $classNode ? ConfigClass::getNormalizationType($classNode, $sectionClass) : null,
        ]);

        // a normalization hook receives the values its parameter accepts, and lets the other ones reach the node
        foreach ($hookTypes as $hookType) {
            foreach ($hookType instanceof UnionType ? $hookType->getTypes() : [$hookType] as $accepted) {
                if ($accepted->isIdentifiedBy(TypeIdentifier::NULL)) {
                    $nullable = true;

                    continue;
                }

                if (null === $native = self::getNativeType($accepted, $name)) {
                    return ['mixed', null];
                }

                $doc = self::describeType($accepted, $name);

                if ($native !== $doc || !\in_array($native, $types, true)) {
                    $docs[] = $doc;
                }
                $types[] = $native;
            }
        }

        $native = implode('|', array_unique([...$types, ...($nullable ? ['null'] : []), 'NotSet']));
        $doc = implode('|', array_unique([...$docs, ...($nullable ? ['null'] : []), 'NotSet']));

        return [$native, $doc !== $native ? $doc : null];
    }

    /**
     * Returns the PHPDoc type of the items of a collection member.
     *
     * @param \Closure(class-string): string $name
     */
    private static function describeItemType(Member $member, Type $type, ?Refinement $refinement, \Closure $name): string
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
            return self::describeEnum($wrappedType, $name).$null;
        }

        if ($wrappedType instanceof CollectionType) {
            return self::describeCollection($member, $wrappedType, $refinement, $name).$null;
        }

        return (self::describeScalar($wrappedType, $refinement, null, $name) ?? self::describeType($wrappedType, $name)).$null;
    }

    /**
     * @param \Closure(class-string): string $name
     */
    private static function describeCollection(Member $member, CollectionType $type, ?Refinement $refinement, \Closure $name): string
    {
        if ($type instanceof ArrayShapeType) {
            return (string) $type;
        }

        return self::formatCollection($type, self::describeItemType($member, $type->getCollectionValueType(), $refinement?->items, $name));
    }

    private static function formatCollection(CollectionType $type, string $item): string
    {
        if ($type->isList()) {
            return 'list<'.$item.'>';
        }

        $key = $type->getCollectionKeyType();
        $anyKey = $key instanceof UnionType && $key->isIdentifiedBy(TypeIdentifier::INT) && $key->isIdentifiedBy(TypeIdentifier::STRING);

        return match (true) {
            $anyKey && 'mixed' === $item => 'array',
            $anyKey => 'array<'.$item.'>',
            default => 'array<'.$key.', '.$item.'>',
        };
    }

    /**
     * @param \Closure(class-string): string $name
     */
    private static function describeEnum(EnumType $type, \Closure $name): string
    {
        $enum = $name($type->getClassName());

        return $type instanceof BackedEnumType ? $enum.'|value-of<'.$enum.'>' : $enum;
    }

    /**
     * Returns the PHPDoc type of a scalar refined by its PHPDoc or its #[Node] attribute, or null when nothing refines it.
     *
     * @param \Closure(class-string): string $name
     */
    private static function describeScalar(Type $type, ?Refinement $refinement, ?Node $node, \Closure $name): ?string
    {
        $scalars = $type instanceof UnionType ? $type->getTypes() : [$type];

        foreach ($scalars as $scalar) {
            if (!$scalar instanceof BuiltinType) {
                return null;
            }
        }

        if (null !== $values = $node?->values ?? $refinement?->values) {
            $values = array_values(array_filter($values, static fn (mixed $value): bool => null !== $value));
            $bool = \in_array(true, $values, true) && \in_array(false, $values, true);
            $literals = $bool ? ['bool'] : [];

            foreach ($values as $value) {
                if (!\is_scalar($value)) {
                    return null;
                }

                if (!$bool || !\is_bool($value)) {
                    $literals[] = \is_bool($value) ? ($value ? 'true' : 'false') : var_export($value, true);
                }
            }

            return implode('|', $literals);
        }

        $min = $node?->min ?? $refinement?->min;
        $max = $node?->max ?? $refinement?->max;
        $types = $plain = [];

        foreach ($scalars as $scalar) {
            $identifier = $scalar->getTypeIdentifier();
            $plain[] = \in_array($identifier, [TypeIdentifier::TRUE, TypeIdentifier::FALSE], true) ? 'bool' : $identifier->value;
            $types[] = match (true) {
                TypeIdentifier::INT === $identifier && (\is_int($min) || \is_int($max)) => \sprintf('int<%s, %s>', \is_int($min) ? $min : 'min', \is_int($max) ? $max : 'max'),
                TypeIdentifier::STRING === $identifier && null !== $refinement?->classOf => 'object' === $refinement->classOf ? 'class-string' : 'class-string<'.$name($refinement->classOf).'>',
                TypeIdentifier::STRING === $identifier && ($node?->cannotBeEmpty || $refinement?->cannotBeEmpty) => 'non-empty-string',
                default => end($plain),
            };
        }

        return $types !== $plain ? implode('|', array_unique($types)) : null;
    }

    /**
     * Returns the native type of a type that a normalization hook accepts, or null when it is no native type.
     *
     * @param \Closure(class-string): string $name
     */
    private static function getNativeType(Type $type, \Closure $name): ?string
    {
        return match (true) {
            $type instanceof ObjectType => $name($type->getClassName()),
            $type instanceof CollectionType => $type->isIdentifiedBy(TypeIdentifier::ARRAY) ? 'array' : ($type->isIdentifiedBy(TypeIdentifier::ITERABLE) ? 'iterable' : null),
            $type->isIdentifiedBy(TypeIdentifier::MIXED) || !$type instanceof BuiltinType => null,
            $type->isIdentifiedBy(TypeIdentifier::TRUE, TypeIdentifier::FALSE) => 'bool',
            default => $type->getTypeIdentifier()->value,
        };
    }

    /**
     * Returns the PHPDoc type of a type that a normalization hook accepts.
     *
     * @param \Closure(class-string): string $name
     */
    private static function describeType(Type $type, \Closure $name): string
    {
        return match (true) {
            $type instanceof UnionType => implode('|', array_map(static fn (Type $t): string => self::describeType($t, $name), $type->getTypes())),
            $type instanceof ArrayShapeType => (string) $type,
            $type instanceof CollectionType => self::formatCollection($type, self::describeType($type->getCollectionValueType(), $name)),
            $type instanceof ObjectType => $name($type->getClassName()),
            default => (string) $type,
        };
    }

    /**
     * Returns the tokens of a method that a reformatting keeps: no whitespace nor comment, and unions in a canonical order.
     *
     * @return list<string>
     */
    private static function normalizeCode(string $code): array
    {
        $tokens = [];
        foreach (token_get_all('<?php '.$code) as $token) {
            [$id, $text] = \is_array($token) ? $token : [null, $token];

            if (\in_array($id, [\T_OPEN_TAG, \T_WHITESPACE, \T_COMMENT], true)) {
                continue;
            }

            if (\in_array($text, [')', ']'], true) && ',' === end($tokens)) {
                // a trailing comma is a matter of style
                array_pop($tokens);
            }

            $tokens[] = \T_DOC_COMMENT === $id ? self::normalizeDocComment($text) : $text;
        }

        for ($i = 0; $i < \count($tokens); ++$i) {
            for ($j = $i + 1; '|' === ($tokens[$j] ?? null) && isset($tokens[$j + 1]); $j += 2) {
            }

            if ($j > $i + 1) {
                $union = array_values(array_filter(\array_slice($tokens, $i, $j - $i), static fn (string $t): bool => '|' !== $t));
                sort($union);
                array_splice($tokens, $i, $j - $i, [implode('|', $union)]);
            }
        }

        return $tokens;
    }

    /**
     * Returns the lines of a PHPDoc without the stars, the blank lines and the alignment, with the unions of the types in a canonical order.
     */
    private static function normalizeDocComment(string $doc): string
    {
        $lines = [];
        foreach (preg_split('/\R/', substr($doc, 3, -2)) as $line) {
            $line = preg_replace('/\s+/', ' ', trim(ltrim(trim($line), '*')));

            if (preg_match('/^@param (.+) (\$\w+)$/', $line, $matches)) {
                $line = '@param '.self::sortUnions(preg_replace('/\s+/', '', $matches[1])).' '.$matches[2];
            }

            if ('' !== $line) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    private static function sortUnions(string $type): string
    {
        $types = self::splitTopLevel($type, '|');
        foreach ($types as $i => $t) {
            if (preg_match('/^([^<{]*[<{])(.*)([>}])$/s', $t, $matches)) {
                $types[$i] = $matches[1].implode(',', array_map(self::sortUnions(...), self::splitTopLevel($matches[2], ','))).$matches[3];
            }
        }
        sort($types);

        return implode('|', $types);
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevel(string $type, string $separator): array
    {
        $parts = [''];
        for ($i = 0, $depth = 0; $i < \strlen($type); ++$i) {
            $depth += match ($type[$i]) { '<', '{', '(' => 1, '>', '}', ')' => -1, default => 0 };

            if (0 === $depth && $separator === $type[$i]) {
                $parts[] = '';
            } else {
                $parts[\count($parts) - 1] .= $type[$i];
            }
        }

        return $parts;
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
