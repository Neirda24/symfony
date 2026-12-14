<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Fixtures;

final class TransportConfig
{
    /**
     * @param list<string> $retryCodes
     */
    public function __construct(
        public readonly string $dsn = 'null://',
        public readonly bool $debug = false,
        public readonly array $retryCodes = [],
    ) {
    }
}
