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
 * A transport of MessengerBundle, which can be given as its DSN alone.
 */
#[Node(acceptAndWrap: ['string'], wrapKey: 'dsn')]
final class TransportConfig
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public readonly string $dsn,
        #[Node(info: 'Service id of a custom serializer to use.', resolvesAtCompileTime: true)]
        public readonly ?string $serializer = null,
        #[Node(singular: 'option', keyAttribute: 'key')]
        public readonly array $options = [],
        #[Node(info: 'Transport name to send failed messages to (after all retries have failed).', resolvesAtCompileTime: true)]
        public readonly ?string $failureTransport = null,
        public readonly RetryStrategyConfig $retryStrategy = new RetryStrategyConfig(),
        #[Node(info: 'Stops consuming this transport for a while after its messages fail. With the default strategy, each worker counts its own failures.', acceptAndWrap: ['string'], wrapKey: 'service')]
        public readonly ?CooldownStrategyConfig $cooldownStrategy = null,
    ) {
    }
}
