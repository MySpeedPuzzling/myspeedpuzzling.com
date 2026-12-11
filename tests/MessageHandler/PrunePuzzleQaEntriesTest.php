<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\PruneDeletedResultComments;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The daily prune of deleted questions, answers and tips (PruneDeletedResultCommentsHandler, docs/features/home-feed/
 * phase-5-puzzle-qa.md "Edits, deletes, retention"): 30 days after a delete the text is erased - a question with live
 * answers stays as an empty tombstone, everything else is removed (a removed question takes its deleted answers with it,
 * also younger ones); nothing deleted less than 30 days ago is touched.
 */
final class PrunePuzzleQaEntriesTest extends KernelTestCase
{
    public function testDeletedEntriesArePrunedAfter30Days(): void
    {
        self::bootKernel();

        $tombstone = $this->entry('question', null, '31 days');
        $liveAnswer = $this->entry('answer', $tombstone, null);
        $removed = $this->entry('question', null, '31 days');
        $youngDeletedAnswer = $this->entry('answer', $removed, '5 days');
        $young = $this->entry('question', null, '10 days');
        $oldTip = $this->entry('tip', null, '31 days');
        $liveTip = $this->entry('tip', null, null);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PruneDeletedResultComments());

        self::assertSame('', $this->content($tombstone), 'a question with a live answer stays as an empty tombstone');
        self::assertSame('Text', $this->content($liveAnswer));
        self::assertNull($this->content($removed), 'a question without live answers is removed');
        self::assertNull($this->content($youngDeletedAnswer), 'its deleted answers go with it (ON DELETE CASCADE), also younger ones');
        self::assertSame('Text', $this->content($young), 'deleted 10 days ago - kept for moderation');
        self::assertNull($this->content($oldTip));
        self::assertSame('Text', $this->content($liveTip));
    }

    private function entry(string $kind, null|string $questionId, null|string $deletedAgo): string
    {
        $id = $this->db()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at, deleted_at, deleted_by)
            VALUES (gen_uuid_v7(), :kind, :puzzle, :player, :question, 'en', 'Text', " . TestClock::SQL_NOW . " - INTERVAL '40 days',
                CASE WHEN CAST(:ago AS TEXT) IS NULL THEN NULL ELSE " . TestClock::SQL_NOW . " - CAST(:ago AS INTERVAL) END,
                CASE WHEN CAST(:ago AS TEXT) IS NULL THEN NULL ELSE 'author' END)
            RETURNING id::text",
            ['kind' => $kind, 'puzzle' => PuzzleFixture::PUZZLE_1000_02, 'player' => PlayerFixture::PLAYER_REGULAR, 'question' => $questionId, 'ago' => $deletedAgo],
        );
        self::assertIsString($id);

        return $id;
    }

    private function content(string $id): null|string
    {
        $content = $this->db()->fetchOne('SELECT content FROM puzzle_qa_entry WHERE id = :id', ['id' => $id]);

        if ($content === false) {
            return null;
        }

        self::assertIsString($content);

        return $content;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
