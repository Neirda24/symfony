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

/**
 * Stands for a value of a member that an env var gives once the container runs, and that its type cannot hold before.
 *
 * @internal
 */
final class EnvValue
{
    public function __construct(
        public readonly string $message,
    ) {
    }
}
