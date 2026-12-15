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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Exception\InvalidTypeException;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Extension\AbstractExtension;
use Symfony\Component\DependencyInjection\Extension\ConfigClassExtension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\TypedConfigExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\LimitsConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\ThrottleConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig\WindowConfig;

use function Symfony\Component\DependencyInjection\Loader\Configurator\config_value;

/**
 * What a bundle does with the members of its configuration object when env vars give them.
 */
class TypedConfigEnvVarsTest extends TestCase
{
    public function testBranchingOnAMemberThatAnEnvVarGivesFailsTheBuild()
    {
        $container = $this->createContainer(new LimitsExtension(static function (LimitsConfig $config, ContainerConfigurator $container): void {
            if ($config->enabled) {
                $container->services()->set('limiter', \stdClass::class);
            }
        }), ['enabled' => '%env(bool:LIMITS_ENABLED)%']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The value of "limits.enabled" is an env var, which the member "'.LimitsConfig::class.'::$enabled" of type "bool" cannot hold while the container is compiled, so the member stays uninitialized until the container runs.');

        $container->compile();
    }

    public function testReadingAnIntThatAnEnvVarGivesToPassItToAServiceFailsTheBuild()
    {
        $container = $this->createContainer(new LimitsExtension(static function (LimitsConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('client', TimeoutClient::class)->public()->args([$config->timeout]);
        }), ['timeout' => '%env(int:LIMITS_TIMEOUT)%']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/^The value of "limits\.timeout" is an env var.* To pass the value to a service, use the config_value\(\) function instead of reading the property\.$/');

        $container->compile();
    }

    public function testConfigValuePassesAnIntThatAnEnvVarGivesWithItsType()
    {
        $container = $this->createContainer(new LimitsExtension(static function (LimitsConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('client', TimeoutClient::class)->public()->args([config_value($config, 'timeout')]);
        }), ['timeout' => '%env(int:LIMITS_TIMEOUT)%']);
        $container->compile();

        self::assertSame(42, $this->getFromDumpedContainer($container, 'client', ['LIMITS_TIMEOUT' => '42'])->timeout);
    }

    public function testConfigValuePassesAKnownValueAsIs()
    {
        $container = $this->createContainer(new LimitsExtension(static function (LimitsConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('client', TimeoutClient::class)->public()->args([config_value($config, 'timeout')]);
        }), ['timeout' => 12, 'max' => '%env(int:LIMITS_MAX)%']);
        $container->compile();

        self::assertSame(12, $container->getDefinition('client')->getArgument(0));
    }

    public function testConfigValuePassesAStringThatHoldsAnEnvVarThroughTheClass()
    {
        $container = $this->createContainer(new WindowExtension(static function (WindowConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('label', \ArrayObject::class)->public()->args([[$config->name, config_value($config, 'name')]]);
        }), ['name' => 'window-%env(WINDOW_NAME)%']);
        $container->compile();

        self::assertSame(['window-eu', 'window-eu'], $this->getFromDumpedContainer($container, 'label', ['WINDOW_NAME' => 'eu'])->getArrayCopy());
    }

    public function testConfigValueRejectsAnUnknownProperty()
    {
        $container = $this->createContainer(new WindowExtension(static function (WindowConfig $config): void {
            config_value($config, 'seconds');
        }), []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The configuration object "'.WindowConfig::class.'" has no "$seconds" property.');

        $container->compile();
    }

    public function testTheConfigServiceHoldsTheValuesOfEnvVarsWithTheirTypes()
    {
        $container = $this->createContainer(new LimitsExtension(), ['timeout' => '%env(int:LIMITS_TIMEOUT)%', 'max' => '%env(int:LIMITS_MAX)%']);
        $container->setAlias('limits', LimitsConfig::class)->setPublic(true);
        $container->compile();

        $limits = $this->getFromDumpedContainer($container, 'limits', ['LIMITS_TIMEOUT' => '5', 'LIMITS_MAX' => '20']);

        self::assertSame(5, $limits->timeout);
        self::assertSame(20, $limits->max);
    }

    public function testARuleBetweenKnownMembersFailsTheBuild()
    {
        $container = $this->createContainer(new LimitsExtension(), ['min' => 5, 'max' => 1]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "limits": The minimum 5 exceeds the maximum 1.');

        $container->compile();
    }

    public function testARuleBetweenKnownMembersFailsTheBuildWhenAnotherMemberComesFromAnEnvVar()
    {
        $container = $this->createContainer(new LimitsExtension(), ['min' => 5, 'max' => 1, 'timeout' => '%env(int:LIMITS_TIMEOUT)%']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "limits": The minimum 5 exceeds the maximum 1.');

        $container->compile();
    }

    public function testARuleOfAnAppConfigFailsTheBuildWhenAnotherMemberComesFromAnEnvVar()
    {
        $container = $this->createContainer(new ConfigClassExtension('limits', LimitsConfig::class), ['min' => 5, 'max' => 1, 'timeout' => '%env(int:LIMITS_TIMEOUT)%']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "limits": The minimum 5 exceeds the maximum 1.');

        $container->compile();
    }

    public function testARuleOnAMemberThatAnEnvVarGivesRunsWhenTheContainerCreatesTheConfigService()
    {
        $container = $this->createContainer(new LimitsExtension(), ['min' => 5, 'max' => '%env(int:LIMITS_MAX)%']);
        $container->setAlias('limits', LimitsConfig::class)->setPublic(true);
        $container->compile();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The minimum 5 exceeds the maximum 1.');

        $this->getFromDumpedContainer($container, 'limits', ['LIMITS_MAX' => '1']);
    }

    public function testARuleOnAMemberThatAnEnvVarGivesRunsBeforeAServiceReceivesTheMember()
    {
        $container = $this->createContainer(new LimitsExtension(static function (LimitsConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('client', TimeoutClient::class)->public()->args([config_value($config, 'max')]);
        }), ['min' => 5, 'max' => '%env(int:LIMITS_MAX)%']);
        $container->compile();

        self::assertSame(8, $this->getFromDumpedContainer($container, 'client', ['LIMITS_MAX' => '8'])->timeout);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The minimum 5 exceeds the maximum 1.');

        $this->getFromDumpedContainer($container, 'client', ['LIMITS_MAX' => '1'], 'Invalid');
    }

    public function testOnlyTheRulesOnMembersThatEnvVarsGiveAreLeftToTheContainer()
    {
        $container = $this->createContainer(new LimitsExtension(), ['timeout' => '%env(int:LIMITS_TIMEOUT)%']);
        (new MergeExtensionConfigurationPass())->process($container);

        self::assertSame([], $container->getDefinition(LimitsConfig::class)->getMethodCalls());

        $container = $this->createContainer(new LimitsExtension(), ['max' => '%env(int:LIMITS_MAX)%']);
        (new MergeExtensionConfigurationPass())->process($container);
        [[$method, $arguments]] = $container->getDefinition(LimitsConfig::class)->getMethodCalls();

        self::assertSame('checkBounds', $method);
        self::assertSame(['$min', '$max'], array_keys($arguments));
    }

    public function testTheEnvPlaceholdersPassChecksTheProcessedArray()
    {
        $container = $this->createContainer(new LimitsExtension(), ['timeout' => '%env(bool:LIMITS_TIMEOUT)%']);

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessage('Invalid type for path "limits.timeout". Expected "int", but got "bool".');

        $container->compile();
    }

    public function testDebugConfigReadsTheEnvVarsOfTheProcessedArray()
    {
        $container = $this->createContainer(new LimitsExtension(), ['timeout' => '%env(int:LIMITS_TIMEOUT)%']);
        $container->compile();

        $passes = array_filter($container->getCompilerPassConfig()->getPasses(), static fn (object $pass): bool => $pass instanceof ValidateEnvPlaceholdersPass);
        $config = reset($passes)->getExtensionConfig()['limits'];

        self::assertSame('%env(int:LIMITS_TIMEOUT)%', $container->resolveEnvPlaceholders($config['timeout'], '%%env(%s)%%'));
    }

    public function testTheConfigServiceComputesAPropertyFromAnEnvVar()
    {
        $container = $this->createContainer(new WindowExtension(), ['seconds' => '%env(int:WINDOW_SECONDS)%']);
        $container->setAlias('window', WindowConfig::class)->setPublic(true);
        $container->compile();

        self::assertSame(3000, $this->getFromDumpedContainer($container, 'window', ['WINDOW_SECONDS' => '3'])->milliseconds);
    }

    public function testConfigValuePassesAPropertyThatTheConstructorComputesFromAnEnvVar()
    {
        $container = $this->createContainer(new WindowExtension(static function (WindowConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('client', TimeoutClient::class)->public()->args([config_value($config, 'milliseconds')]);
        }), ['seconds' => '%env(int:WINDOW_SECONDS)%']);
        $container->compile();

        self::assertSame(3000, $this->getFromDumpedContainer($container, 'client', ['WINDOW_SECONDS' => '3'])->timeout);
    }

    public function testReadingAPropertyThatTheConstructorComputesFromAnEnvVarFailsTheBuild()
    {
        $container = $this->createContainer(new WindowExtension(static function (WindowConfig $config): void {
            $config->milliseconds;
        }), ['seconds' => '%env(int:WINDOW_SECONDS)%']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The property "'.WindowConfig::class.'::$milliseconds" is set by the constructor, which runs only once the container runs');

        $container->compile();
    }

    public function testTheConfigValuesOfAConfigurationReadOneInstance()
    {
        $container = $this->createContainer(new LimitsExtension(static function (LimitsConfig $config, ContainerConfigurator $container): void {
            $services = $container->services();
            $services->set('timeout_client', TimeoutClient::class)->public()->args([config_value($config, 'timeout')]);
            $services->set('max_client', TimeoutClient::class)->public()->args([config_value($config, 'max')]);
        }), ['timeout' => '%env(int:LIMITS_TIMEOUT)%', 'max' => '%env(int:LIMITS_MAX)%']);
        $container->compile();

        $dump = (new PhpDumper($container))->dump(['class' => 'TypedConfigEnvVarsTest_'.$this->name().'Dump']);

        self::assertSame(1, substr_count($dump, 'new \\'.LimitsConfig::class.'('));
        self::assertSame(1, substr_count($dump, '->checkBounds('));
        self::assertSame(20, $this->getFromDumpedContainer($container, 'max_client', ['LIMITS_TIMEOUT' => '5', 'LIMITS_MAX' => '20'])->timeout);
    }

    public function testConfigValueOfANestedSectionRunsTheRulesOfTheRoot()
    {
        $container = $this->createContainer(new ThrottleExtension(static function (ThrottleConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('client', TimeoutClient::class)->public()->args([config_value($config->window, 'milliseconds')]);
        }), ['min' => 5, 'max' => '%env(int:THROTTLE_MAX)%', 'window' => ['seconds' => '%env(int:THROTTLE_SECONDS)%']]);
        $container->compile();

        self::assertSame(3000, $this->getFromDumpedContainer($container, 'client', ['THROTTLE_MAX' => '8', 'THROTTLE_SECONDS' => '3'])->timeout);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The throttle minimum 5 exceeds the maximum 1.');

        $this->getFromDumpedContainer($container, 'client', ['THROTTLE_MAX' => '1', 'THROTTLE_SECONDS' => '3'], 'Invalid');
    }

    public function testConfigValueOfAMapItemReadsThatItem()
    {
        $container = $this->createContainer(new ThrottleExtension(static function (ThrottleConfig $config, ContainerConfigurator $container): void {
            $container->services()->set('client', TimeoutClient::class)->public()->args([config_value($config->pools['b'], 'timeout')]);
        }), ['pools' => ['a' => ['timeout' => '%env(int:POOL_A)%'], 'b' => ['timeout' => '%env(int:POOL_B)%']]]);
        $container->compile();

        self::assertSame(7, $this->getFromDumpedContainer($container, 'client', ['POOL_A' => '3', 'POOL_B' => '7'])->timeout);
    }

    public function testReadingAMemberOfAMapItemDoesNotBlameAnotherItem()
    {
        $container = $this->createContainer(new ThrottleExtension(static function (ThrottleConfig $config): void {
            $config->pools['b']->timeout;
        }), ['pools' => ['a' => ['timeout' => '%env(int:POOL_A)%'], 'b' => ['timeout' => '%env(int:POOL_B)%']]]);

        try {
            $container->compile();
            self::fail('Reading the member should fail the build.');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString('The value of "throttle.pools.a.timeout"', $e->getMessage());
            self::assertStringContainsString('throttle.pools.b', $e->getMessage());
        }
    }

    public function testADeferredRuleIsNotCheckedWhenNothingReceivesTheConfiguration()
    {
        $container = $this->createContainer(new LimitsExtension(), ['min' => 5, 'max' => '%env(int:LIMITS_MAX)%']);
        $container->compile();

        self::assertFalse($container->has(LimitsConfig::class));

        $container = $this->createContainer(new ConfigClassExtension('limits', LimitsConfig::class), ['min' => 5, 'max' => '%env(int:LIMITS_MAX)%']);
        $container->compile();

        self::assertFalse($container->has(LimitsConfig::class));
    }

    public function testABundleCanAskWhetherAMemberIsKnownWhileTheContainerIsCompiled()
    {
        $known = [];
        $container = $this->createContainer(new ThrottleExtension(static function (ThrottleConfig $config) use (&$known): void {
            $known = [ConfigClass::knows($config, 'min'), ConfigClass::knows($config, 'max'), ConfigClass::knows($config->window, 'name'), ConfigClass::knows($config->window, 'milliseconds')];
        }), ['max' => '%env(int:THROTTLE_MAX)%', 'window' => ['name' => 'w-%env(WINDOW_NAME)%']]);
        $container->compile();

        self::assertSame([true, false, false, true], $known);
    }

    private function createContainer(ExtensionInterface $extension, array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), $config);

        return $container;
    }

    private function getFromDumpedContainer(ContainerBuilder $container, string $id, array $env, string $suffix = ''): object
    {
        $class = 'TypedConfigEnvVarsTest_'.$this->name().$suffix;
        eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));

        $_ENV += $env;
        try {
            return (new $class())->get($id);
        } finally {
            foreach ($env as $name => $value) {
                unset($_ENV[$name]);
            }
        }
    }
}

final class LimitsExtension extends AbstractExtension implements TypedConfigExtensionInterface
{
    public function __construct(
        private readonly ?\Closure $load = null,
    ) {
    }

    public function loadConfig(LimitsConfig $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->load?->__invoke($config, $container, $builder);
    }

    public function getAlias(): string
    {
        return 'limits';
    }
}

final class WindowExtension extends AbstractExtension implements TypedConfigExtensionInterface
{
    public function __construct(
        private readonly ?\Closure $load = null,
    ) {
    }

    public function loadConfig(WindowConfig $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->load?->__invoke($config, $container, $builder);
    }

    public function getAlias(): string
    {
        return 'window';
    }
}

final class ThrottleExtension extends AbstractExtension implements TypedConfigExtensionInterface
{
    public function __construct(
        private readonly ?\Closure $load = null,
    ) {
    }

    public function loadConfig(ThrottleConfig $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->load?->__invoke($config, $container, $builder);
    }

    public function getAlias(): string
    {
        return 'throttle';
    }
}

final class TimeoutClient
{
    public function __construct(
        public readonly int $timeout,
    ) {
    }
}
