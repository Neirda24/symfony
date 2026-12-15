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

final class StorageConfig
{
    /**
     * @param list<RedisConfig|MemcachedConfig> $fallbacks
     */
    public function __construct(
        #[Node(types: ['memory' => MemoryStoreConfig::class, 'redis' => RedisConfig::class])]
        public readonly StoreConfig $store,
        #[Node(types: ['redis' => RedisConfig::class, 'memcached' => MemcachedConfig::class], typeKey: 'type', default: ['type' => 'redis'])]
        public readonly RedisConfig|MemcachedConfig $adapter,
        #[Node(types: ['redis' => RedisConfig::class, 'memcached' => MemcachedConfig::class], typeKey: 'type')]
        public readonly array $fallbacks = [],
    ) {
    }
}
