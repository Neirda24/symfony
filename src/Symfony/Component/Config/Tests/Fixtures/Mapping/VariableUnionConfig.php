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

final class VariableUnionConfig
{
    /**
     * @param bool|int|array<int, string>|null                        $log
     * @param array<string, string|list<string>>                      $elements
     * @param list<string|array{service_id: string, advisory?: bool}> $stores
     */
    public function __construct(
        #[Node(default: true)]
        public readonly bool|int|array|null $log,
        public readonly array $elements = [],
        public readonly array $stores = [],
    ) {
    }
}
