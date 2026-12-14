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
use Symfony\Component\DependencyInjection\Attribute\AsConfigService;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the objects of a typed configuration whose class has the #[AsConfigService] attribute, with their env vars resolved at runtime.
 *
 * @internal
 */
final class ConfigServices
{
    /**
     * @param string $path         The path of the processed configuration, for error messages
     * @param bool   $registerRoot Whether the root object is a service even when its class has no #[AsConfigService] attribute
     */
    public static function register(ConfigClass $configClass, array $config, ContainerBuilder $container, string $path, bool $registerRoot = false): void
    {
        $registered = [];
        $register = static function (Definition $definition, bool $isService = false) use (&$register, &$registered, $container): Definition|Reference {
            // the items of lists and maps are skipped: a class is a service only where a single instance of it can be
            foreach ($definition->getArguments() as $key => $value) {
                if ($value instanceof Definition) {
                    $definition->setArgument($key, $register($value));
                }
            }

            foreach ($definition->getProperties() as $key => $value) {
                if ($value instanceof Definition) {
                    $definition->setProperty($key, $register($value));
                }
            }

            if (!$isService && !(new \ReflectionClass($definition->getClass()))->getAttributes(AsConfigService::class)) {
                return $definition;
            }

            $class = $definition->getClass();

            if (isset($registered[$class])) {
                throw new LogicException(\sprintf('The configuration class "%s" cannot be registered as a service, as several members hold an instance of it.', $class));
            }

            $registered[$class] = true;
            $container->setDefinition($class, $definition);

            return new Reference($class);
        };

        $register($configClass->map($config, self::createDefinition(...), $path), $registerRoot);
    }

    /**
     * @param class-string                     $class
     * @param array<array-key, mixed>          $values  The values by member name, or the arguments of a value object by position
     * @param array{class-string, string}|null $factory
     */
    private static function createDefinition(string $class, array $values, bool $arguments, ?array $factory): Definition
    {
        $definition = new Definition($class);

        if (null !== $factory) {
            $definition->setFactory($factory);
        }

        foreach ($values as $name => $value) {
            match (true) {
                \is_int($name) => $definition->setArgument($name, $value),
                $arguments => $definition->setArgument('$'.$name, $value),
                default => $definition->setProperty($name, $value),
            };
        }

        return $definition;
    }
}
