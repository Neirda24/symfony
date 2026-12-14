<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping;

final class Dsn implements \Stringable
{
    public function __construct(
        public readonly string $scheme,
        public readonly string $host,
    ) {
    }

    public static function fromString(string $dsn): self
    {
        if (!preg_match('{^(\w+)://([^/]+)$}', $dsn, $m)) {
            throw new \InvalidArgumentException(\sprintf('The DSN "%s" is invalid.', $dsn));
        }

        return new self($m[1], $m[2]);
    }

    public function __toString(): string
    {
        return $this->scheme.'://'.$this->host;
    }
}
