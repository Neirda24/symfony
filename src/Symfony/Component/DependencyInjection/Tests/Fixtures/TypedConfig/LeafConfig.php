<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Fixtures\TypedConfig;

use Symfony\Component\Config\Definition\Attribute\Node;
use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class LeafConfig
{
    /**
     * @param 'eu'|'us' $region
     */
    public function __construct(
        #[Node(default: false)]
        public readonly bool $flag,
        #[Node(min: 1, max: 120, default: 30)]
        public readonly int $timeout,
        #[Node(default: Protocol::Https)]
        public readonly Protocol $protocol,
        #[Node(default: 'PT1M')]
        public readonly \DateInterval $interval,
        #[Node(default: 'eu')]
        public readonly string $region,
        #[Node(cannotBeEmpty: true, default: 'default')]
        public readonly string $name,
    ) {
    }
}
