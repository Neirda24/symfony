<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping;

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\Config\Definition\Mapping\NotSet;
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Loader\ParamConfigurator;

final class ReformattedConfig
{
    /**
     * @param list<string>|null $tags
     */
    public function __construct(
        #[Node(min: 1)]
        public readonly int $workers = 1,
        public readonly ?string $dsn = null,
        public readonly ?array $tags = null,
    ) {
    }

    /**
     * States the members to set, and leaves the other ones to the configurations this one is merged with.
     *
     * @param int<1,max>|ParamConfigurator|NotSet $workers
     * @param list<string>|NotSet|null           $tags
     * @return Partial<self>
     */
    public static function with(
        int|ParamConfigurator|NotSet $workers = NotSet::Value, // the order of a union is a matter of style
        string|ParamConfigurator|NotSet|null $dsn = NotSet::Value,
        array|NotSet|null $tags = NotSet::Value
    ): Partial
    {
        return Partial::of(self::class, ...get_defined_vars());
    }
}
