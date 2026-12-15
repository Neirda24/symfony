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

use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\DependencyInjection\Attribute\AsConfigService;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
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
     * Returns a property of an object that ConfigClass::hydrate() created, or a definition that reads it from the instance the container creates when env vars give it.
     */
    public static function valueOf(object $config, string $property): mixed
    {
        if (!property_exists($config, $property)) {
            throw new InvalidArgumentException(\sprintf('The configuration object "%s" has no "$%s" property.', $config::class, $property));
        }

        $reflection = new \ReflectionProperty($config, $property);

        // a value the dumped container can hold is passed as is, unless it holds the placeholder of an env var
        if ($reflection->isInitialized($config) && self::isKnown($value = $reflection->getValue($config))) {
            return $value;
        }

        if (null === $source = ConfigClass::getSource($config)) {
            throw new LogicException(\sprintf('The "$%s" property of "%s" cannot be passed to a service while the container is compiled, as the object does not come from a processed configuration.', $property, $config::class));
        }

        [$path, $processed] = $source;
        $instance = (new ConfigClass($config::class))->map($processed, self::createDefinition(...), $path);

        return (new Definition())
            ->setFactory([new Definition(\ReflectionProperty::class, [$config::class, $property]), 'getValue'])
            ->setArguments([$instance]);
    }

    private static function isKnown(mixed $value): bool
    {
        return match (true) {
            \is_string($value) => !BaseNode::isPlaceholder($value),
            \is_array($value) => array_all($value, self::isKnown(...)),
            default => null === $value || \is_scalar($value) || $value instanceof \UnitEnum,
        };
    }

    /**
     * @param class-string                     $class
     * @param array<array-key, mixed>          $values  The values by member name, or the arguments of a value object by position
     * @param array{class-string, string}|null                 $factory
     * @param list<array{string, array<string, mixed>}>        $checks  The #[Validate] methods that check values given by env vars, with their arguments by name
     */
    private static function createDefinition(string $class, array $values, bool $arguments, ?array $factory, array $checks = []): Definition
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

        // the container calls them on the instance once it is created, before any service receives it or one of its properties
        foreach ($checks as [$method, $checkArguments]) {
            $definition->addMethodCall($method, array_combine(array_map(static fn (string $name): string => '$'.$name, array_keys($checkArguments)), $checkArguments));
        }

        return $definition;
    }
}
