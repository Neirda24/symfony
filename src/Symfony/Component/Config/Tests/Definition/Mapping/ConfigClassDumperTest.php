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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Mapping\ConfigClassDumper;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\HooksConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ShortcutConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\StorageConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ValueObjectConfig;

class ConfigClassDumperTest extends TestCase
{
    public function testTheWithMethodTypesPolymorphicMembersWithTheClassesOfTheirTypes()
    {
        $code = ConfigClassDumper::dumpWithMethod(StorageConfig::class);

        $this->assertStringContainsString('     * @param MemoryStoreConfig|RedisConfig|Partial<MemoryStoreConfig|RedisConfig>|array<string, mixed>|NotSet $store', $code);
        $this->assertStringContainsString('     * @param list<RedisConfig|MemcachedConfig|Partial<RedisConfig|MemcachedConfig>|array<string, mixed>>|NotSet $fallbacks', $code);
        $this->assertStringContainsString('        RedisConfig|MemcachedConfig|Partial|array|NotSet $adapter = NotSet::Value,', $code);
    }

    public function testTheWithMethodTypesValueObjectsWithTheScalarOfTheirNode()
    {
        $code = ConfigClassDumper::dumpWithMethod(ValueObjectConfig::class);

        $this->assertStringContainsString('        Dsn|string|ParamConfigurator|NotSet $dsn = NotSet::Value,', $code);
        $this->assertStringContainsString('        Port|int|ParamConfigurator|NotSet $port = NotSet::Value,', $code);
        $this->assertStringContainsString('        \DateTimeImmutable|string|ParamConfigurator|null|NotSet $since = NotSet::Value,', $code);
        $this->assertStringContainsString('     * @param list<Dsn|string>|NotSet $replicas', $code);
    }

    public function testTheWithMethodAcceptsAnyValueOfANodeThatAHookNormalizesOrReplaces()
    {
        $code = ConfigClassDumper::dumpWithMethod(HooksConfig::class);

        $this->assertStringContainsString('        mixed $signals = NotSet::Value,', $code);
        $this->assertStringContainsString('        mixed $context = NotSet::Value,', $code);
        $this->assertStringContainsString('        array|NotSet $hosts = NotSet::Value,', $code);
    }

    public function testTheWithMethodAcceptsTheScalarsThatASectionWraps()
    {
        $this->assertStringContainsString('        CacheConfig|Partial|array|string|ParamConfigurator|NotSet $cache = NotSet::Value,', ConfigClassDumper::dumpWithMethod(ShortcutConfig::class));
    }

    public function testAPolymorphicConfigurationConvertsToTheClassItSelects()
    {
        $config = [
            'store' => ['redis' => ['host' => 'cache.local']],
            'adapter' => ['type' => 'memcached', 'servers' => ['a']],
            'fallbacks' => [['type' => 'redis', 'port' => 6380], ['memcached' => ['servers' => ['b']]]],
        ];

        $this->assertSame(<<<'PHP'
            \Symfony\Component\Config\Definition\Mapping\Partial::of(\Symfony\Component\Config\Tests\Fixtures\Mapping\StorageConfig::class,
                store: \Symfony\Component\Config\Definition\Mapping\Partial::of(\Symfony\Component\Config\Tests\Fixtures\Mapping\RedisConfig::class,
                    host: 'cache.local',
                ),
                adapter: \Symfony\Component\Config\Definition\Mapping\Partial::of(\Symfony\Component\Config\Tests\Fixtures\Mapping\MemcachedConfig::class,
                    servers: [
                        'a',
                    ],
                ),
                fallbacks: [
                    \Symfony\Component\Config\Definition\Mapping\Partial::of(\Symfony\Component\Config\Tests\Fixtures\Mapping\RedisConfig::class,
                        port: 6380,
                    ),
                    \Symfony\Component\Config\Definition\Mapping\Partial::of(\Symfony\Component\Config\Tests\Fixtures\Mapping\MemcachedConfig::class,
                        servers: [
                            'b',
                        ],
                    ),
                ],
            )
            PHP, $code = ConfigClassDumper::dumpConfig(StorageConfig::class, $config));

        $this->assertEquals($this->process(StorageConfig::class, $config), $this->process(StorageConfig::class, (new ConfigClass(StorageConfig::class))->toArray(eval('return '.$code.';'))));
    }

    public function testAConfigurationThatSelectsNoSingleTypeIsLeftAsAnArray()
    {
        $code = ConfigClassDumper::dumpConfig(StorageConfig::class, ['store' => ['memory' => [], 'redis' => []]]);

        $this->assertStringContainsString("    store: [\n        'memory' => [],\n        'redis' => [],\n    ],", $code);
    }

    public function testValueObjectsConvertToTheScalarsOfTheirNodes()
    {
        $config = ['dsn' => 'redis://cache.local', 'port' => 8080, 'replicas' => ['redis://replica']];
        $code = ConfigClassDumper::dumpConfig(ValueObjectConfig::class, $config);

        $this->assertSame($this->process(ValueObjectConfig::class, $config), $this->process(ValueObjectConfig::class, (new ConfigClass(ValueObjectConfig::class))->toArray(eval('return '.$code.';'))));
    }

    /**
     * @param class-string $class
     */
    private function process(string $class, array $config): array
    {
        return (new Processor())->process((new ConfigClass($class))->createTreeBuilder('acme')->buildTree(), [$config]);
    }
}
