<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Mapping;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * Holds the members of a configuration class that a file sets, leaving the other ones to the files it is merged with.
 */
final class Partial
{
    /**
     * @param class-string         $class
     * @param array<string, mixed> $values
     */
    private function __construct(
        public readonly string $class,
        public readonly array $values,
    ) {
    }

    /**
     * @param class-string $class
     * @param mixed        ...$values The values of the members to set, as named arguments
     */
    public static function of(string $class, mixed ...$values): self
    {
        if ($values && array_is_list($values)) {
            throw new InvalidConfigurationException(\sprintf('The members of "%s" to set must be passed as named arguments.', $class));
        }

        return new self($class, $values);
    }
}
