<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin;

use Symfony\Component\Config\Definition\Attribute\Node;

final class SecurityConfig
{
    /**
     * @param array<string, UserProviderConfigInterface> $providers
     * @param array<string, FirewallConfig>              $firewalls
     */
    public function __construct(
        #[Node(types: UserProviderConfigInterface::class)]
        public readonly array $providers = [],
        public readonly array $firewalls = [],
    ) {
    }
}
