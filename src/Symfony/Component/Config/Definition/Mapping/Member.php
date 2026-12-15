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
use Symfony\Component\TypeInfo\Type;

/**
 * A constructor parameter or a public property of a configuration class.
 *
 * @internal
 */
final class Member
{
    /**
     * @param bool  $hasDefault Whether the tree gives the member a default, which fills it when no configuration sets it
     * @param mixed $default    The default of the member in the tree, the defaults of its members for a section
     */
    public function __construct(
        public readonly string $name,
        public readonly string $key,
        public readonly Type $type,
        public readonly bool $hasDefault,
        public readonly mixed $default,
        public readonly ?Node $node,
        public readonly ?Refinement $refinement = null,
    ) {
    }
}
