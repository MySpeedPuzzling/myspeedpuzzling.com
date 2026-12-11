<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PostgreSQLSchemaManager;

/**
 * Hides the `custom_*` indexes from Doctrine (.claude/rules/database.md) and reads pgvector's `halfvec(N)` back with its
 * dimension (HalfvecDoctrineType).
 */
final class CustomIndexFilteringPostgreSQLSchemaManager extends PostgreSQLSchemaManager
{
    private const string CUSTOM_INDEX_PREFIX = 'custom_';

    public function __construct(Connection $connection, PostgreSQLPlatform $platform)
    {
        parent::__construct($connection, $platform);
    }

    /**
     * DBAL reads a length only for (var)char columns - a `halfvec(1152)` would read back as `halfvec` and every diff would
     * want to alter it. The dimension is in the column's complete type (`format_type()`).
     *
     * @param array<string, mixed> $tableColumn
     */
    protected function _getPortableTableColumnDefinition(array $tableColumn): Column // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- DBAL's name
    {
        $column = parent::_getPortableTableColumnDefinition($tableColumn);

        if ($column->getTypeName() !== HalfvecDoctrineType::NAME) {
            return $column;
        }

        $tableColumn = array_change_key_case($tableColumn, CASE_LOWER);
        $completeType = $tableColumn['complete_type'] ?? null;

        if (!is_string($completeType) || preg_match('/^halfvec\((\d+)\)$/', $completeType, $matches) !== 1) {
            return $column;
        }

        $withLength = $column->edit()->setLength((int) $matches[1])->create();
        // The same call the parent makes on the column it builds - a rebuilt column would lose it
        $withLength->setTypeProvider($this->connection->getConfiguration()->getTypeProvider()); // @phpstan-ignore method.internal (the parent sets it on every column it reads)

        return $withLength;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function fetchIndexColumns(string $databaseName, null|string $tableName = null): array
    {
        $indexColumns = parent::fetchIndexColumns($databaseName, $tableName);

        return array_values(array_filter(
            $indexColumns,
            static function (array $row): bool {
                $indexName = $row['relname'] ?? '';

                if (!is_string($indexName)) {
                    return true;
                }

                return !str_starts_with(strtolower($indexName), self::CUSTOM_INDEX_PREFIX);
            }
        ));
    }
}
