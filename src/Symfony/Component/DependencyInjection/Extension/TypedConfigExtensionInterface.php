<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Extension;

/**
 * Receives the configuration in a public loadConfig(AcmeConfig $config, ContainerConfigurator|ContainerBuilder ...) method, which PHP forbids to declare here.
 */
interface TypedConfigExtensionInterface
{
}
