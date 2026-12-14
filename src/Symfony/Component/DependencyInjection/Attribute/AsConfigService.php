<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Attribute;

/**
 * Registers a configuration class, at the root or in an object member of a typed configuration, as a private service named after it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AsConfigService
{
}
