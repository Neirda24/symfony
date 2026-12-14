<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\MailboxConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConfig;

return [
    'app' => [
        'items_per_page' => 50,
    ],
    'when@prod' => [
        Partial::of(SettingsConfig::class,
            itemsPerPage: env('ITEMS_PER_PAGE')->int(),
            mailboxes: ['sales' => Partial::of(MailboxConfig::class, quota: 500)],
        ),
    ],
    'when@test' => [
        'app' => ['mailboxes' => ['sales' => new MailboxConfig('test@example.com')]],
    ],
];
