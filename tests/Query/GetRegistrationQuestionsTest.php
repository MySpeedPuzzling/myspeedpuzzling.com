<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft as Draft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft as Option;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset as Preset;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The pages ask what the handlers then read (docs/features/competitions-management/registration.md "Own questions"): the
 * statement and the entity make the same question, and both ask the same people.
 */
final class GetRegistrationQuestionsTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000c2';

    /** @return iterable<string, array{bool}> */
    public static function ways(): iterable
    {
        yield 'to the event' => [false];
        yield 'to rounds' => [true];
    }

    #[DataProvider('ways')]
    public function testThePageAndTheHandlerAskTheSame(bool $byRound): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, team_size) SELECT ?, competition_id, 'Teams', 60, starts_at + INTERVAL '1 day', 'team', 4 FROM competition_round WHERE id = ?",
            [self::PAIRS, self::ROUND],
        );
        $database->executeStatement("UPDATE competition SET registration_managed = true, registration_by_round = ?, date_from = '2026-12-13', date_to = NULL WHERE id = ?", [$byRound ? 'true' : 'false', self::EVENT]);
        $get = self::getContainer()->get(GetRegistrationQuestions::class);
        $event = fn () => self::getContainer()->get(GetCompetitionEvents::class)->byId(self::EVENT);
        $before = $event();

        // Without questions nothing looks for them
        /** @var DebugDataHolder $log */
        $log = self::getContainer()->get('doctrine.debug_data_holder');
        $log->reset();
        self::assertNull($get->forSomebodyNew($before));
        self::assertNull($get->forParticipant($before, self::EVENT));
        self::assertSame([], $log->getData());

        $this->ask(Kind::OneOfList, new Draft(isRequired: true, options: [new Option('S'), new Option('M')]), Preset::ShirtSize);
        $this->ask(Kind::ShortText, new Draft('Where from?', 'In a few words', onlyChosenRounds: true, roundIds: [self::ROUND], mayStayOpen: false));
        $this->ask(Kind::People, new Draft('Who comes along?', maxPeople: 4));
        $this->ask(Kind::PairOrTeam, new Draft(asksTeamName: true, asksPeople: true, roundIds: [self::PAIRS]));
        $aside = $this->ask(Kind::YesNo, new Draft('Dinner?'));
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PutRegistrationQuestionAside(self::EVENT, $aside));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $questions = static fn (array $asked): array => array_map(static fn (RegistrationQuestionAsked $one): object => $one->question, $asked);
        $entities = self::getContainer()->get(CompetitionRegistrationQuestionRepository::class)->ofCompetition(self::EVENT);
        $read = $get->ofCompetition(self::EVENT);
        self::assertEquals(array_map(static fn (CompetitionRegistrationQuestion $one): object => $one->question(), $entities), $questions($read));
        self::assertSame(array_keys($entities), array_keys($read));

        $competition = self::getContainer()->get(CompetitionRepository::class)->get(self::EVENT);
        $page = $get->forSomebodyNew($event());
        self::assertNotNull($page);

        foreach ([[], [self::ROUND], [self::PAIRS], [self::ROUND, self::PAIRS]] as $rounds) {
            $handler = self::getContainer()->get(RegistrationOwnQuestions::class)->askedOf($competition, $rounds);
            self::assertSame(array_keys($handler), array_keys($page->askedWith($rounds)), implode(', ', $rounds));
            self::assertArrayNotHasKey($aside, $handler);
        }
    }

    private function ask(Kind $kind, Draft $draft, null|Preset $preset = null): string
    {
        $id = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddRegistrationQuestion(self::EVENT, $id, $kind, $draft, $preset));

        return $id->toString();
    }
}
