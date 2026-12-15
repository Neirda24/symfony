<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Definition\Mapping;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AcmeConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ClientConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Dsn;
use Symfony\Component\Config\Tests\Fixtures\Mapping\LoggerConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MemcachedConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MemoryStoreConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Mode;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MutableConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Port;
use Symfony\Component\Config\Tests\Fixtures\Mapping\RedisConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\StorageConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ValueObjectConfig;

class ConfigClassToArrayTest extends TestCase
{
    public function testEveryMemberIsStated()
    {
        self::assertSame([
            'api_key' => 'key',
            'timeout' => 10,
            'ratio' => 0.5,
            'debug' => false,
            'dsn' => null,
            'mode' => Mode::Safe,
            'hosts' => ['example.com'],
            'cache' => ['pool' => 'cache.app', 'ttl' => 3600],
            'logger' => ['enabled' => true, 'channel' => 'app', 'level' => 'info'],
            'secondary_cache' => ['enabled' => false],
            'port' => 80,
            'clients' => [],
            'fallback_modes' => [],
            'ports' => [],
            'extra' => [],
        ], (new ConfigClass(AcmeConfig::class))->toArray(new AcmeConfig('key', 10, 0.5, false, null, Mode::Safe, ['example.com'], new CacheConfig('cache.app', 3600), new LoggerConfig('app', 'info'), null, 80)));
    }

    public function testAnInstanceOverridesAnEarlierConfigurationWithEveryMemberItHolds()
    {
        $configClass = new ConfigClass(AcmeConfig::class);
        $earlier = ['api_key' => 'key', 'timeout' => 60, 'cache' => ['ttl' => 120]];

        // 30 is the default of the class, and a TTL of 60 the one of the member, which the instance states all the same
        $merged = $this->process($configClass, [$earlier, $configClass->toArray(self::createAcmeConfig(timeout: 30))]);

        self::assertSame(30, $merged->timeout);
        self::assertSame(60, $merged->cache->ttl);

        $merged = $this->process($configClass, [$earlier, $configClass->toArray(Partial::of(AcmeConfig::class, ratio: 0.9))]);

        self::assertSame(60, $merged->timeout);
        self::assertSame(120, $merged->cache->ttl);
        self::assertSame(0.9, $merged->ratio);
    }

    #[DataProvider('provideConfigs')]
    public function testArrayIsProcessedBackIntoAnEqualInstance(AcmeConfig $config)
    {
        $configClass = new ConfigClass(AcmeConfig::class);

        self::assertEquals($config, $this->process($configClass, [$configClass->toArray($config)]));
    }

    public static function provideConfigs(): iterable
    {
        yield 'defaults' => [self::createAcmeConfig()];
        yield 'sections' => [self::createAcmeConfig(cache: new CacheConfig('cache.redis', 60), logger: new LoggerConfig('app', 'debug'), secondaryCache: null)];
        yield 'collections' => [new AcmeConfig('key', 30, 0.5, false, null, Mode::Fast, [], new CacheConfig('cache.app', 60), null, new CacheConfig('cache.app', 5), 80, clients: ['github' => new ClientConfig('github', 'https://api.github.com', ['repo'])], fallbackModes: [Mode::Safe], ports: ['http' => [80, 8080]])];
    }

    public function testANullableSectionIsDisabledByNullAndEnabledByAnInstance()
    {
        $configClass = new ConfigClass(AcmeConfig::class);

        self::assertSame(['enabled' => false], $configClass->toArray(self::createAcmeConfig())['logger']);
        self::assertSame(['enabled' => true, 'channel' => 'app', 'level' => 'info'], $configClass->toArray(self::createAcmeConfig(logger: new LoggerConfig('app', 'info')))['logger']);
        self::assertSame(['enabled' => false], $configClass->toArray(self::createAcmeConfig(secondaryCache: null))['secondary_cache']);
    }

    public function testPolymorphicMembersAreTurnedIntoTheKeyOfTheirType()
    {
        $configClass = new ConfigClass(StorageConfig::class);
        $config = new StorageConfig(new RedisConfig('localhost', 6380), new MemcachedConfig(['cache:11211'], 11211), [new RedisConfig('backup', 6379)]);

        self::assertSame([
            'store' => ['redis' => ['host' => 'localhost', 'port' => 6380]],
            'adapter' => ['memcached' => ['servers' => ['cache:11211'], 'port' => 11211], 'type' => 'memcached'],
            'fallbacks' => [['redis' => ['host' => 'backup', 'port' => 6379], 'type' => 'redis']],
        ], $configClass->toArray($config));
        self::assertSame(['memory' => ['limit' => 100]], $configClass->toArray(new StorageConfig(new MemoryStoreConfig(100), new RedisConfig('localhost', 6379)))['store']);
        self::assertEquals($config, $this->process($configClass, [$configClass->toArray($config)]));
    }

    public function testValueObjectsAreTurnedIntoTheScalarOfTheirNode()
    {
        $configClass = new ConfigClass(ValueObjectConfig::class);
        $config = new ValueObjectConfig(Dsn::fromString('redis://cache'), new Port(8080), new \DateInterval('PT1H'), new \DateTimeZone('Europe/Paris'), null, [Dsn::fromString('redis://replica')]);

        self::assertSame(['dsn' => 'redis://cache', 'port' => 8080, 'ttl' => 'PT1H', 'timezone' => 'Europe/Paris', 'since' => null, 'replicas' => ['redis://replica']], $configClass->toArray($config));
        self::assertEquals($config, $this->process($configClass, [$configClass->toArray($config)]));
    }

    public function testAValueIsStatedWhateverDefaultAHookGivesItsNode()
    {
        $config = new #[Node(configure: [ConfigClassToArrayTest::class, 'shortenTtl'])] class(3600) {
            public function __construct(
                public readonly int $ttl,
            ) {
            }
        };
        $configClass = new ConfigClass($config::class);

        self::assertSame(['ttl' => 3600], $configClass->toArray($config));
        self::assertEquals($config, $this->process($configClass, [$configClass->toArray($config)]));
    }

    public static function shortenTtl(ArrayNodeDefinition $node): void
    {
        $node->children()->integerNode('ttl')->defaultValue(60);
    }

    public function testTheUninitializedPropertiesOfAClassWithoutAConstructorAreLeftOut()
    {
        $configClass = new ConfigClass(MutableConfig::class);
        $config = new MutableConfig();
        $config->limit = 5;

        self::assertSame(['limit' => 5], $configClass->toArray($config));
        self::assertSame('default', $this->process($configClass, [$configClass->toArray($config)])->name);
    }

    public function testInstanceOfAnotherClassIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ConfigClass(AcmeConfig::class))->toArray(new CacheConfig('cache.app', 3600));
    }

    private static function createAcmeConfig(int $timeout = 30, CacheConfig $cache = new CacheConfig('cache.app', 60), ?LoggerConfig $logger = null, ?CacheConfig $secondaryCache = new CacheConfig('cache.app', 3600)): AcmeConfig
    {
        return new AcmeConfig('key', $timeout, 0.5, false, null, Mode::Fast, ['localhost'], $cache, $logger, $secondaryCache, 80);
    }

    private function process(ConfigClass $configClass, array $configs): object
    {
        return $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), $configs), 'acme');
    }
}
