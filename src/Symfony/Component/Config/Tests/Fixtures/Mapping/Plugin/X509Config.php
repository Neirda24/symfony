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

use Symfony\Component\Config\Definition\Attribute\Node;

final class X509Config implements AuthenticatorConfigInterface
{
    public function __construct(
        #[Node(default: 'SSL_CLIENT_S_DN_Email')]
        public readonly string $user,
    ) {
    }
}
