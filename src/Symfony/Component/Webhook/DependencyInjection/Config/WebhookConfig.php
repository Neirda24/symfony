<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\DependencyInjection\Config;

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Webhook\Server\SignatureFormat;

/**
 * The semantic configuration of the WebhookBundle.
 *
 * @internal
 */
#[Node(configure: 'configureNode')]
final class WebhookConfig
{
    /**
     * @param array<string, RoutingConfig> $routing
     */
    public function __construct(
        public readonly bool $enabled = true,
        #[Node(info: 'The message bus to use.', resolvesAtCompileTime: true)]
        public readonly string $messageBus = 'messenger.default_bus',
        #[Node(info: 'The HTTP client to use to send webhooks.', resolvesAtCompileTime: true)]
        public readonly string $httpClient = 'http_client',
        #[Node(info: 'Refuse to send webhooks to URLs that resolve to a private network.')]
        public readonly ?NoPrivateNetworkConfig $noPrivateNetwork = null,
        public readonly string $eventHeaderName = 'Webhook-Event',
        public readonly string $idHeaderName = 'Webhook-Id',
        public readonly string $timestampHeaderName = 'Webhook-Timestamp',
        public readonly string $signatureHeaderName = 'Webhook-Signature',
        public readonly string $signingAlgorithm = 'sha256',
        #[Node(info: 'The signature scheme to emit and to require: "legacy" (default) for Symfony\'s historical "<algo>=<hex>" over the event name, the id and the body; "standard" for the Standard Webhooks "v1,<base64>" over the id, the timestamp and the body, which moves the event name from the "Webhook-Event" header to the payload\'s "type" key; "transitional" for both at once, during a migration.', resolvesAtCompileTime: true)]
        public readonly SignatureFormat $signatureFormat = SignatureFormat::Legacy,
        #[Node(info: 'How far, in seconds, an incoming Standard Webhooks timestamp may be from the current time before the request is rejected as a replay. Set to 0 to accept any timestamp. Legacy signatures carry no timestamp and are never bounded.', min: 0)]
        public readonly int $timestampTolerance = 300,
        #[Node(keyAttribute: 'type')]
        public readonly array $routing = [],
    ) {
    }

    private static function configureNode(ArrayNodeDefinition $node): void
    {
        $node->canBeDisabled();
    }
}
