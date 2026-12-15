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

final class RedisConfig implements StoreConfig
{
    public function __construct(
        #[Node(default: 'localhost')]
        public readonly string $host,
        #[Node(default: 6379)]
        public readonly int $port,
    ) {
    }
}
