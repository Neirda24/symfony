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

use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class ApiConfig
{
    /**
     * @param array<string, MirrorConfig> $mirrors
     */
    public function __construct(
        public readonly string $url = 'https://example.com',
        public readonly int|string $port = 443,
        public readonly Protocol $protocol = Protocol::Https,
        public readonly ?RetryConfig $retry = null,
        public readonly array $mirrors = [],
    ) {
    }
}
