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
final class WindowConfig
{
    public readonly int $milliseconds;

    public function __construct(
        int $seconds = 1,
        public readonly string $name = 'default',
    ) {
        $this->milliseconds = $seconds * 1000;
    }
}
