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

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Declares a configuration with a class, and registers the instance that holds the processed configuration as a service.
 */
final class ConfigClassExtension extends Extension implements ConfigurationInterface
{
    /**
     * @param class-string $class
     */
    public function __construct(
        private readonly string $alias,
        private readonly string $class,
    ) {
    }

    public function getAlias(): string
    {
        return $this->alias;
    }

    /**
     * @return class-string
     */
    public function getConfigClass(): string
    {
        return $this->class;
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return $this;
    }

    public function getConfigTreeBuilder(): TreeBuilder
    {
        return (new ConfigClass($this->class))->createTreeBuilder($this->alias);
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration($this, $configs);
        $configClass = new ConfigClass($this->class);
        $container->resolveEnvPlaceholders($config, null, $usedEnvs);

        if (!$usedEnvs) {
            // a configuration without env vars is known in full, so the class checks it while the container is compiled
            $configClass->hydrate($config, $this->alias);
        }

        // the definitions create the instance at runtime, when the env vars have their values and their types
        ConfigServices::register($configClass, $config, $container, $this->alias, true);
    }
}
