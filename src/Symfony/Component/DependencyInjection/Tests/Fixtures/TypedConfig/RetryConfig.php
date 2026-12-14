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

use Symfony\Component\DependencyInjection\Attribute\AsConfigService;

#[AsConfigService]
final class RetryConfig
{
    public int $max = 3;

    /**
     * @var list<int>
     */
    public array $codes = [503];
}
