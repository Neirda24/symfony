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
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\ArrayShapeGenerator;
use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\Dumper\YamlReferenceDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\HooksConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\LockConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\BusConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\CooldownStrategyConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\MessengerConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\RetryStrategyConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\TransportConfig;

class ConfigClassHooksTest extends TestCase
{
    public function testLockTreeDumpsLikeTheHandWrittenOne()
    {
        $original = self::createLockTree();
        $derived = self::deriveTree(LockConfig::class, 'lock');

        $this->assertSame((new YamlReferenceDumper())->dumpNode($original), (new YamlReferenceDumper())->dumpNode($derived));
        // the types that the normalization hooks accept reach the JSON schema and the PHP config shapes
        $this->assertSame((new JsonSchemaDumper())->dumpNode($original), (new JsonSchemaDumper())->dumpNode($derived));
        $this->assertSame(ArrayShapeGenerator::generate($original), ArrayShapeGenerator::generate($derived));
    }

    #[DataProvider('provideLockConfigs')]
    public function testLockTreeProcessesLikeTheHandWrittenOne(array $configs)
    {
        $this->assertSame(
            (new Processor())->process(self::createLockTree(), $configs),
            (new Processor())->process(self::deriveTree(LockConfig::class, 'lock'), $configs),
        );
    }

    public static function provideLockConfigs(): iterable
    {
        yield 'nothing' => [[]];
        yield 'disabled' => [[false]];
        yield 'one store' => [['flock']];
        yield 'list of stores' => [[['redis://r1', 'redis://r2']]];
        yield 'map of resources' => [[['foo' => 'semaphore', 'bar' => ['flock', 'redis://r1']]]];
        yield 'service store' => [[['resources' => ['default' => ['service_id' => 'app.connection', 'advisory' => true]]]]];
        yield 'service store at the root' => [[['service_id' => 'app.connection']]];
        yield 'named resources' => [[['resources' => [['name' => 'foo', 'value' => 'flock'], ['name' => 'foo', 'value' => 'redis://r1']]]]];
        yield 'null store' => [[['resources' => ['foo' => null]]]];
        yield 'stores are replaced' => [[['resources' => ['foo' => ['flock', 'semaphore']]], ['resources' => ['foo' => 'redis://r1']]]];
    }

    public function testLockStoresAreHydratedWithTheTypeOfTheMember()
    {
        $configClass = new ConfigClass(LockConfig::class);
        $config = $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('lock')->buildTree(), [['foo' => ['flock', ['service_id' => 'app.connection']]]]), 'lock');

        $this->assertEquals(new LockConfig(true, ['foo' => ['flock', ['service_id' => 'app.connection', 'advisory' => false]]]), $config);
    }

    public function testInvalidLockStoresFailLikeInTheHandWrittenTree()
    {
        $message = $this->getExceptionMessage(static fn () => (new Processor())->process(self::createLockTree(), [['foo' => [['service_id' => 1]]]]));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        (new Processor())->process(self::deriveTree(LockConfig::class, 'lock'), [['foo' => [['service_id' => 1]]]]);
    }

    public function testMessengerTreeDumpsLikeTheHandWrittenOne()
    {
        $original = (new YamlReferenceDumper())->dumpNode(self::createMessengerTree());

        // a transport without DSN is required to have one, and the multipliers declared float default to floats
        $original = str_replace(['dsn:                  ~', 'multiplier:           2'], ['dsn:                  ~ # Required', 'multiplier:           2.0'], $original);

        $this->assertSame($original, (new YamlReferenceDumper())->dumpNode(self::deriveTree(MessengerConfig::class, 'messenger')));
    }

    #[DataProvider('provideMessengerConfigs')]
    public function testMessengerTreeProcessesLikeTheHandWrittenOne(array $configs)
    {
        $original = (new Processor())->process(self::createMessengerTree(), $configs);
        $derived = (new Processor())->process(self::deriveTree(MessengerConfig::class, 'messenger'), $configs);

        // the multipliers are declared float, so their defaults are floats too
        array_walk_recursive($original, static function (&$value, $key) {
            if ('multiplier' === $key) {
                $value = (float) $value;
            }
        });

        $this->assertSame($original, $derived);
    }

    public static function provideMessengerConfigs(): iterable
    {
        yield 'nothing' => [[]];
        yield 'transport as a DSN' => [[['transports' => ['async' => 'amqp://localhost']]]];
        yield 'strategies as services' => [[['transports' => ['async' => ['dsn' => 'doctrine://default', 'retry_strategy' => 'app.retry', 'cooldown_strategy' => 'app.cooldown', 'options' => ['queue_name' => 'high']]]]]];
        yield 'strategies as arrays' => [[['transports' => ['async' => ['dsn' => 'sync://', 'retry_strategy' => ['max_retries' => 5], 'cooldown_strategy' => ['failure_threshold' => 2]]]]]];
        yield 'cooldown enabled' => [[['transports' => ['async' => ['dsn' => 'sync://', 'cooldown_strategy' => true]]]]];
        yield 'buses' => [[['default_bus' => 'command.bus', 'buses' => ['command.bus' => ['messages' => 'App\Command'], 'query.bus' => []]]]];
        yield 'merged' => [[['transports' => ['async' => 'amqp://localhost']], ['transports' => ['async' => ['retry_strategy' => ['delay' => 10]]], 'failure_transport' => 'failed']]];
    }

    public function testMessengerConfigIsHydrated()
    {
        $configClass = new ConfigClass(MessengerConfig::class);
        $config = $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('messenger')->buildTree(), [
            ['transports' => ['async' => ['dsn' => 'sync://', 'retry_strategy' => 'app.retry', 'cooldown_strategy' => 'app.cooldown']]],
        ]), 'messenger');

        $this->assertEquals(new MessengerConfig(['async' => new TransportConfig(
            'sync://',
            null,
            [],
            null,
            new RetryStrategyConfig('app.retry', 3, 1000, 2.0, 0, 0.1),
            new CooldownStrategyConfig('app.cooldown', 5, 1000, 2.0, 60000, 0.1),
        )], null, null, ['messenger.bus.default' => new BusConfig([], false)]), $config);
    }

    #[DataProvider('provideInvalidMessengerConfigs')]
    public function testInvalidMessengerConfigsFailLikeInTheHandWrittenTree(array $configs)
    {
        $message = $this->getExceptionMessage(static fn () => (new Processor())->process(self::createMessengerTree(), $configs));

        // the rules spanning several members are checked by the constructor, once the configuration is processed
        $configClass = new ConfigClass(MessengerConfig::class);
        $derivedMessage = $this->getExceptionMessage(static fn () => $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('messenger')->buildTree(), $configs), 'messenger'));

        $this->assertStringEndsWith($message, $derivedMessage);
    }

    public static function provideInvalidMessengerConfigs(): iterable
    {
        yield 'service with options' => [[['transports' => ['async' => ['dsn' => 'sync://', 'retry_strategy' => ['service' => 'app.retry', 'max_retries' => 1]]]]]];
        yield 'cooldown service with options' => [[['transports' => ['async' => ['dsn' => 'sync://', 'cooldown_strategy' => ['service' => 'app.cooldown', 'delay' => 1]]]]]];
        yield 'no default bus' => [[['buses' => ['a' => [], 'b' => []]]]];
        yield 'unknown default bus' => [[['default_bus' => 'c', 'buses' => ['a' => [], 'b' => []]]]];
        yield 'bound' => [[['transports' => ['async' => ['dsn' => 'sync://', 'retry_strategy' => ['jitter' => 2]]]]]];
    }

    public function testNormalizationHookReceivesTheValuesItsParameterAccepts()
    {
        $configClass = new ConfigClass(HooksConfig::class);
        $tree = $configClass->createTreeBuilder('acme')->buildTree();

        $this->assertEquals(new HooksConfig([15, 2], [], 0, ['locale' => 'en']), $configClass->hydrate((new Processor())->process($tree, [['signals' => ['SIGTERM', 2]]]), 'acme'));
        $this->assertEquals(new HooksConfig([15], [], 0, ['locale' => 'en']), $configClass->hydrate((new Processor())->process($tree, [['signals' => 'SIGTERM']]), 'acme'));
        $this->assertEquals(new HooksConfig([], [], 7, ['locale' => 'en']), $configClass->hydrate((new Processor())->process($tree, [['level' => 'debug']]), 'acme'));
        $this->assertEquals(new HooksConfig([], [], 3, ['locale' => 'en']), $configClass->hydrate((new Processor())->process($tree, [['level' => 3]]), 'acme'));
    }

    public function testNormalizationHookDeclaresTheTypesItAccepts()
    {
        $children = (new ConfigClass(HooksConfig::class))->createTreeBuilder('acme')->buildTree()->getChildren();

        $this->assertSame(['array', 'string'], $children['signals']->getNormalizedTypes());
    }

    public function testConfigurationHookCompletesTheDerivedNode()
    {
        $configClass = new ConfigClass(HooksConfig::class);
        $config = (new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), [['hosts' => ['a', 'b']], ['hosts' => ['c']]]);

        $this->assertSame(['c'], $config['hosts']);
    }

    public function testDefinitionHookReplacesTheDerivedNode()
    {
        $configClass = new ConfigClass(HooksConfig::class);
        $tree = $configClass->createTreeBuilder('acme')->buildTree();

        $this->assertSame(['locale' => 'en'], (new Processor())->process($tree, [[]])['context']);
        $this->assertSame(['any' => ['thing']], (new Processor())->process($tree, [['context' => ['any' => ['thing']]]])['context']);
        $this->assertSame('Any value.', $tree->getChildren()['context']->getInfo());

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid type for path "acme.context". Expected "array<string, mixed>", but got "string".');

        $configClass->hydrate((new Processor())->process($tree, [['context' => 'en']]), 'acme');
    }

    public function testHooksMustBeStatic()
    {
        $config = new class('') {
            public function __construct(
                #[Node(configure: 'configure')]
                public readonly string $name,
            ) {
            }

            public function configure(): void
            {
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must be static, as it runs before the class has any instance.');

        (new ConfigClass($config::class))->createTreeBuilder('acme');
    }

    public function testDefinitionHookMustReturnANodeNamedAfterTheMember()
    {
        $config = new class('') {
            public function __construct(
                #[Node(definition: 'define')]
                public readonly string $name,
            ) {
            }

            public static function define(): ArrayNodeDefinition
            {
                return new ArrayNodeDefinition('other');
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must return a node definition named "name"');

        (new ConfigClass($config::class))->createTreeBuilder('acme');
    }

    public function testClassAttributeCannotDescribeAMember()
    {
        $config = new #[Node(singular: 'item')] class('') {
            public function __construct(
                public readonly string $name,
            ) {
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "singular" option of the #[Node] attribute of the class');

        (new ConfigClass($config::class))->createTreeBuilder('acme');
    }

    public function testClassAttributeCannotDescribeTheTypeOfAMember()
    {
        $config = new #[Node(typeKey: 'type')] class('') {
            public function __construct(
                public readonly string $name,
            ) {
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "typeKey" option of the #[Node] attribute of the class');

        (new ConfigClass($config::class))->createTreeBuilder('acme');
    }

    #[RequiresPhp('>= 8.5.0')]
    public function testHooksCanBeClosures()
    {
        $config = eval(<<<'PHP'
            return new class {
                public function __construct(
                    #[\Symfony\Component\Config\Definition\Attribute\Node(normalize: static function (string $dsn): array { return ['dsn' => $dsn]; })]
                    public readonly array $transport = [],
                ) {
                }
            };
            PHP);

        $configClass = new ConfigClass($config::class);
        $config = $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), [['transport' => 'sync://']]), 'acme');

        $this->assertSame(['dsn' => 'sync://'], $config->transport);
    }

    /**
     * @param class-string $class
     */
    private static function deriveTree(string $class, string $name): NodeInterface
    {
        return (new ConfigClass($class))->createTreeBuilder($name)->buildTree();
    }

    private function getExceptionMessage(\Closure $closure): string
    {
        try {
            $closure();
        } catch (\Exception $e) {
            return $e->getMessage();
        }

        $this->fail('An exception was expected.');
    }

    /**
     * The tree of LockBundle::configure().
     */
    private static function createLockTree(): ArrayNode
    {
        $treeBuilder = new TreeBuilder('lock');
        $treeBuilder->getRootNode()
            ->normalizeKeys(false)
            ->acceptAndWrap(['string', 'array'], 'resources')
            ->canBeDisabled()
            ->children()
                ->arrayNode('resources', 'resource')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->info('Defaults to a "default" resource using the semaphore store when it is supported, the flock store otherwise.')
                    ->acceptAndWrap(['string'], 'default')
                    ->beforeNormalization()
                        ->ifArray()
                        ->then(static function ($v) {
                            if (!array_is_list($v)) {
                                return isset($v['service_id']) ? ['default' => $v] : $v;
                            }

                            $resources = [];
                            foreach ($v as $resource) {
                                [$name, $store] = \is_array($resource) && isset($resource['name'])
                                    ? [$resource['name'], $resource['value']]
                                    : ['default', $resource]
                                ;
                                $resources[] = [$name => \is_array($store) && !array_is_list($store) ? [$store] : $store];
                            }

                            return array_merge_recursive([], ...$resources);
                        })
                    ->end()
                    ->prototype('array')
                        ->info('Each store is a DSN, a store keyword, the id of a service holding a connection, or an array with a "service_id" key and an "advisory" key.')
                        ->performNoDeepMerging()
                        ->acceptAndWrap(['string'])
                        ->beforeNormalization()->ifNull()->then(static fn () => ['null'])->end()
                        ->beforeNormalization()
                            ->ifTrue(static fn ($v) => \is_array($v) && (isset($v['service_id']) || isset($v['advisory'])))
                            ->then(static fn ($v) => [$v])
                        ->end()
                        ->variablePrototype()
                            ->beforeNormalization()
                                ->ifArray()
                                ->then(static fn ($v) => ['service_id' => $v['service_id'] ?? null, 'advisory' => $v['advisory'] ?? false] + $v)
                            ->end()
                            ->validate()
                                ->ifTrue(static fn ($v) => \is_array($v) && (2 !== \count($v) || !\is_string($v['service_id']) || !\is_bool($v['advisory'])))
                                ->thenInvalid('A lock store must be a string or an array with a "service_id" string and an optional "advisory" boolean, got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $treeBuilder->buildTree();
    }

    /**
     * The transports and the buses of MessengerBundle::configure().
     */
    private static function createMessengerTree(): ArrayNode
    {
        $treeBuilder = new TreeBuilder('messenger');
        $treeBuilder->getRootNode()
            ->validate()
                ->ifTrue(static fn ($v) => isset($v['buses']) && \count($v['buses']) > 1 && null === $v['default_bus'])
                ->thenInvalid('You must specify the "default_bus" if you define more than one bus.')
            ->end()
            ->validate()
                ->ifTrue(static fn ($v) => isset($v['buses']) && null !== $v['default_bus'] && !isset($v['buses'][$v['default_bus']]))
                ->then(static fn ($v) => throw new InvalidConfigurationException(\sprintf('The specified default bus "%s" is not configured. Available buses are "%s".', $v['default_bus'], implode('", "', array_keys($v['buses'])))))
            ->end()
            ->children()
                ->arrayNode('transports', 'transport')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->acceptAndWrap(['string'], 'dsn')
                        ->children()
                            ->scalarNode('dsn')->end()
                            ->scalarNode('serializer')->resolvesAtCompileTime()->defaultNull()->info('Service id of a custom serializer to use.')->end()
                            ->arrayNode('options', 'option')
                                ->useAttributeAsKey('key')
                                ->normalizeKeys(false)
                                ->defaultValue([])
                                ->prototype('variable')
                                ->end()
                            ->end()
                            ->scalarNode('failure_transport')
                                ->resolvesAtCompileTime()
                                ->defaultNull()
                                ->info('Transport name to send failed messages to (after all retries have failed).')
                            ->end()
                            ->arrayNode('retry_strategy')
                                ->addDefaultsIfNotSet()
                                ->acceptAndWrap(['string'], 'service')
                                ->beforeNormalization()
                                    ->ifArray()
                                    ->then(static function ($v) {
                                        if (isset($v['service']) && (isset($v['max_retries']) || isset($v['delay']) || isset($v['multiplier']) || isset($v['max_delay']))) {
                                            throw new \InvalidArgumentException('The "service" cannot be used along with the other "retry_strategy" options.');
                                        }

                                        return $v;
                                    })
                                ->end()
                                ->children()
                                    ->scalarNode('service')->resolvesAtCompileTime()->defaultNull()->info('Service id to override the retry strategy entirely.')->end()
                                    ->integerNode('max_retries')->defaultValue(3)->min(0)->end()
                                    ->integerNode('delay')->defaultValue(1000)->min(0)->info('Time in ms to delay (or the initial value when multiplier is used).')->end()
                                    ->floatNode('multiplier')->defaultValue(2)->min(1)->info('If greater than 1, delay will grow exponentially for each retry: this delay = (delay * (multiple ^ retries)).')->end()
                                    ->integerNode('max_delay')->defaultValue(0)->min(0)->info('Max time in ms that a retry should ever be delayed (0 = infinite).')->end()
                                    ->floatNode('jitter')->defaultValue(0.1)->min(0)->max(1)->info('Randomness to apply to the delay (between 0 and 1).')->end()
                                ->end()
                            ->end()
                            ->arrayNode('cooldown_strategy')
                                ->info('Stops consuming this transport for a while after its messages fail. With the default strategy, each worker counts its own failures.')
                                ->acceptAndWrap(['string'], 'service')
                                ->canBeEnabled()
                                ->beforeNormalization()
                                    ->ifArray()
                                    ->then(static function ($v) {
                                        if (isset($v['service']) && (isset($v['failure_threshold']) || isset($v['delay']) || isset($v['multiplier']) || isset($v['max_delay']) || isset($v['jitter']))) {
                                            throw new \InvalidArgumentException('The "service" cannot be used along with the other "cooldown_strategy" options.');
                                        }

                                        return $v;
                                    })
                                ->end()
                                ->children()
                                    ->scalarNode('service')->resolvesAtCompileTime()->defaultNull()->info('Service id to override the cooldown strategy entirely.')->end()
                                    ->integerNode('failure_threshold')->defaultValue(5)->min(1)->info('Number of failures in a row that start a cooldown.')->end()
                                    ->integerNode('delay')->defaultValue(1000)->min(0)->info('Duration in ms of the first cooldown (or the initial value when multiplier is used).')->end()
                                    ->floatNode('multiplier')->defaultValue(2)->min(1)->info('If greater than 1, the cooldown will grow exponentially for each further failure in a row: this delay = (delay * (multiplier ^ (failures - failure_threshold))).')->end()
                                    ->integerNode('max_delay')->defaultValue(60000)->min(0)->info('Max duration in ms of a cooldown (0 = infinite).')->end()
                                    ->floatNode('jitter')->defaultValue(0.1)->min(0)->max(1)->info('Randomness to apply to the duration (between 0 and 1).')->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('failure_transport')
                    ->resolvesAtCompileTime()
                    ->defaultNull()
                    ->info('Transport name to send failed messages to (after all retries have failed).')
                ->end()
                ->scalarNode('default_bus')->resolvesAtCompileTime()->defaultNull()->end()
                ->arrayNode('buses', 'bus')
                    ->defaultValue(['messenger.bus.default' => ['messages' => [], 'unwrap_exceptions' => false]])
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->arrayNode('messages', 'message')
                                ->resolvesAtCompileTime()
                                ->info('The classes or interfaces of the messages the application can dispatch on this bus, any message when empty.')
                                ->acceptAndWrap(['string'])
                                ->scalarPrototype()->end()
                            ->end()
                            ->booleanNode('unwrap_exceptions')
                                ->resolvesAtCompileTime()
                                ->info('Whether the application gets the exception of the failing handler instead of a HandlerFailedException when it dispatches a message.')
                                ->defaultFalse()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $treeBuilder->buildTree();
    }
}
