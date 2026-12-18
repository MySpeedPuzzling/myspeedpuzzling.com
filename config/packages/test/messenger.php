<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use SpeedPuzzling\Web\Message\PrepareDigestEmailForPlayer;
use SpeedPuzzling\Web\Message\SendPlayerContentDigest;

return App::config([
    'framework' => [
        'messenger' => [
            'transports' => [
                'async' => [
                    'dsn' => 'in-memory://',
                ],
                'content_digest_emails' => [
                    'dsn' => 'in-memory://',
                ],
                // The spreadsheet import's queue - in memory, so tests see what was queued and run handlers directly
                'imports' => [
                    'dsn' => 'in-memory://',
                ],
                // The analytics studio's prediction warm - in memory, tests see what was queued
                'analytics_studio' => [
                    'dsn' => 'in-memory://',
                ],
                // The time-lapse worker's queue - in memory, tests see the render queued and run the handler directly
                'timelapse' => [
                    'dsn' => 'in-memory://',
                ],
            ],
            'routing' => [
                PrepareDigestEmailForPlayer::class => 'sync',
                // Queued (in memory) so tests see the run's delays; the handler is tested directly
                SendPlayerContentDigest::class => 'content_digest_emails',
            ],
        ],
    ],
]);
