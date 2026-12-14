<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Kernel;

/**
 * Declares on a kernel a configuration of the application with a class, whose instance is registered as a service.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final class AppConfig
{
    /**
     * @param class-string $class The class that declares the configuration
     * @param string       $alias The key of the configuration in the config files
     */
    public function __construct(
        public string $class,
        public string $alias = 'app',
    ) {
    }
}
