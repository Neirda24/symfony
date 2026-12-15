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
use Symfony\Component\Config\Definition\Dumper\YamlReferenceDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\CacheConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\LoggerConfig;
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

        $this->assertEquals(new CacheConfig('cache.app', 3600), $this->process([['debug' => false]])->form);
        $this->assertNull($this->process([['debug' => false, 'form' => false]])->form);

        // toArray() states the section whatever the hook says
        $this->assertSame(['enabled' => false], $configClass->toArray(new TreeDefaultsConfig(false, null, []))['form']);
        $this->assertSame(['enabled' => true, 'pool' => 'cache.app', 'ttl' => 3600], $configClass->toArray(new TreeDefaultsConfig(false, new CacheConfig('cache.app', 3600), []))['form']);

        TreeDefaultsConfig::$formInstalled = false;

        $this->assertNull($this->process([['debug' => false]])->form);
        $this->assertEquals(new CacheConfig('cache.app', 3600), $this->process([['debug' => false, 'form' => true]])->form);
    }

    public function testDeepMergingCanBeTurnedOff()
    {
        $this->assertSame(['b.example.com'], $this->process([['debug' => true, 'hosts' => ['a.example.com']], ['hosts' => ['b.example.com']]])->hosts);
    }

    #[DataProvider('provideMembersWithAPhpDefault')]
    public function testAPhpDefaultIsRejected(object $config, string $member, string $hint)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The member "%s::$%s" has a PHP default, which an object cannot tell from a written value: %s', $config::class, $member, $hint));

        (new ConfigClass($config::class))->createTreeBuilder('acme');
    }

    public static function provideMembersWithAPhpDefault(): iterable
    {
        $leaf = 'declare it with #[Node(default: ...)].';

        yield 'leaf' => [new class {
            public function __construct(
                public readonly int $timeout = 30,
            ) {
            }
        }, 'timeout', $leaf];
        yield 'null' => [new class {
            public function __construct(
                public readonly ?string $dsn = null,
            ) {
            }
        }, 'dsn', $leaf];
        yield 'array that is not empty' => [new class {
            public function __construct(
                public readonly array $hosts = ['localhost'],
            ) {
            }
        }, 'hosts', $leaf];
        yield 'empty array that does not merge deeply' => [new class {
            public function __construct(
                #[Node(deepMerging: false)]
                public readonly array $hosts = [],
            ) {
            }
        }, 'hosts', $leaf];
        yield 'property' => [new class {
            public int $timeout = 30;
        }, 'timeout', $leaf];
        yield 'section' => [new class {
            public function __construct(
                public readonly CacheConfig $cache = new CacheConfig('cache.app', 60),
            ) {
            }
        }, 'cache', 'a section takes the defaults of its class, over which #[Node(default: [...])] sets the ones of the member.'];
        yield 'nullable section' => [new class {
            public function __construct(
                public readonly ?CacheConfig $cache = null,
            ) {
            }
        }, 'cache', 'a nullable section is disabled by default, which #[Node(enabledByDefault: true)] changes, and takes the defaults of its class, over which #[Node(default: [...])] sets the ones of the member.'];
    }

    public function testAnEmptyArrayIsTheDefaultACollectionThatMergesDeeplyCanDeclareInPhp()
    {
        $config = new class {
            /**
             * @param list<string>          $hosts
             * @param array<string, string> $headers
             */
            public function __construct(
                public readonly array $hosts = [],
                public readonly array $headers = [],
            ) {
            }
        };

        $this->assertEquals($config, self::processClass($config::class, [[]]));
        // an empty list merges into the configuration of another file, which it leaves as it is
        $this->assertSame(['a.example.com'], self::processClass($config::class, [['hosts' => ['a.example.com']], (new ConfigClass($config::class))->toArray($config)])->hosts);
    }

    public function testANullableLeafDefaultsToNull()
    {
        $config = new class(null, null) {
            public function __construct(
                public readonly ?string $dsn,
                public readonly mixed $context,
            ) {
            }
        };

        $this->assertEquals($config, self::processClass($config::class, [[]]));
    }

    public function testANullableSectionIsDisabledByDefault()
    {
        $config = new class(null, null) {
            public function __construct(
                public readonly ?CacheConfig $cache,
                #[Node(enabledByDefault: true)]
                public readonly ?CacheConfig $pool,
            ) {
            }
        };

        $processed = self::processClass($config::class, [[]]);

        $this->assertNull($processed->cache);
        $this->assertEquals(new CacheConfig('cache.app', 3600), $processed->pool);
        $this->assertEquals(new CacheConfig('cache.app', 3600), self::processClass($config::class, [['cache' => true]])->cache);
    }

    public function testTheDefaultOfASectionSetsTheDefaultsOfItsMembersOverTheOnesOfItsClass()
    {
        $config = new class(new CacheConfig('cache.app', 60), null) {
            public function __construct(
                #[Node(default: ['ttl' => 60])]
                public readonly CacheConfig $cache,
                #[Node(default: ['level' => 'debug'])]
                public readonly ?LoggerConfig $logger,
            ) {
            }
        };

        $this->assertEquals($config, self::processClass($config::class, [[]]));

        $processed = self::processClass($config::class, [['cache' => ['pool' => 'cache.redis'], 'logger' => ['channel' => 'app']]]);

        $this->assertEquals(new CacheConfig('cache.redis', 60), $processed->cache);
        $this->assertEquals(new LoggerConfig('app', 'debug'), $processed->logger);
    }

    public function testTheDefaultOfASectionMustBeAnArray()
    {
        $config = new class(new CacheConfig('cache.app', 60)) {
            public function __construct(
                #[Node(default: 'cache.app')]
                public readonly CacheConfig $cache,
            ) {
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The default of the section "%s::$cache" must be an array of the defaults of its members, "string" given.', $config::class));

        (new ConfigClass($config::class))->createTreeBuilder('acme');
    }

    public function testTheDefaultOfASectionMustSetMembersOfItsClass()
    {
        $config = new class(new CacheConfig('cache.app', 60)) {
            public function __construct(
                #[Node(default: ['size' => 60])]
                public readonly CacheConfig $cache,
            ) {
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The default of the section "%s::$cache" sets "size", which is no key of "%s": "pool", "ttl".', $config::class, CacheConfig::class));

        (new ConfigClass($config::class))->createTreeBuilder('acme');
    }

    private function process(array $configs): TreeDefaultsConfig
    {
        return self::processClass(TreeDefaultsConfig::class, $configs);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function processClass(string $class, array $configs): object
    {
        $configClass = new ConfigClass($class);

        return $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), $configs), 'acme');
    }
}
