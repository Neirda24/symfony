<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping;

use Symfony\Component\Config\Definition\Attribute\Node;

final class ComputedConfig
{
    public readonly int $milliseconds;

    public function __construct(
        #[Node(default: 1)]
        int $seconds,
    ) {
        $this->milliseconds = $seconds * 1000;
    }
}
