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
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AcmeConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ClientConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\LoggerConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Mode;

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

    public function testInstanceOfAnotherClassIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ConfigClass(AcmeConfig::class))->toArray(new CacheConfig());
    }
}
