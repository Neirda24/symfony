<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Extension;

use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Loader\ClosureLoader;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\DirectoryLoader;
use Symfony\Component\DependencyInjection\Loader\GlobFileLoader;
use Symfony\Component\DependencyInjection\Loader\IniFileLoader;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

/**
 * @author Yonel Ceruto <yonelceruto@gmail.com>
 */
trait ExtensionTrait
{
    /**
     * @param-immediately-invoked-callable $callback
     */
    private function executeConfiguratorCallback(ContainerBuilder $container, \Closure $callback, ConfigurableExtensionInterface $subject, bool $prepend = false): void
    {
        $env = $container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : null;
        $loader = $this->createContainerLoader($container, $env, $prepend);
        $file = (new \ReflectionObject($subject))->getFileName();
        $bundleLoader = $loader->getResolver()->resolve($file);
        if (!$bundleLoader instanceof PhpFileLoader) {
            throw new \LogicException('Unable to create the ContainerConfigurator.');
        }
        $bundleLoader->setCurrentDir(\dirname($file));
        $instanceof = &\Closure::bind(fn &() => $this->instanceof, $bundleLoader, $bundleLoader)();

        try {
            $callback(new ContainerConfigurator($container, $bundleLoader, $instanceof, $file, $file, $env));
        } finally {
            $instanceof = [];
            $bundleLoader->registerAliasesForSinglyImplementedInterfaces();
        }
    }

    /**
     * Calls the loadConfig() method of a TypedConfigExtensionInterface subject, with the configuration as an instance of the class of its first parameter if it asks for one.
     */
    private function executeConfigLoader(object $subject, array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if (!$subject instanceof TypedConfigExtensionInterface) {
            if (method_exists($subject, 'loadConfig')) {
                trigger_deprecation('symfony/dependency-injection', '8.3', 'The "%s::loadConfig()" method will be called with the configuration of the "%s" extension in 9.0. Implement "%s" to opt in now, or rename the method.', $subject::class, $this->getAlias(), TypedConfigExtensionInterface::class);
            }

            return;
        }

        $parameters = (new \ReflectionMethod($subject, 'loadConfig'))->getParameters();
        $arguments = [];

        if ($configClass = ConfigClass::ofSubject($subject)) {
            // MergeExtensionConfigurationPass resolves the parameters of the user's values, not those that the defaults of the tree name
            $arguments[] = $instance = $configClass->hydrate($config, $this->getAlias(), $container->getParameterBag()->resolveValue(...));
            ConfigServices::register($configClass, $config, $container, $this->getAlias(), instance: $instance);
            array_shift($parameters);
        }

        foreach ($parameters as $parameter) {
            $arguments[] = match ((string) $parameter->getType()) {
                ContainerConfigurator::class => $configurator,
                ContainerBuilder::class => $container,
                default => throw new LogicException(\sprintf('The parameter "$%s" of "%s::loadConfig()" must be typed with "%s" or "%s".', $parameter->name, $subject::class, ContainerConfigurator::class, ContainerBuilder::class)),
            };
        }

        try {
            $subject->loadConfig(...$arguments);
        } catch (\Error $e) {
            // reading a member that an env var gives fails with the error of an uninitialized property, which says neither the path nor what to do
            if (null === $message = ConfigClass::describeUnknownRead($e)) {
                throw $e;
            }

            throw new LogicException($message.' To pass the value to a service, use the config_value() function instead of reading the property.', 0, $e);
        }
    }

    private function createContainerLoader(ContainerBuilder $container, ?string $env, bool $prepend): DelegatingLoader
    {
        $locator = new FileLocator();
        $resolver = new LoaderResolver([
            new YamlFileLoader($container, $locator, $env, $prepend),
            new IniFileLoader($container, $locator, $env),
            new PhpFileLoader($container, $locator, $env, $prepend),
            new GlobFileLoader($container, $locator, $env),
            new DirectoryLoader($container, $locator, $env),
            new ClosureLoader($container, $env),
        ]);

        return new DelegatingLoader($resolver);
    }
}
