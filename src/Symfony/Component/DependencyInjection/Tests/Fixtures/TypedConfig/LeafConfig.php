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
        public readonly bool $flag = false,
        #[Node(min: 1, max: 120)]
        public readonly int $timeout = 30,
        public readonly Protocol $protocol = Protocol::Https,
        public readonly \DateInterval $interval = new \DateInterval('PT1M'),
        public readonly string $region = 'eu',
        #[Node(cannotBeEmpty: true)]
        public readonly string $name = 'default',
    ) {
    }
}
