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

use Symfony\Component\Config\Definition\Attribute\Node;

final class TransportConfig
{
    /**
     * @param list<string> $retryCodes
     */
    public function __construct(
        #[Node(default: 'null://')]
        public readonly string $dsn,
        #[Node(default: false)]
        public readonly bool $debug,
        public readonly array $retryCodes = [],
    ) {
    }
}
