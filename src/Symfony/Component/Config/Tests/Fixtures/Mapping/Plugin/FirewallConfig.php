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
use Symfony\Component\Config\Definition\Mapping\NotSet;
use Symfony\Component\Config\Definition\Mapping\Partial;

final class FirewallConfig
{
    /**
     * @param array<string, AuthenticatorConfigInterface> $authenticators
     */
    public function __construct(
        public readonly string $pattern,
        public readonly ?string $provider = null,
        #[Node(types: AuthenticatorConfigInterface::class, inline: true)]
        public readonly array $authenticators = [],
    ) {
    }

    /**
     * @return Partial<self>
     */
    public static function with(
        string|NotSet $pattern = NotSet::Value,
        string|null|NotSet $provider = NotSet::Value,
        AuthenticatorConfigInterface|Partial ...$authenticators,
    ): Partial {
        return Partial::of(self::class, ...get_defined_vars());
    }
}
