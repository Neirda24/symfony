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
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Dumper\YamlReferenceDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AcmeConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ClientConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CollidingKeysConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\DateConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\EnvConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\LoggerConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Mode;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MutableConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ShortcutConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\TreeConfig;

class ConfigClassTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseNode::resetPlaceholders();
    }

    public function testTreeIsDerivedFromTheClass()
    {
        $tree = (new ConfigClass(AcmeConfig::class))->createTreeBuilder('acme')->buildTree();

        $this->assertSame(<<<'YAML'
            acme:

                # The key to call the API with.
                api_key:              ~ # Required
                timeout:              30
                ratio:                0.5
                debug:                false
                dsn:                  null
                mode:                 !php/enum Symfony\Component\Config\Tests\Fixtures\Mapping\Mode::Fast # One of "fast"; "safe"
                hosts:

                    # Default:
                    - localhost
                cache:
                    pool:                 cache.app
                    ttl:                  60
                logger:
                    enabled:              false # Resolved at compile time
                    channel:              ~
                    level:                info
                secondary_cache:
                    enabled:              true # Resolved at compile time
                    pool:                 cache.app
                    ttl:                  3600
                clients:

                    # Prototype
                    name:
                        name:                 ~
                        base_uri:             ~ # Required
                        scopes:               []
                fallback_modes:       []
                ports:

                    # Prototype
                    -                     []
                extra:                []
                port:                 80

            YAML, (new YamlReferenceDumper())->dumpNode($tree));
    }

    public function testMergedConfigurationsAreHydrated()
    {
        $config = $this->process(AcmeConfig::class, [
            ['api_key' => 'secret', 'hosts' => ['a.example.com'], 'clients' => ['github' => ['base_uri' => 'https://api.github.com']]],
            [
                'timeout' => 60,
                'ratio' => 1,
                'mode' => 'safe',
                'hosts' => ['b.example.com'],
                'logger' => ['channel' => 'acme'],
                'secondary_cache' => false,
                'clients' => [['name' => 'gitlab', 'base_uri' => 'https://gitlab.com', 'scopes' => ['read']]],
                'fallback_modes' => ['fast'],
                'ports' => ['http' => [80, 8080]],
                'extra' => ['my-key' => ['any' => 'value']],
                'port' => 'https',
            ],
        ]);

        $this->assertEquals(new AcmeConfig(
            apiKey: 'secret',
            timeout: 60,
            ratio: 1.0,
            mode: Mode::Safe,
            hosts: ['a.example.com', 'b.example.com'],
            cache: new CacheConfig(ttl: 60),
            logger: new LoggerConfig('acme'),
            secondaryCache: null,
            clients: [
                'github' => new ClientConfig('github', 'https://api.github.com'),
                'gitlab' => new ClientConfig('gitlab', 'https://gitlab.com', ['read']),
            ],
            fallbackModes: [Mode::Fast],
            ports: ['http' => [80, 8080]],
            extra: ['my-key' => ['any' => 'value']],
            port: 'https',
        ), $config);
    }

    public function testDefaultsOfTheClassApplyWhenNothingIsConfigured()
    {
        $this->assertEquals(new AcmeConfig('secret'), $this->process(AcmeConfig::class, [['api_key' => 'secret']]));
    }

    public function testMembersOfAnEnabledSectionAreRequired()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The child config "channel" under "acme.logger" must be configured.');

        $this->process(AcmeConfig::class, [['api_key' => 'secret', 'logger' => true]]);
    }

    public function testExceptionsOfTheConstructorTellThePath()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "acme": The API key cannot be blank.');

        $this->process(AcmeConfig::class, [['api_key' => ' ']]);
    }

    public function testConstraintsOfTheAttributeApply()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value 500 is too big for path "acme.timeout".');

        $this->process(AcmeConfig::class, [['api_key' => 'secret', 'timeout' => 500]]);
    }

    public function testEnvVarsReachMembersThatAcceptStrings()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->process(EnvConfig::class, [['url' => 'env_123_URL']]);

        $this->assertSame('env_123_URL', $config->url);
    }

    public function testEnvVarsCannotReachMembersThatRejectStrings()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value of "acme.timeout" is an env var, which the member "Symfony\Component\Config\Tests\Fixtures\Mapping\EnvConfig::$timeout" of type "int" cannot hold while the container is compiled.');

        $this->process(EnvConfig::class, [['timeout' => 'env_123_TIMEOUT']]);
    }

    public function testEnvVarsOfMembersResolvedAtCompileTimeAreResolved()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');
        BaseNode::setPlaceholderResolver(static fn (mixed $value) => 'env_123_RETRIES' === $value ? 5 : $value);

        $this->assertSame(5, $this->process(EnvConfig::class, [['retries' => 'env_123_RETRIES']])->retries);
    }

    public function testShortcutsAreDeclaredWithAcceptAndWrap()
    {
        $this->assertEquals(new ShortcutConfig(), $this->process(ShortcutConfig::class, [[]]));
        $this->assertEquals(
            new ShortcutConfig(['10.0.0.0/8'], new CacheConfig('cache.redis')),
            $this->process(ShortcutConfig::class, [['subnets' => '10.0.0.0/8', 'cache' => 'cache.redis']]),
        );
    }

    public function testPublicPropertiesAreMappedWhenThereIsNoConstructor()
    {
        $config = $this->process(MutableConfig::class, [['limit' => 10]]);

        $this->assertSame('default', $config->name);
        $this->assertSame(10, $config->limit);
    }

    public function testClassCanBeAppendedToATreeThatIsNotDerived()
    {
        $treeBuilder = new TreeBuilder('acme');
        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('enabled')->defaultTrue()->end()
                ->append((new ConfigClass(CacheConfig::class))->createNode('cache')->addDefaultsIfNotSet())
            ->end();

        $config = (new Processor())->process($treeBuilder->buildTree(), [['cache' => ['ttl' => 10]]]);

        $this->assertEquals(new CacheConfig(ttl: 10), (new ConfigClass(CacheConfig::class))->hydrate($config['cache'], 'acme.cache'));
    }

    public function testClassThatContainsItselfIsRejected()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The configuration class "%s" cannot contain itself', TreeConfig::class));

        (new ConfigClass(TreeConfig::class))->createTreeBuilder('acme');
    }

    public function testMembersMappingToTheSameKeyAreRejected()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('both map to the "foo_bar" key');

        (new ConfigClass(CollidingKeysConfig::class))->createTreeBuilder('acme');
    }

    public function testClassesThatAreNotConfigurationClassesAreRejected()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The configuration class "DateTimeImmutable" must be a user-defined class that can be instantiated.');

        (new ConfigClass(DateConfig::class))->createTreeBuilder('acme');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function process(string $class, array $configs): object
    {
        $configClass = new ConfigClass($class);

        return $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), $configs), 'acme');
    }
}
