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
use Symfony\Component\Config\Definition\Mapping\NotSet;
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Loader\ParamConfigurator;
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
        #[Node(default: true)]
        public readonly bool $enabled,
        #[Node(info: 'The message bus to use.', resolvesAtCompileTime: true, default: 'messenger.default_bus')]
        public readonly string $messageBus,
        #[Node(info: 'The HTTP client to use to send webhooks.', resolvesAtCompileTime: true, default: 'http_client')]
        public readonly string $httpClient,
        #[Node(info: 'Refuse to send webhooks to URLs that resolve to a private network.')]
        public readonly ?NoPrivateNetworkConfig $noPrivateNetwork,
        #[Node(default: 'Webhook-Event')]
        public readonly string $eventHeaderName,
        #[Node(default: 'Webhook-Id')]
        public readonly string $idHeaderName,
        #[Node(default: 'Webhook-Timestamp')]
        public readonly string $timestampHeaderName,
        #[Node(default: 'Webhook-Signature')]
        public readonly string $signatureHeaderName,
        #[Node(default: 'sha256')]
        public readonly string $signingAlgorithm,
        #[Node(info: 'The signature scheme to emit and to require: "legacy" (default) for Symfony\'s historical "<algo>=<hex>" over the event name, the id and the body; "standard" for the Standard Webhooks "v1,<base64>" over the id, the timestamp and the body, which moves the event name from the "Webhook-Event" header to the payload\'s "type" key; "transitional" for both at once, during a migration.', resolvesAtCompileTime: true, default: SignatureFormat::Legacy)]
        public readonly SignatureFormat $signatureFormat,
        #[Node(info: 'How far, in seconds, an incoming Standard Webhooks timestamp may be from the current time before the request is rejected as a replay. Set to 0 to accept any timestamp. Legacy signatures carry no timestamp and are never bounded.', min: 0, default: 300)]
        public readonly int $timestampTolerance,
        #[Node(keyAttribute: 'type')]
        public readonly array $routing = [],
    ) {
    }

    /**
     * States the members to set, and leaves the other ones to the configurations this one is merged with.
     *
     * @param NoPrivateNetworkConfig|Partial<NoPrivateNetworkConfig>|array<string, mixed>|bool|null|NotSet $noPrivateNetwork
     * @param SignatureFormat|value-of<SignatureFormat>|ParamConfigurator|NotSet $signatureFormat
     * @param int<0, max>|ParamConfigurator|NotSet $timestampTolerance
     * @param array<string, RoutingConfig|Partial<RoutingConfig>|array<string, mixed>>|NotSet $routing
     *
     * @return Partial<self>
     */
    public static function with(
        bool|ParamConfigurator|NotSet $enabled = NotSet::Value,
        string|ParamConfigurator|NotSet $messageBus = NotSet::Value,
        string|ParamConfigurator|NotSet $httpClient = NotSet::Value,
        NoPrivateNetworkConfig|Partial|array|bool|null|NotSet $noPrivateNetwork = NotSet::Value,
        string|ParamConfigurator|NotSet $eventHeaderName = NotSet::Value,
        string|ParamConfigurator|NotSet $idHeaderName = NotSet::Value,
        string|ParamConfigurator|NotSet $timestampHeaderName = NotSet::Value,
        string|ParamConfigurator|NotSet $signatureHeaderName = NotSet::Value,
        string|ParamConfigurator|NotSet $signingAlgorithm = NotSet::Value,
        SignatureFormat|string|ParamConfigurator|NotSet $signatureFormat = NotSet::Value,
        int|ParamConfigurator|NotSet $timestampTolerance = NotSet::Value,
        array|NotSet $routing = NotSet::Value,
    ): Partial {
        return Partial::of(self::class, ...get_defined_vars());
    }

    private static function configureNode(ArrayNodeDefinition $node): void
    {
        $node->canBeDisabled();
    }
}
