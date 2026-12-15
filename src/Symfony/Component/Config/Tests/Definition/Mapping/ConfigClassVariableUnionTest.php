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
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Dumper\YamlReferenceDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Mapping\ConfigClassDumper;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\RetryStrategyConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger\TransportConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\PhpErrorsConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\ScalarOrClassConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\TransportsConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\VariableUnionConfig;

class ConfigClassVariableUnionTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseNode::resetPlaceholders();
    }

    public function testAUnionOfScalarsAndArraysGivesTheVariableNodeItReplaces()
    {
        $dumper = new YamlReferenceDumper();

        $this->assertSame($dumper->dumpNode(self::createHandWrittenTree()), $dumper->dumpNode(self::createTree(PhpErrorsConfig::class)));
    }

    #[DataProvider('provideLogValues')]
    public function testTheMemberHoldsWhatTheConfigurationStates(array $configs, mixed $expected)
    {
        $processed = (new Processor())->process(self::createTree(PhpErrorsConfig::class), $configs);

        $this->assertSame((new Processor())->process(self::createHandWrittenTree(), $configs), $processed);
        $this->assertSame($expected, (new ConfigClass(PhpErrorsConfig::class))->hydrate($processed, 'acme')->log);
    }

    public static function provideLogValues(): iterable
    {
        yield 'default' => [[[]], true];
        yield 'true' => [[['log' => true]], true];
        yield 'zero' => [[['log' => 0]], 0];
        yield 'bit field' => [[['log' => 8191]], 8191];
        yield 'map' => [[['log' => ['x' => 'y']]], ['x' => 'y']];
        yield 'null' => [[['log' => null]], null];
        yield 'a later file replaces the whole array' => [[['log' => [8 => 'info', 2 => 'error']], ['log' => [8 => 'debug']]], [8 => 'debug']];
        yield 'a later file replaces an array with a scalar' => [[['log' => [8 => 'info']], ['log' => false]], false];
    }

    public function testValuesOutsideTheUnionAreRefused()
    {
        $messages = [];
        foreach ([self::createHandWrittenTree(), self::createTree(PhpErrorsConfig::class)] as $tree) {
            try {
                (new Processor())->process($tree, [['log' => 'all']]);
            } catch (InvalidConfigurationException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame([
            'Invalid configuration for path "acme.log": The "php_errors.log" parameter should be either an integer, a boolean, or an array',
            'Invalid configuration for path "acme.log": Expected "array|bool|int|null", but got "string".',
        ], $messages);
    }

    #[DataProvider('provideInvalidRefinedValues')]
    public function testThePhpDocTypeChecksTheItems(array $config, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        (new Processor())->process(self::createTree(VariableUnionConfig::class), [$config]);
    }

    public static function provideInvalidRefinedValues(): iterable
    {
        yield 'string key' => [['log' => ['x' => 'y']], 'Invalid configuration for path "acme.log": Expected "array<int, string>|bool|int|null", but got "array".'];
        yield 'nested array' => [['log' => [8 => ['info']]], 'Invalid configuration for path "acme.log": Expected "string" at "[8]", but got "array".'];
        yield 'item of a map' => [['elements' => ['a' => 1]], 'Invalid configuration for path "acme.elements.a": Expected "list<string>|string", but got "int".'];
        yield 'shape in a list' => [['stores' => [['service_id' => 1]]], 'Invalid configuration for path "acme.stores.0": Expected "string" at "[service_id]", but got "int".'];
        yield 'missing key of a shape' => [['stores' => [['advisory' => true]]], 'Invalid configuration for path "acme.stores.0": Expected "string" at "[service_id]", but got nothing.'];
    }

    public function testItemsOfACollectionCanBeAUnionOfScalarsAndArrays()
    {
        $configClass = new ConfigClass(VariableUnionConfig::class);
        $config = $configClass->hydrate((new Processor())->process(self::createTree(VariableUnionConfig::class), [[
            'log' => [8 => 'info'],
            'elements' => ['i' => '*', 'a' => ['title', 'href']],
            'stores' => ['flock', ['service_id' => 'app.redis']],
        ]]), 'acme');

        $this->assertEquals(new VariableUnionConfig([8 => 'info'], ['i' => '*', 'a' => ['title', 'href']], ['flock', ['service_id' => 'app.redis']]), $config);
    }

    public function testEnvVarsAreLetThrough()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $processed = (new Processor())->process(self::createTree(VariableUnionConfig::class), [['log' => 'env_123_LOG']]);
        $config = (new ConfigClass(VariableUnionConfig::class))->hydrate($processed, 'acme');

        $this->assertSame('env_123_LOG', $processed['log']);
        $this->assertFalse((new \ReflectionProperty($config, 'log'))->isInitialized($config));
        $this->assertSame('env_123_LOG', (new ConfigClass(VariableUnionConfig::class))->map($processed, static fn (string $class, array $values) => (object) $values, 'acme')->log);

        BaseNode::setPlaceholderResolver(static fn (mixed $value) => 'env_123_LOG' === $value ? 8191 : $value);

        $this->assertSame(8191, (new Processor())->process(self::createTree(PhpErrorsConfig::class), [['log' => 'env_123_LOG']])['log']);
    }

    public function testTheWithMethodTypesTheUnion()
    {
        $this->assertStringContainsString('        array|bool|int|ParamConfigurator|null|NotSet $log = NotSet::Value,', ConfigClassDumper::dumpWithMethod(PhpErrorsConfig::class));
        $this->assertStringNotContainsString('@param', ConfigClassDumper::dumpWithMethod(PhpErrorsConfig::class));

        $code = ConfigClassDumper::dumpWithMethod(VariableUnionConfig::class);
        $this->assertStringContainsString('     * @param array<int, string>|bool|int|ParamConfigurator|null|NotSet $log', $code);
        $this->assertStringContainsString('     * @param array<string, list<string>|string>|NotSet $elements', $code);
        $this->assertStringContainsString("     * @param list<array{'advisory'?: bool, 'service_id': string}|string>|NotSet \$stores", $code);
    }

    public function testAScalarShortcutOfAClassIsDeclaredOnTheClass()
    {
        $tree = self::createTree(TransportsConfig::class);
        $configClass = new ConfigClass(TransportsConfig::class);

        $this->assertEquals(
            new TransportsConfig(self::createTransport('redis://a'), self::createTransport('doctrine://b'), [self::createTransport('amqp://c')], new CacheConfig('cache.app', 60)),
            $configClass->hydrate((new Processor())->process($tree, [['transport' => 'redis://a', 'failure' => 'doctrine://b', 'fallbacks' => 'amqp://c', 'cache' => 60]]), 'acme'),
        );
        $this->assertEquals(
            new TransportsConfig(self::createTransport('redis://a', ['x' => 1]), null, [self::createTransport('amqp://c'), self::createTransport('amqp://d')], new CacheConfig('cache.app', 3600)),
            $configClass->hydrate((new Processor())->process($tree, [['transport' => ['dsn' => 'redis://a', 'options' => ['x' => 1]], 'fallbacks' => ['amqp://c', ['dsn' => 'amqp://d']]]]), 'acme'),
        );
        $this->assertStringContainsString('        TransportConfig|Partial|array|string|ParamConfigurator|NotSet $transport = NotSet::Value,', ConfigClassDumper::dumpWithMethod(TransportsConfig::class));
    }

    public function testAUnionOfAScalarAndAClassPointsToTheShortcutOfTheClass()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The type "Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig|string" of "Symfony\Component\Config\Tests\Fixtures\Mapping\ScalarOrClassConfig::$cache" cannot be mapped to a configuration node. Type the member with the class alone, and let the class accept the scalar with #[Node(acceptAndWrap: [...], wrapKey: ...)].');

        self::createTree(ScalarOrClassConfig::class);
    }

    /**
     * @param class-string $class
     */
    private static function createTransport(string $dsn, array $options = []): TransportConfig
    {
        return new TransportConfig($dsn, null, $options, null, new RetryStrategyConfig(null, 3, 1000, 2.0, 0, 0.1), null);
    }

    private static function createTree(string $class): NodeInterface
    {
        return (new ConfigClass($class))->createTreeBuilder('acme')->buildTree();
    }

    /**
     * The "php_errors" section of FrameworkBundle.
     */
    private static function createHandWrittenTree(): NodeInterface
    {
        $treeBuilder = new TreeBuilder('acme');
        $treeBuilder->getRootNode()
            ->children()
                ->variableNode('log')
                    ->resolvesAtCompileTime()
                    ->info('Use the application logger instead of the PHP logger for logging PHP errors.')
                    ->example('"true" to use the default configuration: log all errors. "false" to disable. An integer bit field of E_* constants, or an array mapping E_* constants to log levels.')
                    ->defaultTrue()
                    ->validate()
                        ->ifTrue(static fn ($v) => !(null === $v || \is_int($v) || \is_bool($v) || \is_array($v)))
                        ->thenInvalid('The "php_errors.log" parameter should be either an integer, a boolean, or an array')
                    ->end()
                ->end()
                ->booleanNode('throw')
                    ->resolvesAtCompileTime()
                    ->info('Throw PHP errors as \ErrorException instances. Enabled by default when debug is enabled.')
                    ->defaultNull()
                ->end()
            ->end();

        return $treeBuilder->buildTree();
    }
}
