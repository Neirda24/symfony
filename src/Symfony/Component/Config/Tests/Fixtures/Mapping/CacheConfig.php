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

final class CacheConfig
{
    public function __construct(
        #[Node(default: 'cache.app')]
        public readonly string $pool,
        #[Node(default: 3600)]
        public readonly int $ttl,
    ) {
    }
}
