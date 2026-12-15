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
use Symfony\Component\Config\Tests\Fixtures\Mapping\Port;
use Symfony\Component\Config\Tests\Fixtures\Mapping\RedisConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\StorageConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ValueObjectConfig;

class ConfigClassToArrayTest extends TestCase
{
    public function testDefaultsAreLeftOut()
    {
        self::assertSame(['api_key' => 'key'], (new ConfigClass(AcmeConfig::class))->toArray(new AcmeConfig('key')));
    }

    public function testValuesAreComparedToTheDefaultsOfTheTree()
    {
        $config = new AcmeConfig(
            'key',
            timeout: 10,
            mode: Mode::Safe,
            hosts: ['example.com'],
            // the class defaults to a TTL of 3600, while the member defaults to an instance with a TTL of 60
            cache: new CacheConfig(),
            logger: new LoggerConfig('app'),
            secondaryCache: null,
        );

        self::assertSame([
            'api_key' => 'key',
            'timeout' => 10,
            'mode' => Mode::Safe,
            'hosts' => ['example.com'],
            'cache' => ['ttl' => 3600],
            'logger' => ['enabled' => true, 'channel' => 'app'],
            'secondary_cache' => ['enabled' => false],
        ], (new ConfigClass(AcmeConfig::class))->toArray($config));
    }

    public function testTheDefaultsThatAnInstanceStatesDoNotOverrideAnEarlierConfiguration()
    {
        $configClass = new ConfigClass(AcmeConfig::class);

        $merged = $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), [
            ['api_key' => 'key', 'timeout' => 60, 'cache' => ['ttl' => 120]],
            // 30 is the default of the class, and a TTL of 60 the one of the member
            $configClass->toArray(new AcmeConfig('key', timeout: 30)),
            $configClass->toArray(Partial::of(AcmeConfig::class, cache: new CacheConfig(ttl: 60))),
        ]));

        self::assertSame(60, $merged->timeout);
        self::assertSame(120, $merged->cache->ttl);
    }

    #[DataProvider('provideConfigs')]
    public function testArrayIsProcessedBackIntoAnEqualInstance(AcmeConfig $config)
    {
        $configClass = new ConfigClass(AcmeConfig::class);
        $tree = $configClass->createTreeBuilder('acme')->buildTree();

        self::assertEquals($config, $configClass->hydrate((new Processor())->process($tree, [$configClass->toArray($config)]), 'acme'));
    }

    public static function provideConfigs(): iterable
    {
        yield 'defaults' => [new AcmeConfig('key')];
        yield 'sections' => [new AcmeConfig('key', cache: new CacheConfig(pool: 'cache.redis', ttl: 60), logger: new LoggerConfig('app', 'debug'), secondaryCache: new CacheConfig(ttl: 5))];
        yield 'collections' => [new AcmeConfig('key', hosts: [], clients: ['github' => new ClientConfig('github', 'https://api.github.com', ['repo'])], fallbackModes: [Mode::Safe], ports: ['http' => [80, 8080]])];
    }

    public function testPolymorphicMembersAreTurnedIntoTheKeyOfTheirType()
    {
        $configClass = new ConfigClass(StorageConfig::class);
        $config = new StorageConfig(new RedisConfig(port: 6380), new MemcachedConfig(['cache:11211']), [new RedisConfig('backup')]);

        self::assertSame([
            'store' => ['redis' => ['port' => 6380]],
            'adapter' => ['memcached' => ['servers' => ['cache:11211']], 'type' => 'memcached'],
            'fallbacks' => [['redis' => ['host' => 'backup'], 'type' => 'redis']],
        ], $configClass->toArray($config));
        // the node of a polymorphic member has no default, so the instance is compared to the one of the class
        self::assertSame(['store' => ['memory' => []]], $configClass->toArray(new StorageConfig(new MemoryStoreConfig())));
        self::assertEquals($config, $this->processBack($configClass, $config));
    }

    public function testValueObjectsAreTurnedIntoTheScalarOfTheirNode()
    {
        $configClass = new ConfigClass(ValueObjectConfig::class);
        $config = new ValueObjectConfig(Dsn::fromString('redis://cache'), new Port(8080), timezone: new \DateTimeZone('Europe/Paris'), replicas: [Dsn::fromString('redis://replica')]);

        self::assertSame(['dsn' => 'redis://cache', 'port' => 8080, 'timezone' => 'Europe/Paris', 'replicas' => ['redis://replica']], $configClass->toArray($config));
        self::assertSame([], $configClass->toArray(new ValueObjectConfig()));
        self::assertEquals($config, $this->processBack($configClass, $config));
    }

    public function testAValueEqualToTheDefaultOfTheClassIsKeptWhenAHookGivesTheNodeAnotherOne()
    {
        $config = new #[Node(configure: [ConfigClassToArrayTest::class, 'shortenTtl'])] class {
            public function __construct(
                public readonly int $ttl = 3600,
            ) {
            }
        };
        $configClass = new ConfigClass($config::class);

        self::assertSame(['ttl' => 3600], $configClass->toArray($config));
        self::assertEquals($config, $this->processBack($configClass, $config));
    }

    public static function shortenTtl(ArrayNodeDefinition $node): void
    {
        $node->children()->integerNode('ttl')->defaultValue(60);
    }

    public function testInstanceOfAnotherClassIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ConfigClass(AcmeConfig::class))->toArray(new CacheConfig());
    }

    private function processBack(ConfigClass $configClass, object $config): object
    {
        $tree = $configClass->createTreeBuilder('acme')->buildTree();

        return $configClass->hydrate((new Processor())->process($tree, [$configClass->toArray($config)]), 'acme');
    }
}
