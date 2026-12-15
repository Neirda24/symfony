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
 * How the WebhookBundle parses the incoming webhooks of one type.
 *
 * @internal
 */
final class RoutingConfig
{
    public function __construct(
        #[Node(info: 'The id of the request parser service for this type of webhook; defaults to the generic parser of the component, which checks the signature scheme set in "signature_format".', cannotBeEmpty: true, resolvesAtCompileTime: true, default: 'webhook.request_parser')]
        public readonly string $service,
        #[Node(info: 'The secret used to verify incoming request signatures. It must be set in production: with an empty value, depending on the parser, requests from any sender are accepted or every request is rejected.', default: '')]
        public readonly string $secret,
    ) {
    }

    /**
     * States the members to set, and leaves the other ones to the configurations this one is merged with.
     *
     * @param non-empty-string|ParamConfigurator|NotSet $service
     *
     * @return Partial<self>
     */
    public static function with(
        string|ParamConfigurator|NotSet $service = NotSet::Value,
        string|ParamConfigurator|NotSet $secret = NotSet::Value,
    ): Partial {
        return Partial::of(self::class, ...get_defined_vars());
    }
}
