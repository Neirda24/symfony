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
 * How the WebhookBundle parses the incoming webhooks of one type.
 *
 * @internal
 */
final class RoutingConfig
{
    public function __construct(
        #[Node(info: 'The id of the request parser service for this type of webhook; defaults to the generic parser of the component, which checks the signature scheme set in "signature_format".', cannotBeEmpty: true, resolvesAtCompileTime: true)]
        public readonly string $service = 'webhook.request_parser',
        #[Node(info: 'The secret used to verify incoming request signatures. It must be set in production: with an empty value, depending on the parser, requests from any sender are accepted or every request is rejected.')]
        public readonly string $secret = '',
    ) {
    }
}
