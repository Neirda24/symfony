<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping\Messenger;

use Symfony\Component\Config\Definition\Attribute\Node;

/**
 * A message bus of MessengerBundle.
 */
final class BusConfig
{
    /**
     * @param list<string> $messages
     */
    public function __construct(
        #[Node(singular: 'message', info: 'The classes or interfaces of the messages the application can dispatch on this bus, any message when empty.', resolvesAtCompileTime: true, acceptAndWrap: ['string'], default: [])]
        public readonly array $messages,
        #[Node(info: 'Whether the application gets the exception of the failing handler instead of a HandlerFailedException when it dispatches a message.', resolvesAtCompileTime: true, default: false)]
        public readonly bool $unwrapExceptions,
    ) {
    }
}
