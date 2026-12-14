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
        public readonly Dsn $dsn = new Dsn('redis', 'localhost'),
        #[Node(factory: '__construct')]
        public readonly Port $port = new Port(80),
        public readonly \DateInterval $ttl = new \DateInterval('PT1H'),
        public readonly \DateTimeZone $timezone = new \DateTimeZone('UTC'),
        public readonly ?\DateTimeImmutable $since = null,
        public readonly array $replicas = [],
    ) {
    }
}
