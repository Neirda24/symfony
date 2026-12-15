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

final class AcmeConfig
{
    /**
     * @param list<string>                $hosts
     * @param array<string, ClientConfig> $clients
     * @param list<Mode>                  $fallbackModes
     * @param array<string, list<int>>    $ports
     */
    public function __construct(
        #[Node(info: 'The key to call the API with.')]
        public readonly string $apiKey,
        #[Node(min: 1, max: 120, default: 30)]
        public readonly int $timeout,
        #[Node(default: 0.5)]
        public readonly float $ratio,
        #[Node(default: false)]
        public readonly bool $debug,
        public readonly ?string $dsn,
        #[Node(default: Mode::Fast)]
        public readonly Mode $mode,
        #[Node(singular: 'host', default: ['localhost'])]
        public readonly array $hosts,
        #[Node(default: ['ttl' => 60])]
        public readonly CacheConfig $cache,
        public readonly ?LoggerConfig $logger,
        #[Node(enabledByDefault: true)]
        public readonly ?CacheConfig $secondaryCache,
        #[Node(default: 80)]
        public readonly int|string $port,
        #[Node(singular: 'client', keyAttribute: 'name')]
        public readonly array $clients = [],
        public readonly array $fallbackModes = [],
        public readonly array $ports = [],
        public readonly array $extra = [],
    ) {
        if ('' === trim($apiKey)) {
            throw new \InvalidArgumentException('The API key cannot be blank.');
        }
    }
}
