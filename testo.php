<?php

declare(strict_types=1);

use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\Plugin\SuitePlugins;
use Testo\Application\Config\SuiteConfig;
use Testo\Bridge\Double\DoublePlugin;
use Testo\ErrorHandler\ErrorHandlerPlugin;

return new ApplicationConfig(
    src: ['src'],
    suites: [
        new SuiteConfig(
            name: 'php-hono',
            location: ['tests'],
            plugins: SuitePlugins::without(ErrorHandlerPlugin::class)->with(
                new ErrorHandlerPlugin(failOnError: true),
                new DoublePlugin(),
            ),
        ),
    ],
);
