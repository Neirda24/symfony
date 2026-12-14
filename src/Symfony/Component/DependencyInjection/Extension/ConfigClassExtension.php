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
use Symfony\Component\DependencyInjection\Definition;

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
        $container->resolveEnvPlaceholders($config, null, $usedEnvs);

        if (!$usedEnvs) {
            // a configuration without env vars is known in full, so the class checks it while the container is compiled
            (new ConfigClass($this->class))->hydrate($config, $this->alias);
        }

        // the instance is created at runtime, when the env vars have their values and their types
        $container->register($this->class, $this->class)
            ->setFactory([new Definition(ConfigClass::class, [$this->class]), 'hydrate'])
            ->setArguments([$config, $this->alias]);
    }
}
