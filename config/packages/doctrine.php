<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Doctrine\DBAL\Types\DateTimeUtcImmutableType;
use Doctrine\DBAL\Types\Types;
use Ramsey\Uuid\Doctrine\UuidType;
use SpeedPuzzling\Web\Services\Doctrine\CustomIndexFilteringSchemaManagerFactory;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Doctrine\EstimatesLineUpPeopleDoctrineType;
use SpeedPuzzling\Web\Doctrine\GeneratedRoundNameDoctrineType;
use SpeedPuzzling\Web\Doctrine\HalfvecDoctrineType;
use SpeedPuzzling\Web\Doctrine\JsonbObjectArrayDoctrineType;
use SpeedPuzzling\Web\Doctrine\LapsArrayDoctrineType;
use SpeedPuzzling\Web\Doctrine\PuzzlersGroupDoctrineType;
use SpeedPuzzling\Web\Doctrine\SellSwapListSettingsDoctrineType;

return App::config([
    'doctrine' => [
        'dbal' => [
            'url' => '%env(resolve:DATABASE_URL)%',
            // Close idle connections after 5 minutes to prevent stale connection hangs in FrankenPHP worker mode
            'idle_connection_ttl' => 300,
            'types' => [
                'uuid' => UuidType::class,
                JsonbObjectArrayDoctrineType::NAME => JsonbObjectArrayDoctrineType::class,
                EstimatesLineUpPeopleDoctrineType::NAME => EstimatesLineUpPeopleDoctrineType::class,
                GeneratedRoundNameDoctrineType::NAME => GeneratedRoundNameDoctrineType::class,
                LapsArrayDoctrineType::NAME => LapsArrayDoctrineType::class,
                PuzzlersGroupDoctrineType::NAME => PuzzlersGroupDoctrineType::class,
                SellSwapListSettingsDoctrineType::NAME => SellSwapListSettingsDoctrineType::class,
                // pgvector's halfvec(N) (puzzle_embedding) - list<float> in PHP
                HalfvecDoctrineType::NAME => HalfvecDoctrineType::class,
                // datetime_immutable behaves as DBAL's datetime_utc_immutable: every timestamp is stored as UTC wall time,
                // whatever zone the object had, and read back as UTC (docs/features/time-and-clock/README.md, R3). Same SQL
                // type - no schema change, no entity mapping touched
                Types::DATETIME_IMMUTABLE => DateTimeUtcImmutableType::class,
            ],
            // The database type pgvector's columns read back as (schema introspection: migrations:diff, schema:validate)
            'mapping_types' => [
                'halfvec' => HalfvecDoctrineType::NAME,
            ],
            // Note: schema_filter removed - using custom RegexSchemaAssetFilter service instead
            // to avoid DBAL deprecation warning (see src/Doctrine/RegexSchemaAssetFilter.php)
            'schema_manager_factory' => CustomIndexFilteringSchemaManagerFactory::class,
        ],
        'orm' => [
            'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
            'auto_mapping' => true,
            'dql' => [
                'string_functions' => [
                    'AMONG_UUIDS' => AmongUuidsFunction::class,
                ],
            ],
            'mappings' => [
                'SpeedPuzzling' => [
                    'type' => 'attribute',
                    'dir' => '%kernel.project_dir%/src/Entity',
                    'prefix' => 'SpeedPuzzling\\Web\\Entity',
                ],
            ],
        ],
    ],
]);
