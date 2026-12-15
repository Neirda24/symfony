<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Mapping\ConfigClassDumper;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Webhook\DependencyInjection\Config\NoPrivateNetworkConfig;
use Symfony\Component\Webhook\DependencyInjection\Config\RoutingConfig;
use Symfony\Component\Webhook\DependencyInjection\Config\WebhookConfig;
use Symfony\Component\Webhook\Server\SignatureFormat;
use Symfony\Component\Webhook\WebhookBundle;

class ConfigurationTest extends TestCase
{
    public function testDefaultConfig()
    {
        $this->assertSame([
            'enabled' => true,
            'message_bus' => 'messenger.default_bus',
            'http_client' => 'http_client',
            'no_private_network' => [
                'enabled' => false,
                'subnets' => null,
                'allow_list' => [],
            ],
            'event_header_name' => 'Webhook-Event',
            'id_header_name' => 'Webhook-Id',
            'timestamp_header_name' => 'Webhook-Timestamp',
            'signature_header_name' => 'Webhook-Signature',
            'signing_algorithm' => 'sha256',
            'signature_format' => SignatureFormat::Legacy,
            'timestamp_tolerance' => 300,
            'routing' => [],
        ], $this->process([]));
    }

    public function testRoutingKeysAreNotNormalized()
    {
        $config = $this->process([
            'routing' => [
                'mailer-provider' => ['service' => 'mailer.webhook.request_parser.mailgun', 'secret' => 'the-secret'],
            ],
        ]);

        $this->assertSame(['mailer-provider' => ['service' => 'mailer.webhook.request_parser.mailgun', 'secret' => 'the-secret']], $config['routing']);
    }

    public function testTheSecretDefaultsToAnEmptyString()
    {
        $config = $this->process(['routing' => ['test' => ['service' => 'parser']]]);

        $this->assertSame('', $config['routing']['test']['secret']);
    }

    public function testASingleSubnetCanBeGivenAsAString()
    {
        $config = $this->process(['no_private_network' => ['subnets' => '10.0.0.0/8', 'allow_list' => '10.1.2.3']]);

        $this->assertSame(['10.0.0.0/8'], $config['no_private_network']['subnets']);
        $this->assertSame(['10.1.2.3'], $config['no_private_network']['allow_list']);
        $this->assertTrue($config['no_private_network']['enabled']);
    }

    public function testUnknownSignatureFormatsAreRejected()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "v2" is not allowed for path "webhook.signature_format".');

        $this->process(['signature_format' => 'v2']);
    }

    public function testNegativeTimestampTolerancesAreRejected()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value -1 is too small for path "webhook.timestamp_tolerance". Should be greater than or equal to 0');

        $this->process(['timestamp_tolerance' => -1]);
    }

    public function testObjectsConfigureTheBundleFromAPhpFile()
    {
        $container = new ContainerBuilder();
        $container->registerExtension($extension = new WebhookBundle()->getContainerExtension());
        new PhpFileLoader($container, new FileLocator(\dirname(__DIR__).'/Fixtures/config'), 'prod')->load('webhook.php');

        $configs = $container->getExtensionConfig('webhook');

        $this->assertSame([
            ['no_private_network' => ['enabled' => true, 'subnets' => null, 'allow_list' => ['10.1.2.3']], 'signature_format' => SignatureFormat::Standard, 'routing' => ['github' => ['secret' => '%env(GITHUB_SECRET)%']]],
            ['message_bus' => 'webhook.bus', 'routing' => ['stripe' => ['service' => 'stripe.parser']]],
            ['no_private_network' => false, 'timestamp_tolerance' => '%env(int:WEBHOOK_TOLERANCE)%'],
        ], $container->resolveEnvPlaceholders($configs, '%%env(%s)%%'));
        $this->assertEqualsCanonicalizing(['prod', 'test'], $container->getParameter('.container.known_envs'));

        $configs = $container->resolveEnvPlaceholders($configs, '%%env(%s)%%');
        $configs[2]['timestamp_tolerance'] = 60;
        $config = new Processor()->processConfiguration($extension->getConfiguration([], $container), $configs);

        $this->assertSame(60, $config['timestamp_tolerance']);

        $this->assertSame('webhook.bus', $config['message_bus']);
        $this->assertSame('sha256', $config['signing_algorithm']);
        $this->assertSame(SignatureFormat::Standard, $config['signature_format']);
        $this->assertFalse($config['no_private_network']['enabled']);
        $this->assertSame([
            'github' => ['secret' => '%env(GITHUB_SECRET)%', 'service' => 'webhook.request_parser'],
            'stripe' => ['service' => 'stripe.parser', 'secret' => ''],
        ], $config['routing']);
    }

    #[TestWith([WebhookConfig::class])]
    #[TestWith([RoutingConfig::class])]
    #[TestWith([NoPrivateNetworkConfig::class])]
    public function testTheWithMethodMatchesTheMembersOfTheClass(string $class)
    {
        $this->assertTrue(ConfigClassDumper::isWithMethodFresh($class), ConfigClassDumper::dumpWithMethod($class));
    }

    public function testAnArrayConfigurationConvertsToTheClasses()
    {
        $this->assertSame(<<<'PHP'
            \Symfony\Component\Webhook\DependencyInjection\Config\WebhookConfig::with(
                messageBus: 'webhook.bus',
                noPrivateNetwork: \Symfony\Component\Webhook\DependencyInjection\Config\NoPrivateNetworkConfig::with(
                    allowList: [
                        '10.1.2.3',
                    ],
                ),
                signatureFormat: 'standard',
                routing: [
                    'github' => \Symfony\Component\Webhook\DependencyInjection\Config\RoutingConfig::with(
                        secret: '%env(GITHUB_SECRET)%',
                    ),
                ],
            )
            PHP, $code = ConfigClassDumper::dumpConfig(WebhookConfig::class, $config = [
            'message_bus' => 'webhook.bus',
            'no_private_network' => ['allow_list' => ['10.1.2.3']],
            'signature_format' => 'standard',
            'routing' => ['github' => ['secret' => '%env(GITHUB_SECRET)%']],
        ]));

        // an array enables the section it configures, which the object states
        $config['no_private_network'] = ['enabled' => true] + $config['no_private_network'];

        $this->assertSame($config, (new ConfigClass(WebhookConfig::class))->toArray(eval('return '.$code.';')));
    }

    private function process(array $config): array
    {
        return new Processor()->processConfiguration(new Configuration(new WebhookBundle(), null, 'webhook'), [$config]);
    }
}
