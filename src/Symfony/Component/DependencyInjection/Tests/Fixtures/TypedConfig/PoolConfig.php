<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig;

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class PoolConfig
{
    public function __construct(
        #[Node(default: 10)]
        public readonly int $size,
        #[Node(default: 'UTC')]
        public readonly \DateTimeZone $timezone,
        #[Node(default: new \DateInterval('PT5M'))]
        public readonly \DateInterval $idleTimeout,
    ) {
    }
}
