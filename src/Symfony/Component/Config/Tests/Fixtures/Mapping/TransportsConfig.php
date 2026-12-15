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
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\TransportConfig;

/**
 * Members whose class accepts a string, which it wraps into its "dsn" key.
 */
final class TransportsConfig
{
    /**
     * @param list<TransportConfig> $fallbacks
     */
    public function __construct(
        public readonly TransportConfig $transport,
        public readonly ?TransportConfig $failure = null,
        #[Node(acceptAndWrap: ['string'])]
        public readonly array $fallbacks = [],
        #[Node(acceptAndWrap: ['int'], wrapKey: 'ttl')]
        public readonly CacheConfig $cache = new CacheConfig(),
    ) {
    }
}
