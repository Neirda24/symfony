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

final class WindowedConfig
{
    public readonly string $label;

    public function __construct(
        ComputedConfig $window,
        public readonly string $name = 'default',
    ) {
        $this->label = \sprintf('%s (%d ms)', $name, $window->milliseconds);
    }
}
