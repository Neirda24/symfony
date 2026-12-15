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
use Symfony\Component\Config\Definition\Attribute\Validate;

final class BoundsConfig
{
    /**
     * @param list<EndpointConfig> $endpoints
     */
    public function __construct(
        #[Node(default: 1)]
        public readonly int $min,
        #[Node(default: 10)]
        public readonly int $max,
        #[Node(default: 30)]
        public readonly int $timeout,
        #[Node(default: ['url' => 'https://example.com'])]
        public readonly EndpointConfig $endpoint,
        public readonly array $endpoints = [],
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
