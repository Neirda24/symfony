<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\MailboxConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConfig;

return [
    SettingsConfig::with(
        itemsPerPage: env('ITEMS_PER_PAGE')->int(),
        mailboxes: ['sales' => MailboxConfig::with(quota: 500)],
    )->when('prod'),
    'app' => [
        'items_per_page' => 50,
    ],
    'when@test' => [
        'app' => ['mailboxes' => ['sales' => new MailboxConfig('test@example.com', 100)]],
    ],
];
