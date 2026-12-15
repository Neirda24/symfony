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

final class MailboxConfig
{
    public function __construct(
        public readonly string $address,
        #[Node(default: 100)]
        public readonly int $quota,
    ) {
    }

    /**
     * States the members to set, and leaves the other ones to the configurations this one is merged with.
     *
     * @return Partial<self>
     */
    public static function with(
        string|ParamConfigurator|NotSet $address = NotSet::Value,
        int|ParamConfigurator|NotSet $quota = NotSet::Value,
    ): Partial {
        return Partial::of(self::class, ...get_defined_vars());
    }
}
