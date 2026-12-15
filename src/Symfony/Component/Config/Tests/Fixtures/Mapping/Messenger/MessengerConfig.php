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
 * The transports and the buses of MessengerBundle, whose rules span several members.
 */
final class MessengerConfig
{
    /**
     * @param array<string, TransportConfig> $transports
     * @param array<string, BusConfig>       $buses
     */
    public function __construct(
        #[Node(singular: 'transport', keyAttribute: 'name', default: [])]
        public readonly array $transports,
        #[Node(info: 'Transport name to send failed messages to (after all retries have failed).', resolvesAtCompileTime: true)]
        public readonly ?string $failureTransport,
        #[Node(resolvesAtCompileTime: true)]
        public readonly ?string $defaultBus,
        #[Node(singular: 'bus', keyAttribute: 'name', default: ['messenger.bus.default' => new BusConfig([], false)])]
        public readonly array $buses,
    ) {
        if (null === $defaultBus && \count($buses) > 1) {
            throw new \InvalidArgumentException('You must specify the "default_bus" if you define more than one bus.');
        }

        if (null !== $defaultBus && !isset($buses[$defaultBus])) {
            throw new \InvalidArgumentException(\sprintf('The specified default bus "%s" is not configured. Available buses are "%s".', $defaultBus, implode('", "', array_keys($buses))));
        }
    }
}
