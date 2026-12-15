<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Attribute;

/**
 * Marks a public static method of a configuration class that checks the members named by its parameters, once their values are known.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class Validate
{
}
