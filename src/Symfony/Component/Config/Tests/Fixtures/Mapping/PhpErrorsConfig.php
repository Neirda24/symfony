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

/**
 * A copy of the "php_errors" section of FrameworkBundle.
 */
final class PhpErrorsConfig
{
    public function __construct(
        #[Node(
            info: 'Use the application logger instead of the PHP logger for logging PHP errors.',
            example: '"true" to use the default configuration: log all errors. "false" to disable. An integer bit field of E_* constants, or an array mapping E_* constants to log levels.',
            resolvesAtCompileTime: true,
            default: true,
        )]
        public readonly bool|int|array|null $log,
        #[Node(info: 'Throw PHP errors as \ErrorException instances. Enabled by default when debug is enabled.', resolvesAtCompileTime: true)]
        public readonly ?bool $throw,
    ) {
    }
}
