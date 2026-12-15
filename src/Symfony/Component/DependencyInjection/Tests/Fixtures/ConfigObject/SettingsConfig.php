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
use Symfony\Component\Config\Definition\Mapping\NotSet;
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Loader\ParamConfigurator;

final class SettingsConfig
{
    /**
     * @param array<string, MailboxConfig> $mailboxes
     */
    public function __construct(
        #[Node(info: 'The address that the users write to.')]
        public readonly string $supportEmail,
        #[Node(min: 1, max: 200, default: 20)]
        public readonly int $itemsPerPage,
        #[Node(keyAttribute: 'name')]
        public readonly array $mailboxes = [],
    ) {
    }

    /**
     * States the members to set, and leaves the other ones to the configurations this one is merged with.
     *
     * @param int<1, 200>|ParamConfigurator|NotSet $itemsPerPage
     * @param array<string, MailboxConfig|Partial<MailboxConfig>|array<string, mixed>>|NotSet $mailboxes
     *
     * @return Partial<self>
     */
    public static function with(
        string|ParamConfigurator|NotSet $supportEmail = NotSet::Value,
        int|ParamConfigurator|NotSet $itemsPerPage = NotSet::Value,
        array|NotSet $mailboxes = NotSet::Value,
    ): Partial {
        return Partial::of(self::class, ...get_defined_vars());
    }
}
