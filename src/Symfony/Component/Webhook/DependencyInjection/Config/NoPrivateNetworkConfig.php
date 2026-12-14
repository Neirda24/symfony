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
}
