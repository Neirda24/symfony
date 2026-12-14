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

/**
 * Describes the configuration node that a member of a configuration class maps to.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final class Node
{
    /**
     * @param string|null                                                $name                  The key of the node, the member name in snake case by default
     * @param string|null                                                $singular              The singular name of a list or a map, used by the dumpers and the PHP config shapes
     * @param string|null                                                $keyAttribute          The key of the items of a map that names them; it is kept when the class of the items declares it
     * @param bool                                                       $resolvesAtCompileTime Whether the env vars of the node are resolved while the container is compiled
     * @param array{package: string, version: string, message?: string}|null $deprecated
     * @param list<'int'|'string'|'bool'|'null'|'backed-enum'|'array'>   $acceptAndWrap         The other types that a list, a map or a class accepts, see ArrayNodeDefinition::acceptAndWrap()
     * @param string|null                                                $wrapKey               The key to wrap the values of these types into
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
    ) {
    }
}
