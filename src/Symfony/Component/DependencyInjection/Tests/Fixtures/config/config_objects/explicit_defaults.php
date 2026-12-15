<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\MailboxConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConsumer;

return static function (ContainerConfigurator $container) {
    $container->extension('app', [
        'support_email' => 'help@example.com',
        'items_per_page' => 50,
        'mailboxes' => ['sales' => ['address' => 'sales@example.com', 'quota' => 500]],
    ]);
    // 20 and 100 are the defaults of the classes, written on purpose
    $container->extension('app', new SettingsConfig(
        supportEmail: 'help@example.com',
        itemsPerPage: 20,
        mailboxes: ['sales' => new MailboxConfig('sales@example.com', quota: 100)],
    ));
    $container->services()->set(SettingsConsumer::class)->autowire()->public();
};
