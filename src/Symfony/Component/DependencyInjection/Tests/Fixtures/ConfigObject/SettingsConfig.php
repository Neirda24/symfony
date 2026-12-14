<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject;

use Symfony\Component\Config\Definition\Attribute\Node;

final class SettingsConfig
{
    /**
     * @param array<string, MailboxConfig> $mailboxes
     */
    public function __construct(
        #[Node(info: 'The address that the users write to.')]
        public readonly string $supportEmail,
        #[Node(min: 1, max: 200)]
        public readonly int $itemsPerPage = 20,
        #[Node(keyAttribute: 'name')]
        public readonly array $mailboxes = [],
    ) {
    }
}
