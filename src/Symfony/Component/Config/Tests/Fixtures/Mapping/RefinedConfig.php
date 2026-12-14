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
     * @param array<string, int<1, 65535>>                      $ports
     * @param list<'read'|'write'>                              $scopes
     * @param array{host: string, port?: int}                   $server
     * @param list<array{path: string, methods?: list<string>}> $routes
     */
    public function __construct(
        public readonly string $name,
        public readonly int $workers = 1,
        public readonly int $ratio = 50,
        public readonly ?string $sameSite = null,
        public readonly bool|string $secure = 'auto',
        public readonly string $mode = 'fast',
        public readonly string $collection = \ArrayObject::class,
        public readonly array $hosts = ['localhost'],
        public readonly array $ports = [],
        public readonly array $scopes = [],
        public readonly array $server = ['host' => 'localhost'],
        public readonly array $routes = [],
    ) {
    }
}
