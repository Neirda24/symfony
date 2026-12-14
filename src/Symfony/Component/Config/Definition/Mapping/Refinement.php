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

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;

/**
 * The constraints that the PHPDoc type of a member adds to its native type, which TypeInfo does not keep.
 *
 * @internal
 */
final class Refinement
{
    private const NON_EMPTY_STRINGS = ['non-empty-string', 'non-falsy-string', 'truthy-string', 'non-empty-lowercase-string', 'non-empty-uppercase-string', 'non-empty-literal-string'];
    private const INT_BOUNDS = ['positive-int' => [1, null], 'non-negative-int' => [0, null], 'negative-int' => [null, -1], 'non-positive-int' => [null, 0]];
    private const COLLECTIONS = ['array', 'list', 'iterable', 'non-empty-array', 'non-empty-list'];

    private static Lexer $lexer;
    private static PhpDocParser $parser;

    /**
     * @param list<mixed>|null $values  The values that the member accepts, from literal types or value-of<Enum>
     * @param string|null      $classOf The class that the class name of a class-string<T> member must extend, "object" for any class
     */
    public function __construct(
        public readonly ?array $values = null,
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly bool $cannotBeEmpty = false,
        public readonly ?string $classOf = null,
        public readonly bool $requiresAtLeastOneElement = false,
        public readonly ?self $items = null,
    ) {
    }

    /**
     * @param \Closure(string): ?string $resolveClass Resolves a class name written in the PHPDoc of the member
     */
    public static function fromMember(\ReflectionProperty|\ReflectionParameter $subject, \Closure $resolveClass): ?self
    {
        if (!class_exists(PhpDocParser::class) || !$node = self::getTypeNode($subject)) {
            return null;
        }

        return self::fromTypeNode($node, $resolveClass);
    }

    /**
     * Tells whether a member has a PHPDoc type that only the PHPDoc parser can read.
     */
    public static function hasRefinedDocType(\ReflectionProperty|\ReflectionParameter $subject): bool
    {
        foreach (self::getDocComments($subject) as $tag => $docComment) {
            preg_match_all('/'.$tag.'\s+([^\n]+)/', $docComment, $matches);

            foreach ($matches[1] as $line) {
                // the type ends at the first space that no bracket encloses
                for ($i = 0, $depth = 0; $i < \strlen($line) && ($depth || !ctype_space($line[$i])); ++$i) {
                    $depth += match ($line[$i]) { '<', '{', '(', '[' => 1, '>', '}', ')', ']' => -1, default => 0 };
                }
                $type = substr($line, 0, $i);

                if (('@var' === $tag || str_starts_with(ltrim(substr($line, $i)), '$'.$subject->name)) && preg_match('/[<{\'"\[]|\w-\w/', $type)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function fromTypeNode(TypeNode $node, \Closure $resolveClass): ?self
    {
        $nullable = $node instanceof NullableTypeNode;
        $types = [];
        foreach ($node instanceof UnionTypeNode ? $node->types : [$nullable ? $node->type : $node] as $type) {
            if ($type instanceof IdentifierTypeNode && 'null' === strtolower($type->name)) {
                $nullable = true;
            } else {
                $types[] = $type;
            }
        }

        if (null !== $values = self::getValues($types, $resolveClass)) {
            return new self($nullable ? [...$values, null] : $values);
        }

        if (1 !== \count($types)) {
            return null;
        }

        $type = $types[0];

        if ($type instanceof ArrayTypeNode) {
            return ($items = self::fromTypeNode($type->type, $resolveClass)) ? new self(items: $items) : null;
        }

        if ($type instanceof IdentifierTypeNode) {
            $name = strtolower($type->name);

            return match (true) {
                \in_array($name, self::NON_EMPTY_STRINGS, true) => new self(cannotBeEmpty: true),
                isset(self::INT_BOUNDS[$name]) => new self(min: self::INT_BOUNDS[$name][0], max: self::INT_BOUNDS[$name][1]),
                'class-string' === $name => new self(classOf: 'object'),
                str_starts_with($name, 'non-empty-') && \in_array($name, self::COLLECTIONS, true) => new self(requiresAtLeastOneElement: true),
                default => null,
            };
        }

        if (!$type instanceof GenericTypeNode || !$type->type instanceof IdentifierTypeNode) {
            return null;
        }

        $name = strtolower($type->type->name);
        $arguments = $type->genericTypes;

        if ('int' === $name && 2 === \count($arguments)) {
            return new self(min: self::getBound($arguments[0]), max: self::getBound($arguments[1]));
        }

        if ('class-string' === $name && 1 === \count($arguments)) {
            return new self(classOf: $resolveClass((string) $arguments[0]) ?? 'object');
        }

        if (!\in_array($name, self::COLLECTIONS, true)) {
            return null;
        }

        $items = self::fromTypeNode($arguments[array_key_last($arguments)], $resolveClass);
        $requiresAtLeastOneElement = str_starts_with($name, 'non-empty-');

        return $items || $requiresAtLeastOneElement ? new self(requiresAtLeastOneElement: $requiresAtLeastOneElement, items: $items) : null;
    }

    /**
     * Returns the values of a union of literal types, of booleans, and of value-of<BackedEnum>.
     *
     * @param list<TypeNode> $types
     */
    private static function getValues(array $types, \Closure $resolveClass): ?array
    {
        $values = [];
        $hasLiteral = false;

        foreach ($types as $type) {
            if ($type instanceof ConstTypeNode) {
                $values[] = match (true) {
                    $type->constExpr instanceof ConstExprStringNode => $type->constExpr->value,
                    $type->constExpr instanceof ConstExprIntegerNode => (int) $type->constExpr->value,
                    $type->constExpr instanceof ConstExprFloatNode => (float) $type->constExpr->value,
                    default => throw new \LogicException(\sprintf('The literal type "%s" cannot be a value of a configuration node.', $type)),
                };
                $hasLiteral = true;
            } elseif ($type instanceof IdentifierTypeNode && \in_array($name = strtolower($type->name), ['bool', 'true', 'false'], true)) {
                array_push($values, ...match ($name) {
                    'true' => [true],
                    'false' => [false],
                    default => [true, false],
                });
                $hasLiteral = $hasLiteral || 'bool' !== $name;
            } elseif ($type instanceof GenericTypeNode && 'value-of' === strtolower($type->type->name) && is_subclass_of($enum = $resolveClass((string) $type->genericTypes[0]) ?? '', \BackedEnum::class)) {
                array_push($values, ...array_map(static fn (\BackedEnum $case) => $case->value, $enum::cases()));
                $hasLiteral = true;
            } else {
                return null;
            }
        }

        if (!$hasLiteral) {
            // a plain bool is not an enumeration
            return null;
        }

        $unique = [];
        foreach ($values as $value) {
            if (!\in_array($value, $unique, true)) {
                $unique[] = $value;
            }
        }

        return $unique;
    }

    private static function getBound(TypeNode $node): ?int
    {
        if ($node instanceof ConstTypeNode && $node->constExpr instanceof ConstExprIntegerNode) {
            return (int) $node->constExpr->value;
        }

        // "min" and "max" leave the range open
        return null;
    }

    private static function getTypeNode(\ReflectionProperty|\ReflectionParameter $subject): ?TypeNode
    {
        self::$lexer ??= class_exists(ParserConfig::class) ? new Lexer(new ParserConfig([])) : new Lexer();
        self::$parser ??= class_exists(ParserConfig::class)
            ? new PhpDocParser($config = new ParserConfig([]), new TypeParser($config, $constExprParser = new ConstExprParser($config)), $constExprParser)
            : new PhpDocParser(new TypeParser($constExprParser = new ConstExprParser(true, true), true), $constExprParser);

        foreach (self::getDocComments($subject) as $tag => $docComment) {
            $docNode = self::$parser->parse(new TokenIterator(self::$lexer->tokenize($docComment)));

            if ('@var' === $tag) {
                foreach ($docNode->getVarTagValues() as $value) {
                    return $value->type;
                }

                continue;
            }

            foreach ($docNode->getParamTagValues() as $value) {
                if ('$'.$subject->name === $value->parameterName) {
                    return $value->type;
                }
            }
        }

        return null;
    }

    /**
     * @return array<'@var'|'@param', string>
     */
    private static function getDocComments(\ReflectionProperty|\ReflectionParameter $subject): array
    {
        $docComments = [];

        if ($subject instanceof \ReflectionProperty) {
            $docComments['@var'] = $subject->getDocComment();
            $constructor = $subject->isPromoted() ? $subject->getDeclaringClass()->getConstructor() : null;
        } else {
            $constructor = $subject->getDeclaringFunction();
        }

        $docComments['@param'] = $constructor?->getDocComment();

        return array_filter($docComments);
    }
}
