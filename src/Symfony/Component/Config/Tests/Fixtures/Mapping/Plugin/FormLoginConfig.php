<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin;

final class FormLoginConfig implements AuthenticatorConfigInterface
{
    public function __construct(
        public readonly string $checkPath = '/login_check',
        public readonly string $usernameParameter = '_username',
    ) {
    }
}
