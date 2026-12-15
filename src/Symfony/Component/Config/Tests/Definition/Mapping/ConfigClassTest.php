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
use Symfony\Component\Config\Definition\ArrayShapeGenerator;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Dumper\YamlReferenceDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Mapping\ConfigClassDumper;
use Symfony\Component\Config\Definition\Mapping\NotSet;
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AcmeConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AttributeItemsConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ClientConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CollidingKeysConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ComputedConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Dsn;
use Symfony\Component\Config\Tests\Fixtures\Mapping\EnvConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\InternalClassConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\LoggerConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MemcachedConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MemoryStoreConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Mode;
use Symfony\Component\Config\Tests\Fixtures\Mapping\MutableConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Port;
use Symfony\Component\Config\Tests\Fixtures\Mapping\RedisConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\RefinedConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ShortcutConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\StorageConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\TreeConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\UntypedUnionConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ValueObjectConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\WindowedConfig;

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
                mode:                 fast # One of "fast"; "safe"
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
                port:                 80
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
            debug: false,
            dsn: null,
            mode: Mode::Safe,
            hosts: ['a.example.com', 'b.example.com'],
            cache: new CacheConfig('cache.app', 60),
            logger: new LoggerConfig('acme', 'info'),
            secondaryCache: null,
            port: 'https',
            clients: [
                'github' => new ClientConfig('github', 'https://api.github.com'),
                'gitlab' => new ClientConfig('gitlab', 'https://gitlab.com', ['read']),
            ],
            fallbackModes: [Mode::Fast],
            ports: ['http' => [80, 8080]],
            extra: ['my-key' => ['any' => 'value']],
        ), $config);
    }

    public function testDefaultsOfTheClassApplyWhenNothingIsConfigured()
    {
        $this->assertEquals(self::createDefaultAcmeConfig('secret'), $this->process(AcmeConfig::class, [['api_key' => 'secret']]));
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

    public function testEnvVarsInMembersThatRejectStringsLeaveThemUninitialized()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->process(EnvConfig::class, [['url' => 'https://example.com', 'timeout' => 'env_123_TIMEOUT']]);

        $this->assertSame('https://example.com', $config->url);
        $this->assertSame(3, $config->retries);
        $this->assertFalse((new \ReflectionProperty($config, 'timeout'))->isInitialized($config));

        try {
            $config->timeout;
            $this->fail('The member is initialized.');
        } catch (\Error $e) {
            $this->assertSame('The value of "acme.timeout" is an env var, which the member "Symfony\Component\Config\Tests\Fixtures\Mapping\EnvConfig::$timeout" of type "int" cannot hold while the container is compiled, so the member stays uninitialized until the container runs. Resolve it at compile time with #[Node(resolvesAtCompileTime: true)], or accept a string in the type of the member.', ConfigClass::describeUnknownRead($e));
        }
    }

    public function testThePartialInstanceCanBeComparedAndCloned()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->process(EnvConfig::class, [['timeout' => 'env_123_TIMEOUT']]);

        $this->assertNotEquals(new EnvConfig('', 30, 3), $config);
        $this->assertEquals($config, clone $config);
    }

    public function testEnvVarsInValueObjectsLeaveThemUninitialized()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->process(ValueObjectConfig::class, [['dsn' => 'env_123_DSN', 'replicas' => ['env_123_REPLICA']]]);

        $this->assertEquals(new Port(80), $config->port);
        $this->assertFalse((new \ReflectionProperty($config, 'dsn'))->isInitialized($config));
        $this->assertFalse((new \ReflectionProperty($config, 'replicas'))->isInitialized($config));
    }

    public function testPropertiesThatAConstructorSetsStayUninitializedWhenEnvVarsFeedIt()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->process(ComputedConfig::class, [['seconds' => 'env_123_SECONDS']]);

        try {
            $config->milliseconds;
            $this->fail('The property is initialized.');
        } catch (\Error $e) {
            $this->assertSame('The property "Symfony\Component\Config\Tests\Fixtures\Mapping\ComputedConfig::$milliseconds" is set by the constructor, which runs only once the container runs, as the configuration of "acme" holds env vars whose values are unknown while the container is compiled.', ConfigClass::describeUnknownRead($e));
        }
    }

    public function testAConstructorThatReadsWhatANestedInstanceDoesNotKnowYetIsLeftToTheContainer()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $config = $this->process(WindowedConfig::class, [['window' => ['seconds' => 'env_123_SECONDS'], 'name' => 'pool']]);

        $this->assertSame('pool', $config->name);
        $this->assertFalse((new \ReflectionProperty($config, 'label'))->isInitialized($config));
    }

    public function testErrorsOfOtherUninitializedPropertiesAreNotExplained()
    {
        $this->assertNull(ConfigClass::describeUnknownRead(new \Error('Typed property Foo::$bar must not be accessed before initialization')));
    }

    public function testEnvVarsOfMembersResolvedAtCompileTimeAreResolved()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');
        BaseNode::setPlaceholderResolver(static fn (mixed $value) => 'env_123_RETRIES' === $value ? 5 : $value);

        $this->assertSame(5, $this->process(EnvConfig::class, [['retries' => 'env_123_RETRIES']])->retries);
    }

    public function testShortcutsAreDeclaredWithAcceptAndWrap()
    {
        $this->assertEquals(new ShortcutConfig(null, new CacheConfig('cache.app', 3600)), $this->process(ShortcutConfig::class, [[]]));
        $this->assertEquals(
            new ShortcutConfig(['10.0.0.0/8'], new CacheConfig('cache.redis', 3600)),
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

        $this->assertEquals(new CacheConfig('cache.app', 10), (new ConfigClass(CacheConfig::class))->hydrate($config['cache'], 'acme.cache'));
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
        $this->expectExceptionMessage('The configuration class "SplObjectStorage" must be a user-defined class that can be instantiated.');

        (new ConfigClass(InternalClassConfig::class))->createTreeBuilder('acme');
    }

    public function testTypeSelectsTheClassOfAPolymorphicMember()
    {
        $tree = (new ConfigClass(StorageConfig::class))->createTreeBuilder('acme')->buildTree();

        $this->assertSame(<<<'YAML'
            acme:
                store:                # Required
                    memory:
                        limit:                100
                    redis:
                        host:                 localhost
                        port:                 6379
                adapter:

                    # Selects the type, whose options are set next to this key or under the key of the type.
                    type:                 ~ # One of "redis"; "memcached"
                    redis:
                        host:                 localhost
                        port:                 6379
                    memcached:
                        servers:              [] # Required
                        port:                 11211
                fallbacks:

                    # Prototype
                    -

                        # Selects the type, whose options are set next to this key or under the key of the type.
                        type:                 ~ # One of "redis"; "memcached"
                        redis:
                            host:                 localhost
                            port:                 6379
                        memcached:
                            servers:              [] # Required
                            port:                 11211

            YAML, (new YamlReferenceDumper())->dumpNode($tree));

        $this->assertStringContainsString(<<<'SHAPE'
             *     }|array{
             *         type: "memcached",
             *         servers?: list<string|\Symfony\Component\Config\Loader\ParamConfigurator>,
             *         port?: int|\Symfony\Component\Config\Loader\ParamConfigurator, // Default: 11211
             *     },
            SHAPE, ArrayShapeGenerator::generate($tree));

        $configs = [
            ['store' => ['memory' => null]],
            ['adapter' => ['type' => 'memcached', 'servers' => ['a']]],
            ['fallbacks' => [['type' => 'redis', 'port' => 6380], ['memcached' => ['servers' => ['b']]]]],
        ];

        $this->assertSame([
            'store' => ['memory' => ['limit' => 100]],
            'adapter' => ['type' => 'memcached', 'memcached' => ['servers' => ['a'], 'port' => 11211]],
            'fallbacks' => [
                ['type' => 'redis', 'redis' => ['port' => 6380, 'host' => 'localhost']],
                ['memcached' => ['servers' => ['b'], 'port' => 11211], 'type' => 'memcached'],
            ],
        ], (new Processor())->process($tree, $configs));

        $this->assertEquals(
            new StorageConfig(new MemoryStoreConfig(100), new MemcachedConfig(['a'], 11211), [new RedisConfig('localhost', 6380), new MemcachedConfig(['b'], 11211)]),
            $this->process(StorageConfig::class, $configs),
        );
    }

    public function testPolymorphicMemberDefaultsToTheTypeOfItsDefault()
    {
        $redis = new RedisConfig('localhost', 6379);

        $this->assertEquals(new StorageConfig($redis, $redis, []), $this->process(StorageConfig::class, [['store' => ['redis' => []]]]));

        // the options set without a type are the ones of the type of the default
        $this->assertEquals(
            new StorageConfig($redis, new RedisConfig('cache.local', 6380), []),
            $this->process(StorageConfig::class, [['store' => ['redis' => []], 'adapter' => ['host' => 'cache.local']], ['adapter' => ['port' => 6380]]]),
        );
    }

    public function testLaterConfigurationCanSelectAnotherType()
    {
        $this->assertEquals(
            new StorageConfig(new RedisConfig('localhost', 6379), new MemcachedConfig(['b'], 11211), []),
            $this->process(StorageConfig::class, [
                ['store' => ['redis' => []], 'adapter' => ['type' => 'redis', 'host' => 'a']],
                ['adapter' => ['type' => 'memcached', 'servers' => ['b']]],
            ]),
        );
    }

    #[DataProvider('provideInvalidPolymorphicConfigs')]
    public function testInvalidPolymorphicConfigsAreRejected(array $config, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->process(StorageConfig::class, [$config]);
    }

    public static function provideInvalidPolymorphicConfigs(): iterable
    {
        yield 'two keyed types' => [['store' => ['memory' => [], 'redis' => []]], 'Invalid configuration for path "acme.store": Only one of "memory", "redis" can be configured, but "memory", "redis" are.'];
        yield 'no keyed type' => [['store' => []], 'Invalid configuration for path "acme.store": One of "memory", "redis" must be configured.'];
        yield 'unknown type' => [['store' => ['redis' => []], 'adapter' => ['type' => 'apcu']], 'The value "apcu" is not allowed for path "acme.adapter.type". Permissible values: "redis", "memcached".'];
        yield 'option of another type' => [['store' => ['redis' => []], 'adapter' => ['type' => 'memcached', 'host' => 'a', 'servers' => []]], 'Unrecognized option "host" under "acme.adapter.memcached".'];
        yield 'required option of the type' => [['store' => ['redis' => []], 'adapter' => ['type' => 'memcached']], 'The child config "servers" under "acme.adapter.memcached" must be configured.'];
    }

    public function testUnionOfClassesNeedsTypes()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Map a key to each class of the union with #[Node(types: [...])].');

        (new ConfigClass(UntypedUnionConfig::class))->createTreeBuilder('acme');
    }

    public function testValueObjectsAreCreatedFromScalars()
    {
        $tree = (new ConfigClass(ValueObjectConfig::class))->createTreeBuilder('acme')->buildTree();

        $this->assertSame(<<<'YAML'
            acme:
                dsn:                  'redis://localhost'
                port:                 80
                ttl:                  PT1H
                timezone:             UTC
                since:                null
                replicas:             []

            YAML, (new YamlReferenceDumper())->dumpNode($tree));

        $config = $this->process(ValueObjectConfig::class, [[
            'dsn' => 'memcached://cache',
            'port' => 8080,
            'ttl' => 'P1D',
            'timezone' => 'Europe/Paris',
            'since' => '2026-01-01T00:00:00+00:00',
            'replicas' => ['redis://a'],
        ]]);

        $this->assertEquals(new ValueObjectConfig(
            new Dsn('memcached', 'cache'),
            new Port(8080),
            new \DateInterval('P1D'),
            new \DateTimeZone('Europe/Paris'),
            new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            [new Dsn('redis', 'a')],
        ), $config);
        $this->assertEquals(
            new ValueObjectConfig(new Dsn('redis', 'localhost'), new Port(80), new \DateInterval('PT1H'), new \DateTimeZone('UTC'), null),
            $this->process(ValueObjectConfig::class, [[]]),
        );
    }

    public function testValueObjectsTellWhyAScalarIsInvalid()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "acme.replicas.0": The DSN "nope" is invalid.');

        $this->process(ValueObjectConfig::class, [['replicas' => ['nope']]]);
    }

    public function testRefinedPhpDocTypesConstrainTheNodes()
    {
        $tree = (new ConfigClass(RefinedConfig::class))->createTreeBuilder('acme')->buildTree();

        $this->assertStringContainsString(<<<'YAML'
                same_site:            null # One of "lax"; "strict"; null
                secure:               auto # One of true; false; "auto"
                mode:                 fast # One of "fast"; "safe"
            YAML, (new YamlReferenceDumper())->dumpNode($tree));

        $config = $this->process(RefinedConfig::class, [[
            'name' => 'app',
            'same_site' => 'strict',
            'secure' => true,
            'collection' => \ArrayIterator::class,
            'ports' => ['http' => 80],
            'scopes' => ['read'],
            'server' => ['host' => 'example.com', 'port' => 8080],
            'routes' => [['path' => '/a', 'methods' => ['GET']], ['path' => '/b']],
        ]]);

        $this->assertEquals(new RefinedConfig('app', 1, 50, 'strict', true, 'fast', \ArrayIterator::class, ['localhost'], ['host' => 'example.com', 'port' => 8080], ports: ['http' => 80], scopes: ['read'], routes: [['path' => '/a', 'methods' => ['GET']], ['path' => '/b', 'methods' => []]]), $config);
    }

    #[DataProvider('provideInvalidRefinedConfigs')]
    public function testRefinedPhpDocTypesRejectInvalidValues(array $config, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->process(RefinedConfig::class, [['name' => 'app', ...$config]]);
    }

    public static function provideInvalidRefinedConfigs(): iterable
    {
        yield 'non-empty-string' => [['name' => ''], 'The path "acme.name" cannot contain an empty value, but got "".'];
        yield 'positive-int' => [['workers' => 0], 'The value 0 is too small for path "acme.workers". Should be greater than or equal to 1'];
        yield 'int range' => [['ratio' => 101], 'The value 101 is too big for path "acme.ratio". Should be less than or equal to 100'];
        yield 'literal strings' => [['same_site' => 'none'], 'The value "none" is not allowed for path "acme.same_site". Permissible values: "lax", "strict", null.'];
        yield 'bool or literal' => [['secure' => 'yes'], 'The value "yes" is not allowed for path "acme.secure". Permissible values: true, false, "auto".'];
        yield 'value-of' => [['mode' => 'slow'], 'The value "slow" is not allowed for path "acme.mode". Permissible values: "fast", "safe".'];
        yield 'class-string of a missing class' => [['collection' => 'Acme\Missing'], 'Invalid configuration for path "acme.collection": The class "Acme\Missing" does not exist.'];
        yield 'class-string of another class' => [['collection' => \stdClass::class], 'Invalid configuration for path "acme.collection": The class "stdClass" must extend or implement "Countable".'];
        yield 'non-empty-list' => [['hosts' => []], 'The path "acme.hosts" should have at least 1 element(s) defined.'];
        yield 'items' => [['hosts' => ['']], 'The path "acme.hosts.0" cannot contain an empty value, but got "".'];
        yield 'items of a map' => [['ports' => ['http' => 0]], 'The value 0 is too small for path "acme.ports.http". Should be greater than or equal to 1'];
        yield 'literal items' => [['scopes' => ['admin']], 'The value "admin" is not allowed for path "acme.scopes.0". Permissible values: "read", "write".'];
        yield 'shape' => [['server' => ['host' => 'a', 'port' => 'http']], 'Invalid type for path "acme.server.port". Expected "int", but got "string".'];
        yield 'list of shapes' => [['routes' => [['methods' => []]]], 'The child config "path" under "acme.routes.0" must be configured.'];
    }

    public function testItemTypesCanBeDeclaredWithoutPhpDoc()
    {
        $config = $this->process(AttributeItemsConfig::class, [[
            'hosts' => ['a.example.com'],
            'clients' => ['github' => ['base_uri' => 'https://api.github.com']],
            'modes' => ['safe'],
            'same_site' => 'strict',
            'ratio' => 2,
        ]]);

        $this->assertEquals(new AttributeItemsConfig(
            sameSite: 'strict',
            limit: null,
            ratio: 2.0,
            anything: null,
            hosts: ['a.example.com'],
            clients: ['github' => new ClientConfig('github', 'https://api.github.com')],
            modes: [Mode::Safe],
        ), $config);
    }

    public function testValuesOfTheAttributeAreEnforced()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "none" is not allowed for path "acme.same_site". Permissible values: "lax", "strict".');

        $this->process(AttributeItemsConfig::class, [['same_site' => 'none']]);
    }

    public function testAnObjectStatesEveryMember()
    {
        $this->assertSame([
            'api_key' => 'secret',
            'timeout' => 10,
            'ratio' => 0.5,
            'debug' => false,
            'dsn' => null,
            'mode' => Mode::Safe,
            'hosts' => ['localhost'],
            'cache' => ['pool' => 'cache.acme', 'ttl' => 3600],
            'logger' => ['enabled' => true, 'channel' => 'acme', 'level' => 'info'],
            'secondary_cache' => ['enabled' => false],
            'port' => 80,
            'clients' => ['main' => ['name' => 'main', 'base_uri' => 'https://example.com', 'scopes' => []]],
            'fallback_modes' => [],
            'ports' => [],
            'extra' => [],
        ], (new ConfigClass(AcmeConfig::class))->toArray(new AcmeConfig(
            'secret',
            timeout: 10,
            ratio: 0.5,
            debug: false,
            dsn: null,
            mode: Mode::Safe,
            hosts: ['localhost'],
            cache: new CacheConfig('cache.acme', 3600),
            logger: new LoggerConfig('acme', 'info'),
            secondaryCache: null,
            port: 80,
            clients: ['main' => new ClientConfig('main', 'https://example.com')],
        )));
    }

    public function testAnObjectSetsTheMembersItHoldsOverAnotherFileWhileAPartialObjectKeepsTheOthers()
    {
        $configClass = new ConfigClass(AcmeConfig::class);
        $earlier = ['api_key' => 'secret', 'timeout' => 60, 'logger' => ['channel' => 'acme'], 'clients' => ['main' => ['base_uri' => 'https://example.com']]];

        // an object holds every member, its defaults included, so the 30 it states overrides the 60 of the earlier file
        $config = $this->process(AcmeConfig::class, [$earlier, $configClass->toArray(self::createDefaultAcmeConfig('other'))]);

        $this->assertSame('other', $config->apiKey);
        $this->assertSame(30, $config->timeout);
        $this->assertNull($config->logger);
        // an empty map merges into the earlier one
        $this->assertSame('https://example.com', $config->clients['main']->baseUri);

        $config = $this->process(AcmeConfig::class, [$earlier, $configClass->toArray(Partial::of(AcmeConfig::class, apiKey: 'other', ratio: 0.9, clients: ['main' => Partial::of(ClientConfig::class, scopes: ['read'])]))]);

        $this->assertSame('other', $config->apiKey);
        $this->assertSame(60, $config->timeout);
        $this->assertSame(0.9, $config->ratio);
        $this->assertSame('acme', $config->logger->channel);
        $this->assertSame('https://example.com', $config->clients['main']->baseUri);
        $this->assertSame(['read'], $config->clients['main']->scopes);
    }

    public function testAPartialObjectStatesTheMembersItIsGiven()
    {
        $partial = Partial::of(AcmeConfig::class, timeout: '%env(int:ACME_TIMEOUT)%', debug: false, logger: Partial::of(LoggerConfig::class, level: 'debug'), secondaryCache: null);

        $this->assertSame([
            'timeout' => '%env(int:ACME_TIMEOUT)%',
            'debug' => false,
            'logger' => ['enabled' => true, 'level' => 'debug'],
            'secondary_cache' => ['enabled' => false],
        ], (new ConfigClass(AcmeConfig::class))->toArray($partial));
    }

    public function testAPartialObjectLeavesOutTheMembersThatAreNotSet()
    {
        $partial = Partial::of(AcmeConfig::class, timeout: NotSet::Value, dsn: null)->when('prod');

        $this->assertSame(['dsn' => null], (new ConfigClass(AcmeConfig::class))->toArray($partial));
        $this->assertTrue($partial->isFor('prod'));
        $this->assertFalse($partial->isFor('dev'));
        $this->assertFalse($partial->whenNot('prod')->isFor('prod'));
    }

    public function testTheWithMethodTypesWhatAPartialObjectAccepts()
    {
        $code = ConfigClassDumper::dumpWithMethod(AcmeConfig::class);

        $this->assertStringContainsString('        int|ParamConfigurator|NotSet $timeout = NotSet::Value,', $code);
        $this->assertStringContainsString('        string|ParamConfigurator|null|NotSet $dsn = NotSet::Value,', $code);
        $this->assertStringContainsString('        Mode|string|ParamConfigurator|NotSet $mode = NotSet::Value,', $code);
        $this->assertStringContainsString('        LoggerConfig|Partial|array|bool|null|NotSet $logger = NotSet::Value,', $code);
        $this->assertStringContainsString('     * @param array<string, ClientConfig|Partial<ClientConfig>|array<string, mixed>>|NotSet $clients', $code);
        $this->assertFalse(ConfigClassDumper::isWithMethodFresh(AcmeConfig::class));
    }

    public function testAPartialObjectRejectsUnknownMembers()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('has no member "$timeOut", it has "$apiKey", "$timeout"');

        (new ConfigClass(AcmeConfig::class))->toArray(Partial::of(AcmeConfig::class, timeOut: 10));
    }

    private static function createDefaultAcmeConfig(string $apiKey): AcmeConfig
    {
        return new AcmeConfig($apiKey, 30, 0.5, false, null, Mode::Fast, ['localhost'], new CacheConfig('cache.app', 60), null, new CacheConfig('cache.app', 3600), 80);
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
