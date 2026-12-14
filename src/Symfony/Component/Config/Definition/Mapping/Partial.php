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
 *
 * @template T of object
 */
final class Partial
{
    /**
     * @param class-string<T>      $class
     * @param array<string, mixed> $values
     * @param list<string>         $envs    The environments the configuration is for, all of them when empty
     * @param list<string>         $notEnvs The environments the configuration is not for
     */
    private function __construct(
        public readonly string $class,
        public readonly array $values,
        public readonly array $envs = [],
        public readonly array $notEnvs = [],
    ) {
    }

    /**
     * @template C of object
     *
     * @param class-string<C> $class
     * @param mixed           ...$values The values of the members to set, as named arguments
     *
     * @return self<C>
     */
    public static function of(string $class, mixed ...$values): self
    {
        if ($values && array_is_list($values)) {
            throw new InvalidConfigurationException(\sprintf('The members of "%s" to set must be passed as named arguments.', $class));
        }

        return new self($class, array_filter($values, static fn ($value) => NotSet::Value !== $value));
    }

    /**
     * @return self<T>
     */
    public function when(string ...$envs): self
    {
        return new self($this->class, $this->values, array_values($envs), $this->notEnvs);
    }

    /**
     * @return self<T>
     */
    public function whenNot(string ...$envs): self
    {
        return new self($this->class, $this->values, $this->envs, array_values($envs));
    }

    public function isFor(?string $env): bool
    {
        return (!$this->envs || \in_array($env, $this->envs, true)) && !\in_array($env, $this->notEnvs, true);
    }
}
