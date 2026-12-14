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

final class MailboxConfig
{
    public function __construct(
        public readonly string $address,
        public readonly int $quota = 100,
    ) {
    }
}
