<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Extension\AbstractExtension;
use Symfony\Component\DependencyInjection\Extension\TypedConfigExtensionInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\LeafConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\Protocol;

/**
 * What one leaf of the config service holds when an env var gives it.
 */
class TypedConfigEnvLeafTest extends TestCase
{
    public static function provideCompileErrors(): iterable
    {
        yield 'plain env in a bool' => [['flag' => '%env(FLAG)%'], [], InvalidTypeException::class, 'Invalid type for path "leaf.flag". Expected "bool", but got "string".'];
        yield 'plain env in an int' => [['timeout' => '%env(N)%'], [], InvalidTypeException::class, 'Invalid type for path "leaf.timeout". Expected "int", but got "string".'];
        yield 'plain env in an enum without a default' => [['protocol' => '%env(PROTOCOL)%'], [], InvalidConfigurationException::class, 'The value "" is not allowed for path "leaf.protocol".'];
    }

    #[DataProvider('provideCompileErrors')]
    public function testThePlaceholderPassRejectsAPlainEnvVarThatTheNodeCannotHold(array $config, array $parameters, string $exception, string $message)
    {
        $container = $this->createContainer($config, $parameters);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $container->compile();
    }

    public static function provideRuntimeErrors(): iterable
    {
        yield 'int below its minimum' => [['timeout' => '%env(int:T)%'], ['T' => '0'], [], 'The value 0 is too small for path "leaf.timeout". Should be greater than or equal to 1'];
        yield 'string starting with an env var in an int' => [['timeout' => '%env(HOST)%:8080'], ['HOST' => 'localhost'], [], 'Invalid type for path "leaf.timeout". Expected "int", but got "localhost:8080".'];
        yield 'value outside a literal union' => [['region' => '%env(REGION)%'], ['REGION' => 'mars'], ['env(REGION)' => 'eu'], 'The value "mars" is not allowed for path "leaf.region". Permissible values: "eu", "us".'];
        yield 'empty non-empty string' => [['name' => '%env(NAME)%'], ['NAME' => ''], [], 'The path "leaf.name" cannot contain an empty value, but got "".'];
        yield 'value outside an enum' => [['protocol' => '%env(PROTOCOL)%'], ['PROTOCOL' => 'ftp'], ['env(PROTOCOL)' => 'https'], 'The value "ftp" is not allowed for path "leaf.protocol". Permissible values: "http", "https" (cases of the "'.Protocol::class.'" enum).'];
    }

    #[DataProvider('provideRuntimeErrors')]
    public function testTheContainerReplaysTheConstraintsOfTheLeaf(array $config, array $env, array $parameters, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->getLeaf($config, $env, $parameters);
    }

    public function testTheContainerConvertsTheEnvVarToTheTypeOfTheMember()
    {
        $leaf = $this->getLeaf([
            'flag' => '%env(FLAG)%%env(SUFFIX)%',
            'protocol' => '%env(PROTOCOL)%',
            'interval' => '%env(INTERVAL)%',
        ], ['FLAG' => 'false', 'SUFFIX' => '', 'PROTOCOL' => 'http', 'INTERVAL' => '2 minutes'], ['env(PROTOCOL)' => 'https']);

        self::assertFalse($leaf->flag);
        self::assertSame(Protocol::Http, $leaf->protocol);
        self::assertSame(2, $leaf->interval->i);
    }

    public function testTheEnumProcessorStillWorks()
    {
        self::assertSame(Protocol::Http, $this->getLeaf(['protocol' => '%env(enum:'.Protocol::class.':PROTOCOL)%'], ['PROTOCOL' => 'http'])->protocol);
    }

    public function testTheDumpedContainerCallsOnlyTheLeafHelper()
    {
        $container = $this->createContainer(['flag' => '%env(bool:FLAG)%', 'timeout' => '%env(int:T)%', 'protocol' => '%env(PROTOCOL)%', 'interval' => '%env(INTERVAL)%', 'name' => '%env(NAME)%'], ['env(PROTOCOL)' => 'https']);
        $container->compile();
        $code = (new PhpDumper($container))->dump(['class' => 'TypedConfigEnvLeafTest_Dumped']);

        self::assertStringContainsString(<<<'PHP'
            new \Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\LeafConfig(\Symfony\Component\Config\Definition\Mapping\ConfigLeaf::bool($container->getEnv('bool:FLAG'), 'leaf.flag'), \Symfony\Component\Config\Definition\Mapping\ConfigLeaf::int($container->getEnv('int:T'), 'leaf.timeout', 1, 120), \Symfony\Component\Config\Definition\Mapping\ConfigLeaf::enum($container->getEnv('PROTOCOL'), 'leaf.protocol', 'Symfony\\Component\\DependencyInjection\\Tests\\Fixtures\\TypedConfig\\Protocol'), \Symfony\Component\Config\Definition\Mapping\ConfigLeaf::interval($container->getEnv('INTERVAL')), 'eu', \Symfony\Component\Config\Definition\Mapping\ConfigLeaf::string($container->getEnv('NAME'), 'leaf.name', true));
            PHP, $code);
        self::assertDoesNotMatchRegularExpression('/ConfigClass|TypeInfo|PhpDocParser/', $code);
    }

    private function createContainer(array $config, array $parameters = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach ($parameters as $name => $value) {
            $container->setParameter($name, $value);
        }
        $container->registerExtension($extension = new LeafExtension());
        $container->loadFromExtension($extension->getAlias(), $config);
        $container->setAlias('leaf', LeafConfig::class)->setPublic(true);

        return $container;
    }

    private function getLeaf(array $config, array $env, array $parameters = []): LeafConfig
    {
        $container = $this->createContainer($config, $parameters);
        $container->compile();

        $class = 'TypedConfigEnvLeafTest_'.md5($this->name().serialize($config));
        eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));

        $_ENV += $env;
        try {
            return (new $class())->get('leaf');
        } finally {
            foreach ($env as $name => $value) {
                unset($_ENV[$name]);
            }
        }
    }
}

final class LeafExtension extends AbstractExtension implements TypedConfigExtensionInterface
{
    public function loadConfig(LeafConfig $config): void
    {
    }

    public function getAlias(): string
    {
        return 'leaf';
    }
}
