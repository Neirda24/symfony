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

final class MemcachedConfig
{
    /**
     * @param list<string> $servers
     */
    public function __construct(
        public readonly array $servers,
        #[Node(default: 11211)]
        public readonly int $port,
    ) {
    }
}
