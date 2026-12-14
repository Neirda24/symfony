<?php

use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Webhook\DependencyInjection\Config\NoPrivateNetworkConfig;
use Symfony\Component\Webhook\DependencyInjection\Config\RoutingConfig;
use Symfony\Component\Webhook\DependencyInjection\Config\WebhookConfig;
use Symfony\Component\Webhook\Server\SignatureFormat;

return [
    new WebhookConfig(
        noPrivateNetwork: new NoPrivateNetworkConfig(allowList: ['10.1.2.3']),
        signatureFormat: SignatureFormat::Standard,
        routing: ['github' => new RoutingConfig(secret: '%env(GITHUB_SECRET)%')],
    ),
    'webhook' => [
        'message_bus' => 'webhook.bus',
        'routing' => ['stripe' => ['service' => 'stripe.parser']],
    ],
    'when@prod' => [
        Partial::of(WebhookConfig::class, timestampTolerance: 60, noPrivateNetwork: null),
    ],
];
