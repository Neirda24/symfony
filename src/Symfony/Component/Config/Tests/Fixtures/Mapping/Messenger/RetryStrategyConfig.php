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
 * The retry strategy of a transport, which can be given as the id of a service.
 */
#[Node(acceptAndWrap: ['string'], wrapKey: 'service', normalize: 'rejectServiceWithOptions')]
final class RetryStrategyConfig
{
    public function __construct(
        #[Node(info: 'Service id to override the retry strategy entirely.', resolvesAtCompileTime: true)]
        public readonly ?string $service = null,
        #[Node(min: 0)]
        public readonly int $maxRetries = 3,
        #[Node(info: 'Time in ms to delay (or the initial value when multiplier is used).', min: 0)]
        public readonly int $delay = 1000,
        #[Node(info: 'If greater than 1, delay will grow exponentially for each retry: this delay = (delay * (multiple ^ retries)).', min: 1)]
        public readonly float $multiplier = 2,
        #[Node(info: 'Max time in ms that a retry should ever be delayed (0 = infinite).', min: 0)]
        public readonly int $maxDelay = 0,
        #[Node(info: 'Randomness to apply to the delay (between 0 and 1).', min: 0, max: 1)]
        public readonly float $jitter = 0.1,
    ) {
    }

    /**
     * Checks the keys that are set, which the constructor cannot tell from the defaults.
     */
    private static function rejectServiceWithOptions(array $config): array
    {
        if (isset($config['service']) && (isset($config['max_retries']) || isset($config['delay']) || isset($config['multiplier']) || isset($config['max_delay']))) {
            throw new \InvalidArgumentException('The "service" cannot be used along with the other "retry_strategy" options.');
        }

        return $config;
    }
}
