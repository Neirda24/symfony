<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Loader;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClassDumper;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Extension\ConfigClassExtension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\MailboxConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConsumer;

class PhpFileLoaderConfigObjectTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['ITEMS_PER_PAGE']);
    }

    public function testObjectsAreLoadedAsTheArraysTheyStandFor()
    {
        $container = $this->load('prod', 'base.php', 'override.php');

        $this->assertSame([
            ['support_email' => 'help@example.com', 'items_per_page' => 20, 'mailboxes' => ['sales' => ['address' => 'sales@example.com', 'quota' => 100]]],
            ['items_per_page' => 50],
            ['items_per_page' => '%env(int:ITEMS_PER_PAGE)%', 'mailboxes' => ['sales' => ['quota' => 500]]],
        ], $container->resolveEnvPlaceholders($container->getExtensionConfig('app'), '%%env(%s)%%'));
    }

    public function testObjectsAndArraysMergeIntoTheInstanceTheServicesReceive()
    {
        $_ENV['ITEMS_PER_PAGE'] = '75';
        $container = $this->load('prod', 'base.php', 'override.php');
        $container->autowire(SettingsConsumer::class)->setPublic(true);
        $container->compile(true);

        $settings = $container->get(SettingsConsumer::class)->settings;

        $this->assertSame('help@example.com', $settings->supportEmail);
        $this->assertSame(75, $settings->itemsPerPage);
        $this->assertEquals(['sales' => new MailboxConfig('sales@example.com', 500)], $settings->mailboxes);
    }

    public function testTheServiceIsDefinedFromTheMembersOfTheClass()
    {
        $container = new ContainerBuilder();
        (new ConfigClassExtension('app', SettingsConfig::class))->load([['support_email' => 'help@example.com', 'mailboxes' => ['sales' => ['address' => 'sales@example.com']]]], $container);

        $definition = $container->getDefinition(SettingsConfig::class);

        // the container creates the instance without the configuration class, as a service of the application
        $this->assertNull($definition->getFactory());
        $this->assertFalse($definition->isPublic());
        $this->assertSame('help@example.com', $definition->getArgument('$supportEmail'));
        $this->assertEquals(['sales' => (new Definition(MailboxConfig::class))->setArguments(['$address' => 'sales@example.com', '$quota' => 100])], $definition->getArgument('$mailboxes'));
    }

    public function testAnObjectInAnEnvironmentReplacesOnlyWhatItStates()
    {
        $container = $this->load('test', 'base.php', 'override.php');
        $container->autowire(SettingsConsumer::class)->setPublic(true);
        $container->compile();

        $settings = $container->get(SettingsConsumer::class)->settings;

        $this->assertSame(50, $settings->itemsPerPage);
        $this->assertEquals(['sales' => new MailboxConfig('test@example.com', 100)], $settings->mailboxes);
    }

    public function testAConfiguratorTakesTheObjectsOfItsEnvironment()
    {
        $container = $this->load('test', 'closure.php');

        $this->assertSame([['support_email' => 'help@example.com'], ['items_per_page' => 5]], $container->getExtensionConfig('app'));

        $container->compile();

        $this->assertSame(5, $container->get(SettingsConsumer::class)->settings->itemsPerPage);
    }

    public function testAnObjectOverridesAnEarlierConfigurationWithItsDefaultsWhileWithKeepsWhatItLeavesOut()
    {
        $container = $this->load('prod', 'explicit_defaults.php');

        $this->assertSame(['support_email' => 'help@example.com', 'items_per_page' => 20, 'mailboxes' => ['sales' => ['address' => 'sales@example.com', 'quota' => 100]]], $container->getExtensionConfig('app')[1]);

        $container->compile();
        $settings = $container->get(SettingsConsumer::class)->settings;

        $this->assertSame(20, $settings->itemsPerPage);
        $this->assertSame(100, $settings->mailboxes['sales']->quota);

        $container = $this->load('dev', 'explicit_defaults.php');

        $this->assertSame(['support_email' => 'help@example.com', 'mailboxes' => ['sales' => ['address' => 'sales@example.com']]], $container->getExtensionConfig('app')[1]);

        $container->compile();
        $settings = $container->get(SettingsConsumer::class)->settings;

        $this->assertSame(50, $settings->itemsPerPage);
        $this->assertSame(500, $settings->mailboxes['sales']->quota);
    }

    public function testTheWithMethodMatchesTheMembersOfTheClass()
    {
        $this->assertTrue(ConfigClassDumper::isWithMethodFresh(SettingsConfig::class), ConfigClassDumper::dumpWithMethod(SettingsConfig::class));
        $this->assertTrue(ConfigClassDumper::isWithMethodFresh(MailboxConfig::class), ConfigClassDumper::dumpWithMethod(MailboxConfig::class));
    }

    public function testTheClassChecksTheConfigurationWhileTheContainerIsCompiled()
    {
        $container = $this->load('dev', 'override.php');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The child config "support_email" under "app" must be configured');

        $container->compile();
    }

    public function testObjectsThatAreNoConfigurationNameTheFile()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('{^The object of type "ArrayObject" cannot configure "app" in ".+config_objects/invalid\.php": The configuration class "ArrayObject" must be a user-defined class}');

        $this->load('dev', 'invalid.php');
    }

    public function testAnObjectOfAClassNoExtensionDeclaresIsRejected()
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(\dirname(__DIR__).'/Fixtures/config/config_objects'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('No registered extension declares its configuration with the "%s" class', SettingsConfig::class));

        $loader->load('base.php');
    }

    private function load(string $env, string ...$files): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new ConfigClassExtension('app', SettingsConfig::class));
        $loader = new PhpFileLoader($container, new FileLocator(\dirname(__DIR__).'/Fixtures/config/config_objects'), $env);

        foreach ($files as $file) {
            $loader->load($file);
        }

        return $container;
    }
}
