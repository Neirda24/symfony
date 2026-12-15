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
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Mapping\ConfigLeaf;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Dsn;
use Symfony\Component\Config\Tests\Fixtures\Mapping\EnvConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MemoryStoreConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Port;
use Symfony\Component\Config\Tests\Fixtures\Mapping\RedisConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\StorageConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ValueObjectConfig;

class ConfigClassMapTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseNode::resetPlaceholders();
    }

    public function testEnvVarsReachTheInstantiatedCodeWhateverTheTypeOfTheirMember()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->map(EnvConfig::class, [['url' => 'env_123_URL', 'timeout' => 'env_123_TIMEOUT']]);

        $this->assertEquals(self::create(EnvConfig::class, ['url' => 'env_123_URL', 'timeout' => self::create(ConfigLeaf::class, ['env_123_TIMEOUT', 'acme.timeout'], [ConfigLeaf::class, 'int']), 'retries' => 3]), $config);
    }

    public function testValueObjectsAreCreatedByTheirFactory()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->map(ValueObjectConfig::class, [[
            'dsn' => 'redis://cache',
            'port' => 8080,
            'ttl' => '1 day',
            'timezone' => 'env_123_TZ',
            'since' => '2026-01-01',
            'replicas' => ['redis://replica'],
        ]]);

        $this->assertEquals(self::create(ValueObjectConfig::class, [
            'dsn' => self::create(Dsn::class, ['redis://cache'], [Dsn::class, 'fromString']),
            'port' => self::create(Port::class, [8080]),
            'ttl' => self::create(\DateInterval::class, ['1 day'], [\DateInterval::class, 'createFromDateString']),
            'timezone' => self::create(\DateTimeZone::class, ['env_123_TZ']),
            'since' => self::create(\DateTimeImmutable::class, ['2026-01-01']),
            'replicas' => [self::create(Dsn::class, ['redis://replica'], [Dsn::class, 'fromString'])],
        ]), $config);
    }

    public function testValueObjectsAreCheckedByTheirFactory()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "acme.port": The port 70000 is out of range.');

        $this->map(ValueObjectConfig::class, [['port' => 70000]]);
    }

    public function testPolymorphicMembersCreateTheSelectedClassOrTheOneOfTheirDefault()
    {
        $config = $this->map(StorageConfig::class, [['store' => ['memory' => ['limit' => 5]], 'adapter' => []]]);

        $this->assertEquals(self::create(StorageConfig::class, [
            'store' => self::create(MemoryStoreConfig::class, ['limit' => 5]),
            'adapter' => self::create(RedisConfig::class, ['host' => 'localhost', 'port' => 6379]),
            'fallbacks' => [],
        ]), $config);
    }

    private function map(string $class, array $configs): object
    {
        $configClass = new ConfigClass($class);
        $config = (new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), $configs);

        return $configClass->map($config, static fn (string $class, array $values, bool $arguments, ?array $factory) => self::create($class, $values, $factory, $arguments), 'acme');
    }

    private static function create(string $class, array $values, ?array $factory = null, bool $arguments = true): object
    {
        return (object) ['class' => $class, 'values' => $values, 'arguments' => $arguments, 'factory' => $factory];
    }
}
