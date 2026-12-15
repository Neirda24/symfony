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

final readonly class AttributeItemsConfig
{
    /**
     * @param list<int> $hosts the attribute wins over the PHPDoc
     */
    public function __construct(
        #[Node(values: ['lax', 'strict'], default: 'lax')]
        public string $sameSite,
        public ?int $limit,
        #[Node(default: 1.0)]
        public float $ratio,
        public mixed $anything,
        #[Node(listOf: 'string')]
        public array $hosts = [],
        #[Node(mapOf: ClientConfig::class, keyAttribute: 'name')]
        public array $clients = [],
        #[Node(listOf: Mode::class)]
        public array $modes = [],
        public iterable $items = [],
    ) {
    }
}
