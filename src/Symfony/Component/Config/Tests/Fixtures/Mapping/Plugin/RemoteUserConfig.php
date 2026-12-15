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

final class RemoteUserConfig implements AuthenticatorConfigInterface
{
    public function __construct(
        public readonly ?string $provider,
        #[Node(default: 'REMOTE_USER')]
        public readonly string $user,
    ) {
    }
}
