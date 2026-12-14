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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurableInterface;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\AbstractExtension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\TypedConfigExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TransportConfig;

class AbstractExtensionTest extends TestCase
{
    public function testConfiguration()
    {
        $extension = new class extends AbstractExtension {
            public function configure(DefinitionConfigurator $definition): void
            {
                // load one
                $definition->import('../Fixtures/config/definition/foo.php');

                // load multiples
                $definition->import('../Fixtures/config/definition/multiple/*.php');

                // inline
                $definition->rootNode()
                    ->children()
                        ->scalarNode('ping')->defaultValue('inline')->end()
                    ->end();
            }
        };

        $expected = [
            'foo' => 'one',
            'bar' => 'multi',
            'baz' => 'multi',
            'ping' => 'inline',
        ];

        self::assertSame($expected, $this->processConfiguration($extension));
    }

    public function testPrependExtensionConfig()
    {
        $extension = new class extends AbstractExtension {
            public function configure(DefinitionConfigurator $definition): void
            {
                $definition->rootNode()
                    ->children()
                        ->scalarNode('foo')->end()
                    ->end();
            }

            public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
            {
                // prepend config from plain array
                $container->extension('third', ['foo' => 'pong'], true);

                // prepend config from external file
                $container->import('../Fixtures/config/packages/ping.yaml');
            }

            public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
            {
                $container->parameters()->set('foo_param', $config['foo']);
            }

            public function getAlias(): string
            {
                return 'third';
            }
        };

        $container = $this->processPrependExtension($extension);

        $expected = [
            ['foo' => 'a'],
            ['foo' => 'c1'],
            ['foo' => 'c2'],
            ['foo' => 'b'],
            ['foo' => 'ping'],
            ['foo' => 'zaa'],
            ['foo' => 'pong'],
            ['foo' => 'bar'],
        ];

        self::assertSame($expected, $container->getExtensionConfig('third'));

        $container = $this->processLoadExtension($extension, $expected);

        self::assertSame('bar', $container->getParameter('foo_param'));
    }

    public function testLoadExtension()
    {
        $extension = new class extends AbstractExtension {
            public function configure(DefinitionConfigurator $definition): void
            {
                $definition->import('../Fixtures/config/definition/foo.php');
            }

            public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
            {
                $container->parameters()
                    ->set('foo_param', $config)
                ;

                $container->services()
                    ->set('foo_service', \stdClass::class)
                ;

                $container->import('../Fixtures/config/services.php');
            }

            public function getAlias(): string
            {
                return 'micro';
            }
        };

        $container = $this->processLoadExtension($extension, [['foo' => 'bar']]);

        self::assertSame(['foo' => 'bar'], $container->getParameter('foo_param'));
        self::assertTrue($container->hasDefinition('foo_service'));
        self::assertTrue($container->hasDefinition('bar_service'));
    }

    protected function processConfiguration(ConfigurableInterface $configurable): array
    {
        $configuration = new Configuration($configurable, null, 'micro');

        return (new Processor())->process($configuration->getConfigTreeBuilder()->buildTree(), []);
    }

    public function testLoadConfigReceivesTheConfigurationObject()
    {
        $extension = new class extends AbstractExtension implements TypedConfigExtensionInterface {
            public ?TransportConfig $config = null;

            public function configure(DefinitionConfigurator $definition): void
            {
                // the tree derived from the class can still be tweaked, here to accept a DSN alone
                $definition->rootNode()
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $dsn) => ['dsn' => $dsn])
                    ->end();
            }

            public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
            {
                $builder->setParameter('transport.array', $config);
            }

            public function loadConfig(TransportConfig $config, ContainerBuilder $builder): void
            {
                $this->config = $config;
                $builder->setParameter('transport.dsn', $config->dsn);
            }

            public function getAlias(): string
            {
                return 'transport';
            }
        };

        $container = $this->processLoadExtension($extension, ['amqp://localhost', ['retry_codes' => ['503']]]);

        self::assertEquals(new TransportConfig('amqp://localhost', retryCodes: ['503']), $extension->config);
        self::assertSame('amqp://localhost', $container->getParameter('transport.dsn'));
        self::assertSame(['dsn' => 'amqp://localhost', 'retry_codes' => ['503'], 'debug' => false], $container->getParameter('transport.array'));
    }

    public function testConfigurationTreeIsDerivedFromTheClassOfLoadConfig()
    {
        $extension = new class extends AbstractExtension implements TypedConfigExtensionInterface {
            public function loadConfig(TransportConfig $config): void
            {
            }

            public function getAlias(): string
            {
                return 'transport';
            }
        };

        $tree = $extension->getConfiguration([], $this->createContainerBuilder())->getConfigTreeBuilder()->buildTree();

        self::assertSame(['dsn', 'debug', 'retry_codes'], array_keys($tree->getChildren()));
    }

    protected function processPrependExtension(PrependExtensionInterface $extension): ContainerBuilder
    {
        $thirdExtension = new class extends AbstractExtension {
            public function configure(DefinitionConfigurator $definition): void
            {
                $definition->import('../Fixtures/config/definition/foo.php');
            }

            public function getAlias(): string
            {
                return 'third';
            }
        };

        $container = $this->createContainerBuilder();
        $container->registerExtension($thirdExtension);
        $container->loadFromExtension('third', ['foo' => 'bar']);

        $extension->prepend($container);

        return $container;
    }

    protected function processLoadExtension(ExtensionInterface $extension, array $configs): ContainerBuilder
    {
        $container = $this->createContainerBuilder();

        $extension->load($configs, $container);

        return $container;
    }

    protected function createContainerBuilder(): ContainerBuilder
    {
        return new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'test',
        ]));
    }
}
