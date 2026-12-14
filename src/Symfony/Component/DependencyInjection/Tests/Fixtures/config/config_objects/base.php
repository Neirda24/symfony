<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\MailboxConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConfig;

return new SettingsConfig(
    supportEmail: 'help@example.com',
    mailboxes: ['sales' => new MailboxConfig('sales@example.com')],
);
