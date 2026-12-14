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

final class Port implements \Stringable
{
    public function __construct(
        public readonly int $number,
    ) {
        if ($number < 1 || $number > 65535) {
            throw new \InvalidArgumentException(\sprintf('The port %d is out of range.', $number));
        }
    }

    public function __toString(): string
    {
        return (string) $this->number;
    }
}
