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

final class ThrottleConfig
{
    /**
     * @param array<string, LimitsConfig> $pools
     */
    public function __construct(
        #[Node(default: 1)]
        public readonly int $min,
        #[Node(default: 10)]
        public readonly int $max,
        public readonly WindowConfig $window,
        public readonly array $pools = [],
    ) {
    }

    #[Validate]
    public static function checkBounds(int $min, int $max): void
    {
        if ($min > $max) {
            throw new \InvalidArgumentException(\sprintf('The throttle minimum %d exceeds the maximum %d.', $min, $max));
        }
    }
}
