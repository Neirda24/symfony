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

use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class PoolConfig
{
    public function __construct(
        public readonly int $size = 10,
        public readonly \DateTimeZone $timezone = new \DateTimeZone('UTC'),
        public readonly \DateInterval $idleTimeout = new \DateInterval('PT5M'),
    ) {
    }
}
