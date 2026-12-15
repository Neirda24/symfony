<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Attribute;

use Symfony\Component\Config\Definition\Mapping\NotSet;

/**
 * Describes the configuration node that a member of a configuration class, or the class itself wherever it is used, maps to.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS)]
final class Node
{
    /**
     * The hooks are static methods of the class that declares the attribute, given by name, or callables.
     *
     * @param string|null                                                $name                  The key of the node, the member name in snake case by default
     * @param string|null                                                $singular              The singular name of a list or a map, used by the dumpers and the PHP config shapes
     * @param string|null                                                $keyAttribute          The key of the items of a map that names them; it is kept when the class of the items declares it
     * @param bool                                                       $resolvesAtCompileTime Whether the env vars of the node are resolved while the container is compiled
     * @param array{package: string, version: string, message?: string}|null $deprecated
     * @param list<'int'|'string'|'bool'|'null'|'backed-enum'|'array'>   $acceptAndWrap         The other types that a list, a map or a class accepts, see ArrayNodeDefinition::acceptAndWrap()
     * @param string|null                                                $wrapKey               The key to wrap the values of these types into
     * @param list<mixed>|null                                           $values                The values that the member accepts, like literal types in its PHPDoc
     * @param string|null                                                $listOf                The type of the items of a list, as a class, an enum or "string", "int", "float", "bool", "scalar" or "mixed"; the PHPDoc of the member is not read then
     * @param string|null                                                $mapOf                 The type of the items of a map with string keys, like $listOf
     * @param array<string, class-string>|class-string|null              $types                 The classes that a member typed with a union of classes, an interface or an abstract class accepts, by the key that selects them; an interface given alone leaves them to the ConfigClass instance
     * @param string|null                                                $typeKey               The key that names the selected class next to its options, as "type: redis" does; without it, the options are set under the key of the class
     * @param bool                                                       $inline                Whether the keys of the types of a map are children of the node of the class, next to its other members, rather than of a node of the member
     * @param string|array{class-string, string}|null                    $factory               The static method of the class of the member that creates it from a scalar, "__construct" to call its constructor, or another static method
     * @param string|array{class-string, string}|\Closure|null           $normalize             A hook that rewrites, before the node normalizes them, the values that its parameter accepts
     * @param string|array{class-string, string}|\Closure|null           $configure             A hook that receives the node definition once it is derived, to complete it
     * @param string|array{class-string, string}|\Closure|null           $definition            A hook that receives the key of a member and returns its node definition, instead of deriving it from the type
     * @param mixed                                                      $default               The default of the member, which has no PHP default as an object cannot tell it from a written value; for a section, the defaults of its members over the ones of its class; it can name parameters, resolved before hydration in a member that holds no string
     * @param bool|string|array{class-string, string}|\Closure|null      $enabledByDefault      Whether a nullable section is enabled when no configuration sets it, which it is not by default, or a hook that tells it when the tree is built
     * @param bool                                                       $deepMerging           Whether a list, a map or a class merges the values of several configurations, rather than taking the last one
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $info = null,
        public readonly string|array|null $example = null,
        public readonly ?string $docUrl = null,
        public readonly ?string $singular = null,
        public readonly ?string $keyAttribute = null,
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly bool $cannotBeEmpty = false,
        public readonly bool $resolvesAtCompileTime = false,
        public readonly ?array $deprecated = null,
        public readonly array $acceptAndWrap = [],
        public readonly ?string $wrapKey = null,
        public readonly ?array $values = null,
        public readonly ?string $listOf = null,
        public readonly ?string $mapOf = null,
        public readonly array|string|null $types = null,
        public readonly ?string $typeKey = null,
        public readonly bool $inline = false,
        public readonly string|array|null $factory = null,
        public readonly string|array|\Closure|null $normalize = null,
        public readonly string|array|\Closure|null $configure = null,
        public readonly string|array|\Closure|null $definition = null,
        public readonly mixed $default = NotSet::Value,
        public readonly bool|string|array|\Closure|null $enabledByDefault = null,
        public readonly bool $deepMerging = true,
    ) {
    }
}
