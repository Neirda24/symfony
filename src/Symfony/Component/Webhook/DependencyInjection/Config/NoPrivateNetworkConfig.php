<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\DependencyInjection\Config;

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Definition\Mapping\NotSet;
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Loader\ParamConfigurator;

/**
 * The "no_private_network" section of the WebhookBundle configuration.
 *
 * @internal
 */
final class NoPrivateNetworkConfig
{
    /**
     * @param list<string>|null $subnets
     * @param list<string>      $allowList
     */
    public function __construct(
        #[Node(info: 'Subnets in CIDR notation to consider private. Defaults to the standard private subnets.', acceptAndWrap: ['string'])]
        public readonly ?array $subnets = null,
        #[Node(info: 'IPs or subnets in CIDR notation to send to even when they match the private subnets.', acceptAndWrap: ['string'])]
        public readonly array $allowList = [],
    ) {
    }

    /**
     * States the members to set, and leaves the other ones to the configurations this one is merged with.
     *
     * @param list<string>|string|ParamConfigurator|null|NotSet $subnets
     * @param list<string>|string|ParamConfigurator|NotSet $allowList
     *
     * @return Partial<self>
     */
    public static function with(
        array|string|ParamConfigurator|null|NotSet $subnets = NotSet::Value,
        array|string|ParamConfigurator|NotSet $allowList = NotSet::Value,
    ): Partial {
        return Partial::of(self::class, ...get_defined_vars());
    }
}
