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
use Symfony\Component\Config\Definition\Attribute\Validate;
use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class LimitsConfig
{
    public function __construct(
        #[Node(default: true)]
        public readonly bool $enabled,
        #[Node(default: 30)]
        public readonly int $timeout,
        #[Node(default: 1)]
        public readonly int $min,
        #[Node(default: 10)]
        public readonly int $max,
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
