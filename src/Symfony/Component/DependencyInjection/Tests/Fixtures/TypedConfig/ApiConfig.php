<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig;

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class ApiConfig
{
    /**
     * @param array<string, MirrorConfig> $mirrors
     */
    public function __construct(
        #[Node(default: 'https://example.com')]
        public readonly string $url,
        #[Node(default: 443)]
        public readonly int|string $port,
        #[Node(default: Protocol::Https)]
        public readonly Protocol $protocol,
        public readonly ?RetryConfig $retry,
        public readonly array $mirrors = [],
    ) {
    }
}
