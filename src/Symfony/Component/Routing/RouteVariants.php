<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing;

use Symfony\Component\Routing\Exception\InvalidArgumentException;
use Symfony\Component\Routing\Exception\LogicException;

/**
 * Groups the routes that match the same requests into variants of one resource, carried by the first of them.
 */
final class RouteVariants
{
    public const OPTION = 'variant';
    public const DEFAULT = '_route_variants';

    private const CRITERIA = ['formats', 'content_formats', 'headers', 'is_granted'];
    private const SHARED_DEFAULTS = ['_firewall', '_query'];

    public static function group(RouteCollection $routes): RouteCollection
    {
        $resources = [];
        foreach ($routes->all() as $name => $route) {
            $resources[self::getResourceKey($route)][$name] = $route;
        }

        foreach ($resources as $variants) {
            if ([] === array_filter($variants, static fn (Route $route) => $route->hasOption(self::OPTION))) {
                continue;
            }

            self::checkSharedDefaults($variants);

            $anchorName = array_key_first($variants);
            $anchor = $variants[$anchorName];

            $data = [];
            foreach ($variants as $name => $route) {
                $defaults = $route->getDefaults();
                unset($defaults[self::DEFAULT]);

                $data[$name] = [
                    'criteria' => self::normalizeCriteria($name, $route->getOption(self::OPTION) ?? []),
                    'defaults' => $defaults,
                ];
            }

            $anchor->setDefault(self::DEFAULT, [
                'anchor' => $anchorName,
                'variables' => $anchor->compile()->getVariables(),
                'routes' => $data,
            ]);
        }

        return $routes;
    }

    private static function getResourceKey(Route $route): string
    {
        $requirements = $route->getRequirements();
        ksort($requirements);
        $methods = $route->getMethods();
        sort($methods);
        $schemes = $route->getSchemes();
        sort($schemes);

        return serialize([$route->getPath(), $route->getHost(), $schemes, $methods, $requirements, $route->getCondition(), $route->getOption('utf8'), $route->getOption('mapping')]);
    }

    /**
     * @param array<string, Route> $variants
     */
    private static function checkSharedDefaults(array $variants): void
    {
        $first = array_key_first($variants);

        foreach (self::SHARED_DEFAULTS as $default) {
            foreach ($variants as $name => $route) {
                if ($variants[$first]->getDefault($default) === $route->getDefault($default)) {
                    continue;
                }

                throw new LogicException(\sprintf('Routes "%s" and "%s" are variants of the same resource, so they must have the same "%s" default.', $first, $name, $default));
            }
        }
    }

    private static function normalizeCriteria(string $name, mixed $criteria): array
    {
        if (false === \is_array($criteria)) {
            throw new InvalidArgumentException(\sprintf('The "%s" option of route "%s" must be an array, "%s" given.', self::OPTION, $name, get_debug_type($criteria)));
        }

        if ([] !== $unknown = array_diff_key($criteria, array_flip(self::CRITERIA))) {
            throw new InvalidArgumentException(\sprintf('The "%s" option of route "%s" has unknown criteria "%s", expected any of "%s".', self::OPTION, $name, implode('", "', array_keys($unknown)), implode('", "', self::CRITERIA)));
        }

        foreach ($criteria as $criterion => $value) {
            if (false === \is_string($value) && false === \is_array($value)) {
                throw new InvalidArgumentException(\sprintf('The "%s" criterion of route "%s" must be a string or an array, "%s" given.', $criterion, $name, get_debug_type($value)));
            }

            $criteria[$criterion] = (array) $value;
        }

        return array_filter($criteria, static fn (array $value) => [] !== $value);
    }
}
