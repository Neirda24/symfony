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

final class ValueObjectConfig
{
    /**
     * @param list<Dsn> $replicas
     */
    public function __construct(
        #[Node(default: new Dsn('redis', 'localhost'))]
        public readonly Dsn $dsn,
        #[Node(factory: '__construct', default: 80)]
        public readonly Port $port,
        #[Node(default: new \DateInterval('PT1H'))]
        public readonly \DateInterval $ttl,
        #[Node(default: 'UTC')]
        public readonly \DateTimeZone $timezone,
        public readonly ?\DateTimeImmutable $since,
        public readonly array $replicas = [],
    ) {
    }
}
