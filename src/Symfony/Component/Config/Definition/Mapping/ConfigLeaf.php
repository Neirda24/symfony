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
 * Converts and checks a leaf that an env var gives once the container runs, as the configuration tree does at compile time.
 *
 * @internal
 */
final class ConfigLeaf
{
    public static function bool(mixed $value, string $path): ?bool
    {
        if (null === $value || \is_bool($value)) {
            return $value;
        }

        return (\is_string($value) ? filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) : null) ?? throw self::invalidType($value, $path, 'bool');
    }

    public static function int(mixed $value, string $path, int|float|null $min = null, int|float|null $max = null, ?array $values = null): ?int
    {
        if (null !== $value && !\is_int($value)) {
            $value = (\is_string($value) ? filter_var($value, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) : null) ?? throw self::invalidType($value, $path, 'int');
        }

        return self::check($value, $path, $min, $max, $values);
    }

    public static function float(mixed $value, string $path, int|float|null $min = null, int|float|null $max = null, ?array $values = null): ?float
    {
        if (null !== $value && !\is_float($value)) {
            $value = \is_int($value) ? (float) $value : (\is_string($value) ? filter_var($value, \FILTER_VALIDATE_FLOAT, \FILTER_NULL_ON_FAILURE) : null) ?? throw self::invalidType($value, $path, 'float');
        }

        return self::check($value, $path, $min, $max, $values);
    }

    public static function string(mixed $value, string $path, bool $cannotBeEmpty = false, ?array $values = null): ?string
    {
        if ($cannotBeEmpty && '' === $value) {
            throw self::invalid(\sprintf('The path "%s" cannot contain an empty value, but got "".', $path), $path);
        }

        return self::check($value, $path, null, null, $values);
    }

    /**
     * @template E of \BackedEnum
     *
     * @param class-string<E> $class
     *
     * @return E|null
     */
    public static function enum(mixed $value, string $path, string $class): ?\BackedEnum
    {
        if (null === $value || $value instanceof $class) {
            return $value;
        }

        if (\is_string($value) && 'int' === (string) (new \ReflectionEnum($class))->getBackingType()) {
            $value = filter_var($value, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? $value;
        }

        return (\is_int($value) || \is_string($value) ? $class::tryFrom($value) : null)
            ?? throw self::invalid(\sprintf('The value %s is not allowed for path "%s". Permissible values: %s (cases of the "%s" enum).', json_encode($value), $path, implode(', ', array_map(static fn (\BackedEnum $case): string => json_encode($case->value), $class::cases())), $class), $path);
    }

    /**
     * Creates an interval from an ISO 8601 duration such as "PT1M", or from words such as "1 minute".
     */
    public static function interval(string $value): \DateInterval
    {
        return str_starts_with($value, 'P') ? new \DateInterval($value) : \DateInterval::createFromDateString($value);
    }

    private static function check(mixed $value, string $path, int|float|null $min, int|float|null $max, ?array $values): mixed
    {
        $message = match (true) {
            null === $value => null,
            null !== $values && !\in_array($value, $values, true) => \sprintf('The value %s is not allowed for path "%s". Permissible values: %s.', json_encode($value), $path, implode(', ', array_map('json_encode', $values))),
            null !== $min && $value < $min => \sprintf('The value %s is too small for path "%s". Should be greater than or equal to %s', $value, $path, $min),
            null !== $max && $value > $max => \sprintf('The value %s is too big for path "%s". Should be less than or equal to %s', $value, $path, $max),
            default => null,
        };

        return null === $message ? $value : throw self::invalid($message, $path);
    }

    private static function invalidType(mixed $value, string $path, string $type): InvalidConfigurationException
    {
        return self::invalid(\sprintf('Invalid type for path "%s". Expected "%s", but got %s.', $path, $type, \is_string($value) ? json_encode($value) : '"'.get_debug_type($value).'"'), $path);
    }

    private static function invalid(string $message, string $path): InvalidConfigurationException
    {
        $e = new InvalidConfigurationException($message);
        $e->setPath($path);

        return $e;
    }
}
