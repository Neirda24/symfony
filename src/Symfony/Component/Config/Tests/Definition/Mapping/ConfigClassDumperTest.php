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
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AcmeConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\HooksConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\LockConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\TransportConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\RefinedConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ReformattedConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ShortcutConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\StaleConfig;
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

    public function testTheWithMethodAcceptsWhatANormalizationHookReceivesNextToTheTypeOfTheMember()
    {
        $code = ConfigClassDumper::dumpWithMethod(HooksConfig::class);

        $this->assertStringContainsString('     * @param list<int>|list<int|string>|string|NotSet $signals', $code);
        $this->assertStringContainsString('        array|string|NotSet $signals = NotSet::Value,', $code);
        $this->assertStringContainsString('        int|ParamConfigurator|string|NotSet $level = NotSet::Value,', $code);
        $this->assertStringContainsString('        array|NotSet $hosts = NotSet::Value,', $code);

        $processed = $this->process(HooksConfig::class, (new ConfigClass(HooksConfig::class))->toArray(Partial::of(HooksConfig::class, signals: 'SIGTERM', level: 'debug')));

        $this->assertSame([15], $processed['signals']);
        $this->assertSame(7, $processed['level']);
    }

    public function testTheWithMethodAcceptsAnyValueOfANodeThatAHookDefines()
    {
        $this->assertStringContainsString('        mixed $context = NotSet::Value,', ConfigClassDumper::dumpWithMethod(HooksConfig::class));
        $this->assertStringContainsString('        mixed $resources = NotSet::Value,', ConfigClassDumper::dumpWithMethod(LockConfig::class));
    }

    public function testTheWithMethodTypesASectionWhoseClassNormalizesIt()
    {
        $code = ConfigClassDumper::dumpWithMethod(TransportConfig::class);

        $this->assertStringContainsString('        RetryStrategyConfig|Partial|array|string|ParamConfigurator|NotSet $retryStrategy = NotSet::Value,', $code);
        $this->assertStringContainsString('        CooldownStrategyConfig|Partial|array|string|ParamConfigurator|bool|null|NotSet $cooldownStrategy = NotSet::Value,', $code);
    }

    public function testThePhpDocOfTheWithMethodKeepsTheRefinementsOfTheMembers()
    {
        $code = ConfigClassDumper::dumpWithMethod(RefinedConfig::class);

        $this->assertStringContainsString('     * @param non-empty-string|ParamConfigurator|NotSet $name', $code);
        $this->assertStringContainsString('     * @param int<1, max>|ParamConfigurator|NotSet $workers', $code);
        $this->assertStringContainsString('     * @param int<0, 100>|ParamConfigurator|NotSet $ratio', $code);
        $this->assertStringContainsString("     * @param 'lax'|'strict'|ParamConfigurator|null|NotSet \$sameSite", $code);
        $this->assertStringContainsString("     * @param bool|'auto'|ParamConfigurator|NotSet \$secure", $code);
        $this->assertStringContainsString("     * @param 'fast'|'safe'|ParamConfigurator|NotSet \$mode", $code);
        $this->assertStringContainsString('     * @param class-string<\Countable>|ParamConfigurator|NotSet $collection', $code);
        $this->assertStringContainsString('     * @param array<string, int<1, 65535>>|NotSet $ports', $code);
        $this->assertStringContainsString("     * @param array{'host': string, 'port'?: int}|NotSet \$server", $code);
        // the native signature is unchanged
        $this->assertStringContainsString('        int|ParamConfigurator|NotSet $ratio = NotSet::Value,', $code);

        $code = ConfigClassDumper::dumpWithMethod(AcmeConfig::class);

        $this->assertStringContainsString('     * @param int<1, 120>|ParamConfigurator|NotSet $timeout', $code);
        $this->assertStringContainsString('     * @param Mode|value-of<Mode>|ParamConfigurator|NotSet $mode', $code);
    }

    public function testTheFreshnessOfTheWithMethodIgnoresItsFormatting()
    {
        $this->assertTrue(ConfigClassDumper::isWithMethodFresh(ReformattedConfig::class), ConfigClassDumper::dumpWithMethod(ReformattedConfig::class));
        $this->assertFalse(ConfigClassDumper::isWithMethodFresh(StaleConfig::class));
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
