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

use Symfony\Component\Config\Definition\Attribute\Node;

final class EnvConfig
{
    public function __construct(
        public readonly string $url = '',
        public readonly int $timeout = 30,
        #[Node(resolvesAtCompileTime: true)]
        public readonly int $retries = 3,
    ) {
    }
}
