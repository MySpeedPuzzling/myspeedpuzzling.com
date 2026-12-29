<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Doctrine;

use Doctrine\ORM\Query\AST\ASTException;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * `AMONG_UUIDS(IDENTITY(item.puzzle), :puzzleIds) = true` in DQL: `puzzle_id = ANY(CAST(? AS uuid[]))` - one parameter for any number of
 * ids, where `IN (:puzzleIds)` sends one each (PostgreSQL takes 65,535 in a statement). The parameter is self::listOf($ids).
 */
final class AmongUuidsFunction extends FunctionNode
{
    private null|Node $column = null;
    private null|Node $ids = null;

    /**
     * What is no plain UUID stays out: it matches nothing. Uuid::isValid() also takes "{…}" and "urn:uuid:…", which would break
     * the array.
     *
     * @param array<string> $uuids
     */
    public static function listOf(array $uuids): string
    {
        return '{' . implode(',', array_filter($uuids, static fn (string $uuid): bool => preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $uuid) === 1)) . '}';
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->column = $parser->StringPrimary();
        $parser->match(TokenType::T_COMMA);
        $this->ids = $parser->InputParameter();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    /**
     * @throws ASTException
     */
    public function getSql(SqlWalker $sqlWalker): string
    {
        $column = $this->column?->dispatch($sqlWalker);
        $ids = $this->ids?->dispatch($sqlWalker);

        return "({$column} = ANY(CAST({$ids} AS uuid[])))";
    }
}
