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

use Symfony\Component\Config\Definition\Attribute\Validate;
use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class LimitsConfig
{
    public function __construct(
        public readonly bool $enabled = true,
        public readonly int $timeout = 30,
        public readonly int $min = 1,
        public readonly int $max = 10,
    ) {
    }

    #[Validate]
    public static function checkBounds(int $min, int $max): void
    {
        if ($min > $max) {
            throw new \InvalidArgumentException(\sprintf('The minimum %d exceeds the maximum %d.', $min, $max));
        }
    }
}
