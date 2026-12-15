<?php

use Symfony\Component\Webhook\DependencyInjection\Config\NoPrivateNetworkConfig;
use Symfony\Component\Webhook\DependencyInjection\Config\RoutingConfig;
use Symfony\Component\Webhook\DependencyInjection\Config\WebhookConfig;
use Symfony\Component\Webhook\Server\SignatureFormat;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;

return [
    WebhookConfig::with(
        noPrivateNetwork: new NoPrivateNetworkConfig(subnets: null, allowList: ['10.1.2.3']),
        signatureFormat: SignatureFormat::Standard,
        routing: ['github' => RoutingConfig::with(secret: env('GITHUB_SECRET'))],
    ),
    'webhook' => [
        'message_bus' => 'webhook.bus',
        'routing' => ['stripe' => ['service' => 'stripe.parser']],
    ],
    WebhookConfig::with(timestampTolerance: env('WEBHOOK_TOLERANCE')->int(), noPrivateNetwork: false)->when('prod'),
    WebhookConfig::with(enabled: false)->when('test'),
];
