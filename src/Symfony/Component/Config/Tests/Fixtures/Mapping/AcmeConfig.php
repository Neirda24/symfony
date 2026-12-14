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
        #[Node(min: 1, max: 120)]
        public readonly int $timeout = 30,
        public readonly float $ratio = 0.5,
        public readonly bool $debug = false,
        public readonly ?string $dsn = null,
        public readonly Mode $mode = Mode::Fast,
        #[Node(singular: 'host')]
        public readonly array $hosts = ['localhost'],
        public readonly CacheConfig $cache = new CacheConfig(ttl: 60),
        public readonly ?LoggerConfig $logger = null,
        public readonly ?CacheConfig $secondaryCache = new CacheConfig(),
        #[Node(singular: 'client', keyAttribute: 'name')]
        public readonly array $clients = [],
        public readonly array $fallbackModes = [],
        public readonly array $ports = [],
        public readonly array $extra = [],
        public readonly int|string $port = 80,
    ) {
        if ('' === trim($apiKey)) {
            throw new \InvalidArgumentException('The API key cannot be blank.');
        }
    }
}
