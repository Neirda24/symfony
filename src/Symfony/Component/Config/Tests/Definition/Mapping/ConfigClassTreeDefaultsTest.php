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
use Symfony\Component\Config\Definition\Dumper\YamlReferenceDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\TreeDefaultsConfig;

class ConfigClassTreeDefaultsTest extends TestCase
{
    protected function tearDown(): void
    {
        TreeDefaultsConfig::$formInstalled = true;
    }

    public function testTheReferenceShowsTheDefaultsOfTheTree()
    {
        TreeDefaultsConfig::$formInstalled = false;
        $tree = (new ConfigClass(TreeDefaultsConfig::class))->createTreeBuilder('acme')->buildTree();

        $this->assertSame(<<<'YAML'
            acme:
                debug:                '%kernel.debug%'
                form:
                    enabled:              false # Resolved at compile time
                    pool:                 cache.app
                    ttl:                  3600
                hosts:

                    # Default:
                    - localhost

            YAML, (new YamlReferenceDumper())->dumpNode($tree));
    }

    public function testParametersNamedByTreeDefaultsAreResolvedForMembersThatHoldNoString()
    {
        $configClass = new ConfigClass(TreeDefaultsConfig::class);
        $config = (new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), []);
        $resolve = static fn (string $value): mixed => '%kernel.debug%' === $value ? true : $value;

        $this->assertTrue($configClass->hydrate($config, 'acme', $resolve)->debug);

        // the definitions keep the parameter, which the container resolves
        $configClass->map($config, function (string $class, array $values) use (&$mapped) {
            return $mapped[$class] = (object) $values;
        }, 'acme');
        $this->assertSame('%kernel.debug%', $mapped[TreeDefaultsConfig::class]->debug);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid type for path "acme.debug". Expected "bool", but got "string".');

        $configClass->hydrate($config, 'acme');
    }

    public function testTheHookTellsWhetherASectionIsEnabledByDefault()
    {
        $configClass = new ConfigClass(TreeDefaultsConfig::class);

        $this->assertEquals(new CacheConfig(), $this->process([['debug' => false]])->form);
        $this->assertNull($this->process([['debug' => false, 'form' => false]])->form);

        // toArray() compares the section to the default of the tree, not to the null default of the class
        $this->assertSame(['debug' => false, 'form' => ['enabled' => false]], $configClass->toArray(new TreeDefaultsConfig(false)));
        $this->assertSame(['debug' => false], $configClass->toArray(new TreeDefaultsConfig(false, new CacheConfig())));

        TreeDefaultsConfig::$formInstalled = false;

        $this->assertNull($this->process([['debug' => false]])->form);
        $this->assertSame(['debug' => false], $configClass->toArray(new TreeDefaultsConfig(false)));
        $this->assertSame(['debug' => false, 'form' => ['enabled' => true]], $configClass->toArray(new TreeDefaultsConfig(false, new CacheConfig())));
    }

    public function testDeepMergingCanBeTurnedOff()
    {
        $this->assertSame(['b.example.com'], $this->process([['debug' => true, 'hosts' => ['a.example.com']], ['hosts' => ['b.example.com']]])->hosts);
    }

    private function process(array $configs): TreeDefaultsConfig
    {
        $configClass = new ConfigClass(TreeDefaultsConfig::class);

        return $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), $configs), 'acme');
    }
}
