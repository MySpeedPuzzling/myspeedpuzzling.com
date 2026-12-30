<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\SamePuzzle;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\JustAddedPuzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * When a player may join a puzzle they just added with the older one that has its barcode - and everything that calls for a
 * moderator. Each case changes one thing of a pair that may be joined, and is taken back.
 */
final class JustAddedPuzzleTest extends KernelTestCase
{
    use JustAddedPuzzleSeeding;

    private Connection $database;
    private JustAddedPuzzle $justAddedPuzzle;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->justAddedPuzzle = self::getContainer()->get(JustAddedPuzzle::class);
        $this->seedJustAddedPuzzle($this->database);
    }

    public function testTheRecordsThemselves(): void
    {
        self::assertSame([], $this->reasons(), 'control: added a moment ago, nothing on it');

        $player = PlayerFixture::PLAYER_REGULAR;
        $admin = PlayerFixture::PLAYER_ADMIN;
        $trefl = ManufacturerFixture::MANUFACTURER_TREFL;
        $cases = [
            "UPDATE puzzle SET added_by_user_id = '$admin' WHERE id = :new" => ['not just added by this player'],
            "UPDATE puzzle SET added_at = added_at - INTERVAL '49 hours' WHERE id = :new" => ['not just added by this player'],
            "UPDATE puzzle SET added_at = added_at - INTERVAL '47 hours' WHERE id = :new" => [],
            "UPDATE puzzle SET added_at = NULL WHERE id = :new" => ['not just added by this player'],
            "UPDATE puzzle SET added_at = NULL WHERE id = :older" => [],
            "UPDATE puzzle SET added_at = (SELECT added_at FROM puzzle WHERE id = :new) + INTERVAL '1 second' WHERE id = :older" => ['the other puzzle is not the older one'],
            "UPDATE puzzle SET approved = false WHERE id = :older" => ['the older puzzle is not approved'],
            "UPDATE puzzle SET approved = true WHERE id = :new" => [],
            "UPDATE puzzle SET ean = '5900511101010' WHERE id = :new" => ['the new puzzle has a barcode'],
            "UPDATE puzzle SET ean = '' WHERE id = :new" => [],
            "UPDATE puzzle SET manufacturer_id = '$trefl' WHERE id = :new" => ['another brand'],
            "UPDATE puzzle SET manufacturer_id = NULL WHERE id IN (:new, :older)" => ['another brand'],
            "UPDATE puzzle SET pieces_count = 299 WHERE id = :new" => ['another number of pieces'],
            "UPDATE puzzle SET image = 'new.jpg' WHERE id = :new" => ['only the new puzzle has a picture'],
            "UPDATE puzzle SET image = id || '.jpg' WHERE id IN (:new, :older)" => [],
            "UPDATE puzzle SET identification_number = '12345' WHERE id = :new" => ['only the new puzzle has a brand code'],
            "UPDATE puzzle SET identification_number = '12345' WHERE id IN (:new, :older)" => [],
            "UPDATE puzzle SET hide_until = added_at + INTERVAL '1 day' WHERE id = :new" => ['a puzzle or its picture is hidden'],
            "UPDATE puzzle SET hide_image_until = (SELECT added_at + INTERVAL '1 day' FROM puzzle WHERE id = :new) WHERE id = :older" => ['a puzzle or its picture is hidden'],
            "UPDATE puzzle SET hide_until = added_at - INTERVAL '1 day' WHERE id = :new" => [],
            "INSERT INTO puzzle_artist SELECT * FROM jsonb_populate_record(NULL::puzzle_artist, (SELECT to_jsonb(a) || jsonb_build_object('puzzle_id', :new::text) FROM puzzle_artist a LIMIT 1))" => ['only the new puzzle has an artist'],
            // The barcode names exactly one other puzzle, a hidden one counts
            "UPDATE puzzle SET search_codes = (SELECT search_codes FROM puzzle WHERE id = :older) WHERE id = '" . PuzzleFixture::PUZZLE_9000 . "'" => ['the barcode is not on exactly this one puzzle'],
            "UPDATE puzzle SET search_codes = (SELECT search_codes FROM puzzle WHERE id = :older), hide_until = TIMESTAMP '2999-01-01' WHERE id = '" . PuzzleFixture::PUZZLE_9000 . "'" => ['the barcode is not on exactly this one puzzle'],
            "UPDATE puzzle SET search_codes = '' WHERE id = :older" => ['the barcode is not on exactly this one puzzle'],
        ];

        foreach ($cases as $change => $expected) {
            self::assertSame($expected, $this->reasonsAfter($change), $change);
        }

        self::assertNotSame([], $this->justAddedPuzzle->needsModeratorBecause(self::NEW_PUZZLE, self::NEW_PUZZLE, $player, PuzzleFixture::EAN_PUZZLE_300));
        self::assertNotSame([], $this->justAddedPuzzle->needsModeratorBecause(self::NEW_PUZZLE, Uuid::uuid7()->toString(), $player, PuzzleFixture::EAN_PUZZLE_300));
        self::assertNotSame([], $this->justAddedPuzzle->needsModeratorBecause(self::NEW_PUZZLE, PuzzleFixture::PUZZLE_300, $player, 'no barcode'));
    }

    /**
     * A row of the fixtures is put on the new puzzle, table by table: each calls for a moderator, by its own column.
     */
    public function testARowOfAnyTableCallsForAModerator(): void
    {
        $empty = [];

        foreach (JustAddedPuzzle::ATTACHED as $column => $condition) {
            if ($condition === false) {
                continue;
            }

            [$table, $name] = explode('.', $column);
            // The player's own rows are fine, and so is a puzzle's approval
            $hasPlayer = str_contains($condition, 'x.player_id');
            $which = match (true) {
                $table === 'puzzle_moderation_decision' => "WHERE action <> 'puzzle_approved'",
                $hasPlayer => "WHERE player_id IS DISTINCT FROM '" . PlayerFixture::PLAYER_REGULAR . "'",
                default => '',
            };
            $type = $this->database->fetchOne('SELECT data_type FROM information_schema.columns WHERE table_name = ? AND column_name = ?', [$table, $name]);
            $value = $type === 'uuid' ? ':new::uuid' : 'CAST(jsonb_build_array(:new::text) AS ' . (is_string($type) ? $type : 'jsonb') . ')';

            if ($this->database->fetchOne("SELECT COUNT(*) FROM $table $which") === 0) {
                $empty[] = $column;

                continue;
            }

            self::assertContains($column, $this->reasonsAfter("UPDATE $table SET $name = $value WHERE ctid = (SELECT ctid FROM $table $which LIMIT 1)"), $column);
        }

        // Without a row in the fixtures: their statement ran above in every case, their rule is the plain "any row".
        // Two have cases of their own below
        foreach (array_diff($empty, ['hidden_result.puzzle_id', 'puzzle_moderation_decision.puzzle_id']) as $column) {
            self::assertContains(JustAddedPuzzle::ATTACHED[$column], ['TRUE', 'x.id <> :mergeRequestId', 'x.player_id <> :playerId'], $column . ' has a rule of its own: a fixture is missing');
        }
    }

    public function testThePlayersOwnThingsMayComeAlong(): void
    {
        $own = "player_id = '" . PlayerFixture::PLAYER_REGULAR . "'";
        $older = "'" . PuzzleFixture::PUZZLE_300 . "'";
        $player = PlayerFixture::PLAYER_REGULAR;
        $other = PlayerFixture::PLAYER_ADMIN;
        $hidden = static fn (string $puzzle, string $members, string $of = PlayerFixture::PLAYER_REGULAR): string => "INSERT INTO hidden_result (id, player_id, puzzle_id, member_player_ids, kind, payload, release_at, status, created_at) VALUES ('018d0003-0000-0000-0000-0000000009b1', '$of', $puzzle, '$members', 'finished', '{}', TIMESTAMP '2999-01-01', 'waiting', TIMESTAMP '2026-10-01')";
        $decided = static fn (string $action): string => "INSERT INTO puzzle_moderation_decision (id, action, decided_at, source, puzzle_id) VALUES ('018d0003-0000-0000-0000-0000000009b3', '$action', TIMESTAMP '2026-10-01', 'admin_ui', :new)";
        $viewer = static fn (string $collection, string $level): string => "INSERT INTO collection_viewer (id, owner_id, viewer_id, collection_id, level, added_at) VALUES ('018d0003-0000-0000-0000-0000000009b2', '$player', '$other', $collection, '$level', TIMESTAMP '2026-10-01')";
        $intoMainCollection = "WITH item AS (UPDATE collection_item SET puzzle_id = :new WHERE id = (SELECT id FROM collection_item WHERE $own AND collection_id IS NULL LIMIT 1)) ";

        foreach (
            [
            'a result alone' => ["UPDATE puzzle_solving_time SET puzzle_id = :new WHERE id = (SELECT id FROM puzzle_solving_time WHERE $own AND puzzling_team_id IS NULL LIMIT 1)", []],
            'a result with somebody who has an account' => ["UPDATE puzzle_solving_time SET puzzle_id = :new WHERE id = (SELECT t.id FROM puzzle_solving_time t JOIN puzzling_team_member m ON m.team_id = t.puzzling_team_id WHERE t.$own AND m.player_id <> t.player_id LIMIT 1)", ['puzzle_solving_time.puzzle_id']],
            'in their collection' => ["UPDATE collection_item SET puzzle_id = :new WHERE id = (SELECT id FROM collection_item WHERE $own AND collection_id IS NULL LIMIT 1)", []],
            'on their wishlist' => ["UPDATE wish_list_item SET puzzle_id = :new WHERE id = (SELECT id FROM wish_list_item WHERE $own LIMIT 1)", []],
            'a result on the older one' => ["UPDATE puzzle_solving_time SET puzzle_id = $older WHERE id = (SELECT id FROM puzzle_solving_time WHERE $own LIMIT 1)", ['a result on the older puzzle']],
            'somebody else saved a result with them on the older one' => ["UPDATE puzzle_solving_time SET puzzle_id = $older, player_id = '$other' WHERE id = (SELECT t.id FROM puzzle_solving_time t JOIN puzzling_team_member m ON m.team_id = t.puzzling_team_id WHERE m.$own LIMIT 1)", ['a result on the older puzzle']],
            'a hidden result' => [$hidden(':new', '["' . $player . '"]'), []],
            'a hidden result with somebody' => [$hidden(':new', '["' . $player . '", "' . $other . '"]'), ['hidden_result.puzzle_id']],
            'a hidden result of somebody' => [$hidden(':new', '[]', $other), ['hidden_result.puzzle_id']],
            'a hidden result on the older one' => [$hidden(':older', '[]'), ['a hidden result on the older puzzle']],
            'a hidden result of somebody with them on the older one' => [$hidden(':older', '["' . $player . '"]', $other), ['a hidden result on the older puzzle']],
            'approved by a moderator' => [$decided('puzzle_approved'), []],
            'edited by a moderator' => [$decided('puzzle_edited'), ['puzzle_moderation_decision.puzzle_id']],
            'in a collection somebody sees' => [$intoMainCollection . $viewer('NULL', 'see'), []],
            'in a collection somebody adds to' => [$intoMainCollection . $viewer('NULL', 'add'), ['collection_item.puzzle_id']],
            'the older one on their wishlist only' => ["UPDATE wish_list_item SET puzzle_id = $older WHERE id = (SELECT id FROM wish_list_item WHERE $own LIMIT 1)", []],
            ] as $what => [$change, $expected]
        ) {
            self::assertSame($expected, $this->reasonsAfter($change), $what);
        }

        foreach (['collection_item' => 'both puzzles in one collection', 'wish_list_item' => 'both puzzles on the wishlist'] as $table => $reason) {
            $collection = $table === 'collection_item' ? 'AND collection_id IS NULL' : '';
            self::assertGreaterThan(1, $this->database->fetchOne("SELECT COUNT(*) FROM $table WHERE $own $collection"), 'control');
            self::assertSame([$reason], $this->reasonsAfter(<<<SQL
WITH two AS (SELECT id, row_number() OVER (ORDER BY id) AS n FROM $table WHERE $own $collection LIMIT 2)
UPDATE $table SET puzzle_id = CASE two.n WHEN 1 THEN :new::uuid ELSE $older::uuid END FROM two WHERE two.id = $table.id
SQL), $reason);
        }
    }

    /**
     * @return list<string>
     */
    private function reasonsAfter(string $change): array
    {
        $this->database->executeStatement('SAVEPOINT one_case');
        $ids = array_filter(
            ['new' => self::NEW_PUZZLE, 'older' => PuzzleFixture::PUZZLE_300],
            static fn (string $name): bool => str_contains($change, ':' . $name),
            ARRAY_FILTER_USE_KEY,
        );
        self::assertGreaterThan(0, $this->database->executeStatement($change, $ids), 'control: something changed - ' . $change);

        try {
            return $this->reasons();
        } finally {
            $this->database->executeStatement('ROLLBACK TO SAVEPOINT one_case');
        }
    }

    /**
     * @return list<string>
     */
    private function reasons(): array
    {
        return $this->justAddedPuzzle->needsModeratorBecause(self::NEW_PUZZLE, PuzzleFixture::PUZZLE_300, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_PUZZLE_300);
    }
}
