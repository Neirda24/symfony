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

final class ShortcutConfig
{
    /**
     * @param list<string>|null $subnets
     */
    public function __construct(
        #[Node(acceptAndWrap: ['string'])]
        public readonly ?array $subnets = null,
        #[Node(acceptAndWrap: ['string'], wrapKey: 'pool')]
        public readonly CacheConfig $cache = new CacheConfig(),
    ) {
    }
}
