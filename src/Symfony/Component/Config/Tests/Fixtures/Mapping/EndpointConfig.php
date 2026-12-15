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

use Symfony\Component\Config\Definition\Attribute\Validate;

final class EndpointConfig
{
    public function __construct(
        public readonly string $url,
    ) {
    }

    #[Validate]
    public static function checkUrl(string $url): void
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \InvalidArgumentException(\sprintf('The URL "%s" does not use HTTPS.', $url));
        }
    }
}
