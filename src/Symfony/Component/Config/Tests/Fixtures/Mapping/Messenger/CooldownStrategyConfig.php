<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger;

use Symfony\Component\Config\Definition\Attribute\Node;

/**
 * The cooldown strategy of a transport, disabled by default.
 */
#[Node(normalize: 'rejectServiceWithOptions')]
final class CooldownStrategyConfig
{
    public function __construct(
        #[Node(info: 'Service id to override the cooldown strategy entirely.', resolvesAtCompileTime: true)]
        public readonly ?string $service,
        #[Node(info: 'Number of failures in a row that start a cooldown.', min: 1, default: 5)]
        public readonly int $failureThreshold,
        #[Node(info: 'Duration in ms of the first cooldown (or the initial value when multiplier is used).', min: 0, default: 1000)]
        public readonly int $delay,
        #[Node(info: 'If greater than 1, the cooldown will grow exponentially for each further failure in a row: this delay = (delay * (multiplier ^ (failures - failure_threshold))).', min: 1, default: 2.0)]
        public readonly float $multiplier,
        #[Node(info: 'Max duration in ms of a cooldown (0 = infinite).', min: 0, default: 60000)]
        public readonly int $maxDelay,
        #[Node(info: 'Randomness to apply to the duration (between 0 and 1).', min: 0, max: 1, default: 0.1)]
        public readonly float $jitter,
    ) {
    }

    private static function rejectServiceWithOptions(array $config): array
    {
        if (isset($config['service']) && (isset($config['failure_threshold']) || isset($config['delay']) || isset($config['multiplier']) || isset($config['max_delay']) || isset($config['jitter']))) {
            throw new \InvalidArgumentException('The "service" cannot be used along with the other "cooldown_strategy" options.');
        }

        return $config;
    }
}
