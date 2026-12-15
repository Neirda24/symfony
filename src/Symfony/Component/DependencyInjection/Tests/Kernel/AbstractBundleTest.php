<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\TypedConfigExtensionInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\BundleExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TransportConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\HttpCacheConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\PoolConfig;

class AbstractBundleTest extends TestCase
{
    public function testGetNameIsGuessedFromClass()
    {
        $bundle = new FooBarBundle();

        $this->assertSame('FooBarBundle', $bundle->getName());
    }

    public function testGetNameExplicit()
    {
        $bundle = new ExplicitlyNamedBundle();

        $this->assertSame('CustomName', $bundle->getName());
    }

    public function testGetPath()
    {
        $bundle = new FooBarBundle();

        // AbstractBundle assumes modern directory structure: dirname($file, 2)
        $this->assertSame(\dirname(__DIR__), $bundle->getPath());
    }

    public function testGetContainerExtension()
    {
        $bundle = new FooBarBundle();
        $extension = $bundle->getContainerExtension();

        $this->assertInstanceOf(ExtensionInterface::class, $extension);
        $this->assertInstanceOf(BundleExtension::class, $extension);
        $this->assertSame('foo_bar', $extension->getAlias());
    }

    public function testGetContainerExtensionIsCached()
    {
        $bundle = new FooBarBundle();

        $this->assertSame($bundle->getContainerExtension(), $bundle->getContainerExtension());
    }

    public function testSetContainer()
    {
        $bundle = new FooBarBundle();
        $container = $this->createStub(\Symfony\Component\DependencyInjection\ContainerInterface::class);

        $bundle->setContainer($container);
        $bundle->setContainer(null);

        // No assertion needed; verifies no error is thrown
        $this->assertTrue(true);
    }

    public function testLoadExtensionHookIsCalled()
    {
        $bundle = new LoadExtensionBundle();
        $extension = $bundle->getContainerExtension();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $extension->load([], $container);

        $this->assertTrue($container->hasParameter('load_extension.called'));
    }

    public function testLoadConfigHookReceivesTheConfigurationObject()
    {
        $bundle = new LoadConfigBundle();
        $extension = $bundle->getContainerExtension();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $extension->load([['dsn' => 'redis://localhost'], ['debug' => true]], $container);

        $this->assertEquals(new TransportConfig('redis://localhost', true), $bundle->config);
        $this->assertTrue($container->hasDefinition('transport'));
    }

    public function testTheConfigServiceReceivesTheValuesOfEnvVarsWithTheirTypes()
    {
        $bundle = new PoolBundle();
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->registerExtension($bundle->getContainerExtension());
        $container->loadFromExtension('pool', [
            'size' => '%env(int:POOL_SIZE)%',
            'timezone' => '%env(POOL_TIMEZONE)%',
            'idle_timeout' => '%env(POOL_IDLE_TIMEOUT)%',
        ]);
        $container->setAlias('pool_config', PoolConfig::class)->setPublic(true);
        $container->compile();

        // loadConfig() receives its object while the container is compiled, before the env vars have values
        $this->assertInstanceOf(PoolConfig::class, $bundle->config);

        eval('?>'.(new PhpDumper($container))->dump(['class' => $class = 'AbstractBundleTest_PoolContainer']));
        $_ENV += ['POOL_SIZE' => '25', 'POOL_TIMEZONE' => 'Europe/Paris', 'POOL_IDLE_TIMEOUT' => 'PT30S'];

        try {
            $config = (new $class())->get('pool_config');
        } finally {
            unset($_ENV['POOL_SIZE'], $_ENV['POOL_TIMEZONE'], $_ENV['POOL_IDLE_TIMEOUT']);
        }

        $this->assertSame(25, $config->size);
        $this->assertEquals(new \DateTimeZone('Europe/Paris'), $config->timezone);
        $this->assertEquals(new \DateInterval('PT30S'), $config->idleTimeout);
    }

    #[DataProvider('provideDebug')]
    public function testATreeDefaultNamingAParameterIsResolvedBeforeHydration(bool $debug)
    {
        $bundle = new HttpCacheBundle();
        $container = $this->createContainer($bundle, ['kernel.debug' => $debug]);
        $container->loadFromExtension('http_cache', []);
        $container->setAlias('http_cache_config', HttpCacheConfig::class)->setPublic(true);
        $container->compile();

        $this->assertSame($debug, $bundle->config->debug);
        // the definition of the config service keeps the parameter, which the container resolves
        $this->assertSame($debug, $container->get('http_cache_config')->debug);
    }

    public static function provideDebug(): iterable
    {
        yield [true];
        yield [false];
    }

    public function testTheUserOverridesATreeDefaultNamingAParameter()
    {
        $bundle = new HttpCacheBundle();
        $container = $this->createContainer($bundle, ['kernel.debug' => true, 'app.ttl' => 60]);
        $container->loadFromExtension('http_cache', ['debug' => false, 'default_ttl' => '%app.ttl%']);
        $container->compile();

        $this->assertEquals(new HttpCacheConfig(false, 60), $bundle->config);
    }

    public function testANullableConfigurationLetsTheBundleBeDisabled()
    {
        $bundle = new ToggledPoolBundle();
        $container = $this->createContainer($bundle);
        $container->loadFromExtension('toggled_pool', ['enabled' => false]);
        (new MergeExtensionConfigurationPass())->process($container);

        $this->assertTrue($bundle->loaded);
        $this->assertNull($bundle->config);
        $this->assertFalse($container->hasDefinition(PoolConfig::class));

        // an auto-registered bundle is loaded with an empty configuration, which enables it
        $bundle = new ToggledPoolBundle();
        $container = $this->createContainer($bundle);
        (new MergeExtensionConfigurationPass(['toggled_pool']))->process($container);

        $this->assertEquals(new PoolConfig(10, new \DateTimeZone('UTC'), new \DateInterval('PT5M')), $bundle->config);
        $this->assertTrue($container->hasDefinition(PoolConfig::class));
    }

    private function createContainer(AbstractBundle $bundle, array $parameters = []): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag(['kernel.environment' => 'test'] + $parameters));
        $container->registerExtension($bundle->getContainerExtension());

        return $container;
    }

    public function testBuildHook()
    {
        $bundle = new BuildBundle();
        $container = new ContainerBuilder();
        $bundle->build($container);

        $this->assertTrue($container->hasParameter('build.called'));
    }
}

class FooBarBundle extends AbstractBundle
{
}

class ExplicitlyNamedBundle extends AbstractBundle
{
    public function __construct()
    {
        $this->name = 'CustomName';
    }
}

class LoadExtensionBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->setParameter('load_extension.called', true);
    }
}

class LoadConfigBundle extends AbstractBundle implements TypedConfigExtensionInterface
{
    public ?TransportConfig $config = null;

    public function loadConfig(TransportConfig $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->config = $config;
        $container->services()->set('transport', \stdClass::class)->args([$config->dsn]);
    }
}

class PoolBundle extends AbstractBundle implements TypedConfigExtensionInterface
{
    public ?PoolConfig $config = null;

    public function loadConfig(PoolConfig $config): void
    {
        $this->config = $config;
    }
}

class HttpCacheBundle extends AbstractBundle implements TypedConfigExtensionInterface
{
    public ?HttpCacheConfig $config = null;

    public function loadConfig(HttpCacheConfig $config): void
    {
        $this->config = $config;
    }
}

class ToggledPoolBundle extends AbstractBundle implements TypedConfigExtensionInterface
{
    public bool $loaded = false;
    public ?PoolConfig $config = null;

    public function loadConfig(?PoolConfig $config, ContainerBuilder $container): void
    {
        $this->loaded = true;
        $this->config = $config;
    }
}

class BuildBundle extends AbstractBundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->setParameter('build.called', true);
    }
}
