<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Extension;

use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Extension\AbstractExtension;
use Symfony\Component\DependencyInjection\Extension\ConfigServices;
use Symfony\Component\DependencyInjection\Extension\TypedConfigExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TransportConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\ApiConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\MirrorConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\Protocol;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\RetryConfig;

class TypedConfigExtensionTest extends TestCase
{
    #[IgnoreDeprecations]
    public function testLoadConfigIsIgnoredWithoutTheInterface()
    {
        $extension = new class extends AbstractExtension {
            public bool $called = false;

            public function loadConfig(TransportConfig $config): void
            {
                $this->called = true;
            }

            public function getAlias(): string
            {
                return 'transport';
            }
        };

        $container = $this->createContainerBuilder();
        $tree = $extension->getConfiguration([], $container)->getConfigTreeBuilder()->buildTree();

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/dependency-injection 8.3: The "%s::loadConfig()" method will be called with the configuration of the "transport" extension in 9.0. Implement "%s" to opt in now, or rename the method.', $extension::class, TypedConfigExtensionInterface::class));

        $extension->load([], $container);

        self::assertSame([], $tree->getChildren());
        self::assertFalse($extension->called);
    }

    public function testLoadConfigWithoutConfiguration()
    {
        $extension = new class extends AbstractExtension implements TypedConfigExtensionInterface {
            public function loadConfig(ContainerConfigurator $container, ContainerBuilder $builder): void
            {
                $container->services()->set('transport', \stdClass::class);
                $builder->setParameter('transport.loaded', true);
            }

            public function getAlias(): string
            {
                return 'transport';
            }
        };

        $container = $this->createContainerBuilder();
        $tree = $extension->getConfiguration([], $container)->getConfigTreeBuilder()->buildTree();
        $extension->load([], $container);

        self::assertSame([], $tree->getChildren());
        self::assertTrue($container->hasDefinition('transport'));
        self::assertTrue($container->getParameter('transport.loaded'));
    }

    public function testInterfaceRequiresLoadConfig()
    {
        $extension = new class extends AbstractExtension implements TypedConfigExtensionInterface {
            public function getAlias(): string
            {
                return 'transport';
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('so it must declare a public non-static "loadConfig()" method.');

        $extension->getConfiguration([], $this->createContainerBuilder())->getConfigTreeBuilder();
    }

    public function testInterfaceRequiresAClassAsFirstParameterOfLoadConfig()
    {
        $extension = new class extends AbstractExtension implements TypedConfigExtensionInterface {
            public function loadConfig(array $config): void
            {
            }

            public function getAlias(): string
            {
                return 'transport';
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('::loadConfig()" must be typed with the configuration class.');

        $extension->getConfiguration([], $this->createContainerBuilder())->getConfigTreeBuilder();
    }

    public function testConfigObjectsAreRegisteredAsServices()
    {
        $container = $this->createContainerBuilder();
        $this->createApiExtension()->load([[
            'url' => 'https://api.example.com',
            'protocol' => Protocol::Http,
            'retry' => ['max' => 5],
            'mirrors' => ['eu' => ['url' => 'https://eu.example.com']],
        ]], $container);

        $api = $container->getDefinition(ApiConfig::class);
        self::assertFalse($api->isPublic());
        self::assertSame('https://api.example.com', $api->getArgument('$url'));
        self::assertSame(Protocol::Http, $api->getArgument('$protocol'));
        self::assertEquals(new Reference(RetryConfig::class), $api->getArgument('$retry'));

        $mirror = $api->getArgument('$mirrors')['eu'];
        self::assertSame(MirrorConfig::class, $mirror->getClass());
        self::assertFalse($container->hasDefinition(MirrorConfig::class), 'The items of a map are not services.');

        self::assertSame(['max' => 5, 'codes' => [503]], $container->getDefinition(RetryConfig::class)->getProperties());
    }

    public function testDisabledSectionIsNotRegistered()
    {
        $container = $this->createContainerBuilder();
        $this->createApiExtension()->load([[]], $container);

        self::assertNull($container->getDefinition(ApiConfig::class)->getArguments()['$retry'] ?? null);
        self::assertFalse($container->hasDefinition(RetryConfig::class));
    }

    public function testEnvVarsOfTheServiceResolveAtRuntimeWithTheirProcessor()
    {
        $extension = $this->createApiExtension();
        $container = new ContainerBuilder();
        $container->registerExtension($extension);
        $container->loadFromExtension('api', [
            'url' => 'https://%env(API_HOST)%/v1',
            'port' => '%env(int:API_PORT)%',
        ]);
        $container->setAlias('api_config', ApiConfig::class)->setPublic(true);
        $container->compile();

        // at compile time, the object holds placeholders, in the members whose type accepts a string
        self::assertStringContainsString('API_PORT', $extension->config->port);

        $config = $this->getFromDumpedContainer($container, 'api_config', ['API_HOST' => 'env.example.com', 'API_PORT' => '8080']);

        self::assertSame('https://env.example.com/v1', $config->url);
        self::assertSame(8080, $config->port);
    }

    public function testServicesCarryEnvVarsOfMembersThatCannotHoldThemAtCompileTime()
    {
        $container = new ContainerBuilder();
        $bag = $container->getParameterBag();

        // the compile-time object cannot be created from this configuration, as an int or an enum cannot hold a placeholder
        ConfigServices::register(new ConfigClass(ApiConfig::class), [
            'url' => 'https://example.com',
            'port' => 443,
            'protocol' => $bag->get('env(enum:'.Protocol::class.':API_PROTOCOL)'),
            'retry' => ['enabled' => true, 'max' => $bag->get('env(int:API_RETRIES)'), 'codes' => $bag->get('env(json:API_CODES)')],
            'mirrors' => [],
        ], $container, 'api');
        $container->setAlias('api_config', ApiConfig::class)->setPublic(true);
        $container->compile();

        $config = $this->getFromDumpedContainer($container, 'api_config', ['API_PROTOCOL' => 'http', 'API_RETRIES' => '7', 'API_CODES' => '[502, 504]']);

        self::assertSame(Protocol::Http, $config->protocol);
        self::assertSame(7, $config->retry->max);
        self::assertSame([502, 504], $config->retry->codes);
    }

    public function testAnotherExtensionPrependsAConfigObject()
    {
        $api = $this->createApiExtension();
        $other = new class extends AbstractExtension {
            public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
            {
                $configurator->extension('api', new ApiConfig(url: 'https://prepended.example.com', retry: new RetryConfig()), true);
            }

            public function getAlias(): string
            {
                return 'other';
            }
        };

        $container = $this->createContainerBuilder();
        $container->registerExtension($api);
        $container->registerExtension($other);
        $container->loadFromExtension('api', ['port' => 8443]);
        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame([['url' => 'https://prepended.example.com', 'retry' => ['enabled' => true]], ['port' => 8443]], $container->getExtensionConfig('api'));
        self::assertEquals(new ApiConfig(url: 'https://prepended.example.com', port: 8443, retry: new RetryConfig()), $api->config);
    }

    private function getFromDumpedContainer(ContainerBuilder $container, string $id, array $env): object
    {
        $class = 'TypedConfigExtensionTest_'.$this->name();
        eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));

        $_ENV += $env;
        try {
            return (new $class())->get($id);
        } finally {
            foreach ($env as $name => $value) {
                unset($_ENV[$name]);
            }
        }
    }

    private function createApiExtension(): AbstractExtension
    {
        return new class extends AbstractExtension implements TypedConfigExtensionInterface {
            public ?ApiConfig $config = null;

            public function loadConfig(ApiConfig $config): void
            {
                $this->config = $config;
            }

            public function getAlias(): string
            {
                return 'api';
            }
        };
    }

    private function createContainerBuilder(): ContainerBuilder
    {
        return new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test']));
    }
}
