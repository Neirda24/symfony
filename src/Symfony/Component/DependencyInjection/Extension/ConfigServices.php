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
     * @var \WeakMap<object, string>|null The id of the service that holds the runtime instance of each root that loadConfig() receives
     */
    private static ?\WeakMap $roots = null;

    /**
     * @param string      $path         The path of the processed configuration, for error messages
     * @param bool        $registerRoot Whether the root object is a service even when its class has no #[AsConfigService] attribute
     * @param object|null $instance     The instance that hydrate() created from the configuration, whose config_value() calls read the root service
     */
    public static function register(ConfigClass $configClass, array $config, ContainerBuilder $container, string $path, bool $registerRoot = false, ?object $instance = null): void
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

        // a disabled root registers nothing
        if (null === $definition = $configClass->map($config, self::createDefinition(...), $path)) {
            return;
        }

        // one hidden service holds the root, so that every config_value() of the tree reads the same instance; it is removed when unused
        if (($root = $register($definition, $registerRoot)) instanceof Definition) {
            $container->setDefinition('.config.'.$path, $root);
            $root = '.config.'.$path;
        }

        if (null !== $instance) {
            self::$roots ??= new \WeakMap();
            self::$roots[$instance] = (string) $root;
        }
    }

    /**
     * Returns a property of an object that ConfigClass::hydrate() created, or a definition that reads it from the instance the container creates when env vars give it.
     */
    public static function valueOf(object $config, string $property): mixed
    {
        if (!property_exists($config, $property)) {
            throw new InvalidArgumentException(\sprintf('The configuration object "%s" has no "$%s" property.', $config::class, $property));
        }

        // a value the dumped container can hold is passed as is, unless it holds the placeholder of an env var
        if (ConfigClass::knows($config, $property) && self::isKnown($value = (new \ReflectionProperty($config, $property))->getValue($config))) {
            return $value;
        }

        // the root service runs the constructors and the deferred #[Validate] methods of the whole tree, once
        if (($root = ConfigClass::getRoot($config)) && isset(self::$roots[$root[0]])) {
            return (new Definition())
                ->setFactory([self::class, 'read'])
                ->setArguments([new Reference(self::$roots[$root[0]]), [...$root[1], $property]]);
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

    /**
     * Reads a value of a configuration object by the properties and keys that lead to it, for the dumped container.
     *
     * @param list<array-key> $path
     */
    public static function read(object $root, array $path): mixed
    {
        $value = $root;
        foreach ($path as $key) {
            $value = \is_array($value) ? $value[$key] : (new \ReflectionProperty($value, $key))->getValue($value);
        }

        return $value;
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
