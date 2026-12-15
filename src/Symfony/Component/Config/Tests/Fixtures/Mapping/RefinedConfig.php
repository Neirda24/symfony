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

final class RefinedConfig
{
    /**
     * @param non-empty-string                                  $name
     * @param positive-int                                      $workers
     * @param int<0, 100>                                       $ratio
     * @param 'lax'|'strict'|null                               $sameSite
     * @param bool|'auto'                                       $secure
     * @param value-of<Mode>                                    $mode
     * @param class-string<\Countable>                          $collection
     * @param non-empty-list<non-empty-string>                  $hosts
     * @param array{host: string, port?: int}                   $server
     * @param array<string, int<1, 65535>>                      $ports
     * @param list<'read'|'write'>                              $scopes
     * @param list<array{path: string, methods?: list<string>}> $routes
     */
    public function __construct(
        public readonly string $name,
        #[Node(default: 1)]
        public readonly int $workers,
        #[Node(default: 50)]
        public readonly int $ratio,
        public readonly ?string $sameSite,
        #[Node(default: 'auto')]
        public readonly bool|string $secure,
        #[Node(default: 'fast')]
        public readonly string $mode,
        #[Node(default: \ArrayObject::class)]
        public readonly string $collection,
        #[Node(default: ['localhost'])]
        public readonly array $hosts,
        #[Node(default: ['host' => 'localhost'])]
        public readonly array $server,
        public readonly array $ports = [],
        public readonly array $scopes = [],
        public readonly array $routes = [],
    ) {
    }
}
