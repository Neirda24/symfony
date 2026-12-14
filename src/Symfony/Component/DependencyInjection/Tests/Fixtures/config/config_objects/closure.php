<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConfig;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ConfigObject\SettingsConsumer;

return static function (ContainerConfigurator $container) {
    $container->config(
        SettingsConfig::with(supportEmail: 'help@example.com'),
        SettingsConfig::with(itemsPerPage: 5)->when('dev', 'test'),
        SettingsConfig::with(itemsPerPage: 100)->whenNot('test'),
    );

    $container->services()->set(SettingsConsumer::class)->autowire()->public();
};
