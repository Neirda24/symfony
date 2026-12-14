<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Messenger\MessengerBundle;
use Symfony\Component\RemoteEvent\RemoteEventBundle;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\DependencyInjection\Config\WebhookConfig;
use Symfony\Component\Webhook\DependencyInjection\RemoveMissingDependenciesPass;

/**
 * Provides the services that send and receive webhooks.
 */
#[RequiredBundle(ServicesBundle::class)]
#[RequiredBundle(MessengerBundle::class, ignoreOnInvalid: true)]
#[RequiredBundle(RemoteEventBundle::class, ignoreOnInvalid: true)]
class WebhookBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return $this->path ??= __DIR__;
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new RemoveMissingDependenciesPass());
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        // the root of a tree is no member of a class, so its section is made disableable here
        $definition->rootNode()->canBeDisabled();
    }

    public function loadConfig(WebhookConfig $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if (!$config->enabled) {
            return;
        }

        $configurator->import('Resources/config/webhook.php');
        $container->registerAliasForArgument('webhook.request_parser', RequestParserInterface::class, 'webhook.request_parser', 'webhook');

        $parsers = [];
        $secrets = [];
        foreach ($config->routing as $type => $routing) {
            $parsers[$type] = [
                'parser' => new Reference($routing->service),
                'secret' => $routing->secret,
            ];

            if ('webhook.request_parser' === $routing->service) {
                $secrets[$type] = $routing->secret;
            }
        }

        $controller = $container->getDefinition('webhook.controller');
        $controller->replaceArgument(0, $parsers);
        $controller->replaceArgument(1, new Reference($config->messageBus));

        $container->getDefinition('webhook.body_configurator.json')
            ->replaceArgument(0, new Reference('webhook.payload_serializer.serializer'))
            ->replaceArgument(1, $config->signatureFormat);

        $container->getDefinition('webhook.headers_configurator')
            ->replaceArgument(0, $config->eventHeaderName)
            ->replaceArgument(1, $config->idHeaderName)
            ->replaceArgument(2, $config->timestampHeaderName)
            ->replaceArgument(4, $config->signatureFormat);

        $container->getDefinition('webhook.signer')
            ->replaceArgument(0, $config->signingAlgorithm)
            ->replaceArgument(1, $config->signatureHeaderName)
            ->replaceArgument(2, $config->signatureFormat)
            ->replaceArgument(3, $config->timestampHeaderName);

        $container->getDefinition('webhook.request_parser')
            ->replaceArgument(0, $config->signingAlgorithm)
            ->replaceArgument(1, $config->signatureHeaderName)
            ->replaceArgument(2, $config->eventHeaderName)
            ->replaceArgument(3, $config->idHeaderName)
            ->replaceArgument(4, $config->timestampHeaderName)
            ->replaceArgument(5, $config->signatureFormat)
            ->replaceArgument(6, $config->timestampTolerance);

        $container->getDefinition('webhook.test.request_factory')
            ->replaceArgument(0, $secrets)
            ->replaceArgument(1, $config->signingAlgorithm)
            ->replaceArgument(2, $config->signatureHeaderName)
            ->replaceArgument(3, $config->eventHeaderName)
            ->replaceArgument(4, $config->idHeaderName)
            ->replaceArgument(5, $config->timestampHeaderName)
            ->replaceArgument(6, $config->signatureFormat);

        $clientId = $config->httpClient;

        if ($noPrivateNetwork = $config->noPrivateNetwork) {
            $httpClient = $container->register('webhook.http_client', NoPrivateNetworkHttpClient::class)
                ->setArguments([
                    new Reference($clientId),
                    $noPrivateNetwork->subnets,
                    $noPrivateNetwork->allowList,
                ])
                ->addTag('kernel.reset', ['method' => 'reset']);

            // Fail when sending only, so that apps that only receive webhooks don't need the HttpClient component
            if (!class_exists(NoPrivateNetworkHttpClient::class)) {
                $httpClient
                    ->addError('Configuring "webhook.no_private_network" requires the HttpClient component. Try running "composer require symfony/http-client".')
                    ->addTag('container.error');
            }

            $clientId = 'webhook.http_client';
        }

        $container->getDefinition('webhook.transport')->replaceArgument(0, new Reference($clientId));
    }
}
