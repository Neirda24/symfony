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

final class TreeDefaultsConfig
{
    public static bool $formInstalled = true;

    public function __construct(
        #[Node(default: '%kernel.debug%')]
        public readonly bool $debug,
        #[Node(enabledByDefault: 'isFormInstalled')]
        public readonly ?CacheConfig $form = null,
        #[Node(listOf: 'string', deepMerging: false)]
        public readonly array $hosts = ['localhost'],
    ) {
    }

    private static function isFormInstalled(): bool
    {
        return self::$formInstalled;
    }
}
