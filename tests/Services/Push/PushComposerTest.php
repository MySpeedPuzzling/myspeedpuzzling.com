<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Push;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RejectPuzzleChangeRequest;
use SpeedPuzzling\Web\Events\GroupSolvingTimeEdited;
use SpeedPuzzling\Web\MessageHandler\NotifyWhenGroupSolvingTimeEdited;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\NotificationFoldPeople;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PartnerKind;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every notification type composes a push in every locale (docs/features/mobile-apps/push-notifications.md): a text that
 * is no translation key, has no placeholder left and no markup, and a path on our site. The composer runs in the async
 * worker - a wrong key or route parameter would only show there.
 */
final class PushComposerTest extends KernelTestCase
{
    private const string ID = '018d0000-0000-7000-8000-0000000000aa';

    /**
     * @return iterable<string, array{NotificationType, string}>
     */
    public static function typesAndLocales(): iterable
    {
        foreach (NotificationType::cases() as $type) {
            if ($type === NotificationType::EventCommunityPhotosAdded || $type === NotificationType::PuzzleAnswerHelpful || $type === NotificationType::AdvanceRecordingSent || $type === NotificationType::AdvanceSolveAsked || $type === NotificationType::PuzzleChangeRequestAlreadyApplied || $type === NotificationType::PuzzleBoxChangeClosed || $type === NotificationType::PuzzleBoxSuggestionClosed || $type === NotificationType::TeammateLeft || $type === NotificationType::NamedAsTeammate || $type === NotificationType::WholeTeamCancelled || $type === NotificationType::WholeTeamHandedOver) {
                // In-app only (testARecordingToCheckIsNeverPushed, testEventCommunityPhotosAreNeverPushed, testAHelpfulMarkIsNeverPushed,
                // testSomebodyWhoLeftThePairIsNeverPushed, testASuggestionThePuzzleHasAlreadyIsNeverPushed, PuzzleBoxChangeReviewTest::testWhatClosesByItselfIsAQuietLine,
                // PuzzleBoxSuggestionNewsTest::testACardThatClosesByItself)
                continue;
            }

            foreach (PushComposer::LOCALES as $locale) {
                yield "{$type->value} {$locale}" => [$type, $locale];
            }
        }
    }

    #[DataProvider('typesAndLocales')]
    public function testEveryTypeComposesAPushInEveryLocale(NotificationType $type, string $locale): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);

        $message = $composer->forNotification(self::notification($type), self::ID, $locale);

        self::assertNotNull($message);
        self::assertSame(PushCategory::ofNotificationType($type), $message->category);
        self::assertStringStartsWith('/', $message->path);
        self::assertStringStartsNotWith('//', $message->path);
        self::assertNotSame('', trim($message->title));
        self::assertNotSame('', trim($message->body));

        foreach ([$message->title, $message->body] as $text) {
            self::assertDoesNotMatchRegularExpression('/%[a-z_]+%/', $text, 'a placeholder is left');
            self::assertDoesNotMatchRegularExpression('/<[a-z\/][^>]*>|&[a-z]+;/i', $text, 'markup is left');
            self::assertDoesNotMatchRegularExpression('/\b[a-z_]+\.[a-z_]+\.[a-z_.]+\b/', $text, 'a translation key is left');
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, list<string>, list<string>}>
     */
    public static function reactionsAndFaster(): iterable
    {
        foreach (PushComposer::LOCALES as $locale) {
            yield "applause named, alone {$locale}" => [$locale, ['reactionApplause' => 1, 'reactionNamedPlayerId' => self::ID, 'reactionNamedPlayerName' => 'Anna'], ['Anna', 'Night Sky'], []];
            yield "applause named + others {$locale}" => [$locale, ['reactionApplause' => 4, 'reactionNamedPlayerId' => self::ID, 'reactionNamedPlayerName' => 'Anna'], ['Anna', '3', 'Night Sky'], []];
            // A private applauder (or one blocked either way) reaches the composer without a name: a count only
            yield "applause anonymous {$locale}" => [$locale, ['reactionApplause' => 2], ['2', 'Night Sky'], ['Anna']];
            yield "faster, still ahead of the reader's best {$locale}" => [$locale, ['fasterYourSeconds' => 4000], ['Jane Example', '1:00:00', '1:06:40'], []];
            yield "faster, the reader has a newer best {$locale}" => [$locale, ['fasterYourSeconds' => 3000], ['Jane Example', '1:00:00'], ['50:00']];
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $present
     * @param list<string> $absent
     */
    #[DataProvider('reactionsAndFaster')]
    public function testReactionsAndFasterPushesInEveryLocale(string $locale, array $fields, array $present, array $absent): void
    {
        self::bootKernel();
        $type = array_key_exists('fasterYourSeconds', $fields) ? NotificationType::FasterThanYou : NotificationType::ResultReactions;
        $message = self::getContainer()->get(PushComposer::class)->forNotification(self::notification($type, extra: [...$fields, 'resultTimeId' => self::ID]), self::ID, $locale);

        self::assertNotNull($message);
        // The result detail (its localized path)
        self::assertStringEndsWith('/' . self::ID, $message->path);
        self::assertDoesNotMatchRegularExpression('/%[a-z_]+%|\{[a-z_]+\}/', $message->title . ' ' . $message->body, 'a placeholder is left');

        foreach ($present as $needle) {
            self::assertStringContainsString($needle, $message->body);
        }

        foreach ($absent as $needle) {
            self::assertStringNotContainsString($needle, $message->body);
        }

        // Never a " · " (Jan 2026-12-09)
        self::assertStringNotContainsString('·', $message->body);

        // "Faster" is titled by the puzzle - neutral, never race-first; a lock-screen slot per puzzle / per result
        if ($type === NotificationType::FasterThanYou) {
            self::assertSame('Night Sky', $message->title);
        }
    }

    /**
     * @return iterable<string, array{string, NotificationType, array<string, mixed>, list<string>, list<string>}>
     */
    public static function comments(): iterable
    {
        foreach (PushComposer::LOCALES as $locale) {
            yield "comment named {$locale}" => [$locale, NotificationType::ResultComments, ['commentCount' => 1, 'commentNamedPlayerId' => self::ID, 'commentNamedPlayerName' => 'Anna', 'commentText' => 'Lovely colours'], ['Anna', 'Lovely colours'], []];
            // A private commenter (or one blocked either way) reaches the composer without a name: "A puzzler"
            yield "comment anonymous {$locale}" => [$locale, NotificationType::ResultComments, ['commentCount' => 2, 'commentText' => 'Wow'], ['Wow'], ['Anna']];
            yield "comment without a text {$locale}" => [$locale, NotificationType::ResultComments, ['commentCount' => 3, 'commentNamedPlayerId' => self::ID, 'commentNamedPlayerName' => 'Anna'], ['Anna', 'Night Sky'], []];
            yield "reply named {$locale}" => [$locale, NotificationType::ResultCommentReplies, ['commentCount' => 1, 'commentNamedPlayerId' => self::ID, 'commentNamedPlayerName' => 'Anna', 'commentText' => 'Agreed', 'commentNewestId' => self::ID], ['Anna', 'Agreed'], []];
        }
    }

    /**
     * The one note for several applauded finishes, in the bell's words: nobody named, one name, two names, and others
     */
    #[DataProvider('applause')]
    public function testSeveralApplaudedFinishesAreOneNoteInTheBellsWords(string $locale, string $two, string $nobody): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);
        $people = static fn (int $count, string ...$names): NotificationFoldPeople => new NotificationFoldPeople($count, 0, array_map(
            static fn (string $name): array => ['id' => self::ID, 'name' => $name, 'avatar' => null, 'country' => null],
            array_values($names),
        ));

        $note = $composer->forApplause($people(10, 'Anna', 'Petr'), 3, $locale);
        self::assertSame($two, $note->body);
        self::assertSame($nobody, $composer->forApplause($people(1), 2, $locale)->body);
        self::assertSame(PushCategory::Reactions, $note->category);

        foreach ([$people(1, 'Anna'), $people(2, 'Anna'), $people(2, 'Anna', 'Petr')] as $others) {
            $body = $composer->forApplause($others, 5, $locale)->body;
            self::assertStringContainsString('Anna', $body);
            self::assertStringContainsString('5', $body);
            self::assertStringNotContainsString('%', $body);
            self::assertStringNotContainsString('notifications.', $body);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function applause(): iterable
    {
        yield 'en' => ['en', 'Anna, Petr and 8 others applauded 3 of your finishes', '1 puzzler applauded 2 of your finishes'];
        yield 'cs' => ['cs', 'Anna, Petr a 8 dalších ti tleská za 3 tvé výsledky', '1 skládač ti tleská za 2 tvé výsledky'];
        yield 'de' => ['de', 'Applaus von Anna, Petr und 8 weiteren für 3 deiner Ergebnisse', 'Applaus von 1 Puzzler für 2 deiner Ergebnisse'];
        yield 'es' => ['es', 'Aplausos de Anna, Petr y 8 más para 3 de tus resultados', 'Aplausos de 1 puzzler para 2 de tus resultados'];
        yield 'fr' => ['fr', 'Applaudissements de Anna, Petr et 8 autres pour 3 de vos résultats', 'Applaudissements de 1 puzzleur pour 2 de vos résultats'];
        yield 'ja' => ['ja', 'Annaさん、Petrさんほか8人が3件の完成に拍手しました', '1人のパズラーが2件の完成に拍手しました'];
    }

    /**
     * Comments (docs/features/home-feed/phase-4-comments.md "Push"): titled by the puzzle, the body quotes the newest
     * comment with the name the reader may see, else "A puzzler"; the path opens the thread (a reply: the comment)
     *
     * @param array<string, mixed> $fields
     * @param list<string> $present
     * @param list<string> $absent
     */
    #[DataProvider('comments')]
    public function testCommentPushesInEveryLocale(string $locale, NotificationType $type, array $fields, array $present, array $absent): void
    {
        self::bootKernel();
        $message = self::getContainer()->get(PushComposer::class)->forNotification(self::notification($type, extra: [...$fields, 'resultTimeId' => self::ID]), self::ID, $locale);

        self::assertNotNull($message);
        self::assertSame(PushCategory::Comments, $message->category);
        self::assertSame('Night Sky', $message->title);
        self::assertStringContainsString($type === NotificationType::ResultCommentReplies ? 'comment=' : 'focus=comments', $message->path);
        self::assertSame('comments-' . self::ID, $message->threadId);
        self::assertDoesNotMatchRegularExpression('/%[a-z_]+%|\{[a-z_]+\}/', $message->title . ' ' . $message->body, 'a placeholder is left');
        self::assertStringNotContainsString('·', $message->body);

        foreach ($present as $needle) {
            self::assertStringContainsString($needle, $message->body);
        }

        foreach ($absent as $needle) {
            self::assertStringNotContainsString($needle, $message->body);
        }
    }

    public function testTheApplauseText(): void
    {
        self::bootKernel();
        $fields = ['reactionApplause' => 4, 'reactionNamedPlayerId' => self::ID, 'reactionNamedPlayerName' => 'Anna', 'resultTimeId' => self::ID];
        $message = self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::ResultReactions, extra: $fields), self::ID, 'en');

        self::assertNotNull($message);
        self::assertSame('Anna and 3 others applauded your finish of Night Sky', $message->body);
    }

    /**
     * docs/features/galleries.md §4.8 (Q 9): "New community photos at …" stays in the app's list - no push in v1
     */
    public function testEventCommunityPhotosAreNeverPushed(): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);

        foreach (PushComposer::LOCALES as $locale) {
            self::assertNull($composer->forNotification(self::notification(NotificationType::EventCommunityPhotosAdded), self::ID, $locale));
        }
    }

    public function testASuggestionThatLostToAnotherOneIsNotCalledRejected(): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);
        $body = static fn (string $reason): null|string => $composer->forNotification(
            self::notification(NotificationType::PuzzleChangeRequestRejected, extra: ['changeRequestRejectionReason' => $reason, 'changeRequestPuzzleName' => 'Night Sky']),
            self::ID,
            'en',
        )?->body;

        self::assertSame('Another suggestion was used this time. Thank you! - Night Sky', $body(RejectPuzzleChangeRequest::ANOTHER_WENT_IN));
        self::assertSame('Your suggested changes were rejected - Night Sky', $body('Wrong number of pieces.'));
    }

    public function testASuggestionThePuzzleHasAlreadyIsNeverPushed(): void
    {
        self::bootKernel();

        self::assertNull(self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::PuzzleChangeRequestAlreadyApplied), self::ID, 'en'));
    }

    /**
     * venue-parts.md §7: that somebody solved a round in advance is the hosts' secret - not for a lock screen
     */
    public function testSomebodyWhoLeftThePairIsNeverPushed(): void
    {
        self::bootKernel();

        self::assertNull(self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::TeammateLeft), self::ID, 'en'));
        self::assertNull(self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::NamedAsTeammate), self::ID, 'en'));
        self::assertNull(self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::WholeTeamCancelled), self::ID, 'en'));
        self::assertNull(self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::WholeTeamHandedOver), self::ID, 'en'));
    }

    public function testARecordingToCheckIsNeverPushed(): void
    {
        self::bootKernel();

        self::assertNull(self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::AdvanceRecordingSent), self::ID, 'en'));
        self::assertNull(self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::AdvanceSolveAsked), self::ID, 'en'));
    }

    /**
     * docs/features/home-feed/phase-5-puzzle-qa.md "Notifications": the asker's "This helped" stays in the app's list -
     * a thank-you is no reason to buzz a phone
     */
    public function testAHelpfulMarkIsNeverPushed(): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);

        foreach (PushComposer::LOCALES as $locale) {
            self::assertNull($composer->forNotification(self::notification(NotificationType::PuzzleAnswerHelpful), self::ID, $locale));
        }
    }

    /**
     * A routed question names the asker only when the read model named them (public by own setting); else "a puzzler" -
     * and it opens the question, in Home
     */
    public function testAQuestionPushNamesTheAskerOrNobodyAndOpensTheQuestion(): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);

        $named = $composer->forNotification(self::notification(NotificationType::PuzzleQuestionAsked, extra: [
            'commentNamedPlayerId' => self::ID,
            'commentNamedPlayerName' => 'Kate',
            'commentText' => 'Are the sky pieces all the same?',
            'qaQuestionId' => self::ID,
            'qaNeedsHelp' => true,
        ]), self::ID, 'en');
        self::assertNotNull($named);
        self::assertSame('Night Sky', $named->title);
        self::assertSame('You solved Night Sky. Can you help Kate? - Are the sky pieces all the same?', $named->body);
        self::assertSame('/en/puzzle/' . self::ID . '/questions/' . self::ID, $named->path);
        self::assertSame('qa-' . self::ID, $named->threadId);
        self::assertSame('home', $named->category->tab());

        $masked = $composer->forNotification(self::notification(NotificationType::PuzzleQuestionAsked, extra: [
            'commentText' => 'Hard?',
            'qaQuestionId' => self::ID,
            'qaNeedsHelp' => true,
        ]), self::ID, 'en');
        self::assertNotNull($masked);
        self::assertStringContainsString('Can you help a puzzler?', $masked->body);
    }

    public function testAPrivatePlayerIsNeverNamed(): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);
        $notification = self::notification(NotificationType::BorrowRequested, targetIsPrivate: true);

        $message = $composer->forNotification($notification, self::ID, 'en');

        self::assertNotNull($message);
        self::assertStringNotContainsString('Jane Example', $message->body);
        self::assertStringStartsWith('A puzzler would like to borrow', $message->body);
    }

    public function testANameWithAnAngleBracketIsKeptWhole(): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);
        $notification = self::notification(NotificationType::PuzzlingTeamRenamed, teamName: 'Tom <3 puzzles & co');

        $message = $composer->forNotification($notification, self::ID, 'en');

        self::assertNotNull($message);
        self::assertStringContainsString('“Tom <3 puzzles & co”', $message->body);
    }

    public function testManyResultsSharedAtOnceLeadToThePair(): void
    {
        self::bootKernel();
        $message = self::getContainer()->get(PushComposer::class)->forNotification(self::notification(NotificationType::ResultsSharedWithYou), self::ID, 'en');

        self::assertNotNull($message);
        self::assertStringContainsString('added you to results you solved together.', $message->body);
    }

    public function testAChatMessageIsShortenedForTheLockScreen(): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);

        $message = $composer->forChatMessage(self::ID, 'Jane Example', 'jane42', str_repeat('word ', 100), 'cs');

        self::assertSame('Jane Example', $message->title);
        self::assertLessThanOrEqual(180, mb_strlen($message->body));
        self::assertStringEndsWith('…', $message->body);
        self::assertSame('/cs/messages/' . self::ID, $message->path);
    }

    /**
     * @return iterable<string, array{null|string, null|string, string}>
     */
    public static function senders(): iterable
    {
        yield 'a name' => ['Jane Example', 'lxtxpk', 'Jane Example'];
        yield 'no name: the code, as the site shows it' => [null, 'lxtxpk', '#LXTXPK'];
        yield 'neither (a deleted account)' => [null, null, 'A puzzler'];
    }

    #[DataProvider('senders')]
    public function testAChatMessageIsTitledWithTheSendersNameElseTheirCode(null|string $name, null|string $code, string $title): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);

        $message = $composer->forChatMessage(self::ID, $name, $code, 'Do you still have it?', 'en');

        self::assertSame($title, $message->title);
        self::assertSame('Do you still have it?', $message->body);
    }

    #[DataProvider('senders')]
    public function testAFollowedPlayerIsNamedByTheirNameElseTheirCode(null|string $name, null|string $code, string $player): void
    {
        self::bootKernel();
        $composer = self::getContainer()->get(PushComposer::class);

        $message = $composer->forFollowedTime($name, $code, 'Night Sky', 'en');

        self::assertStringStartsWith($player . ' added a solve', $message->body);
    }

    public function testABellPushNamesAPlayerWithoutANameByTheirCode(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $database->executeStatement('DELETE FROM user_block');
        // PLAYER_PRIVATE (code "player2") without a name edits a shared time - the push reads the bell's row
        $database->executeStatement('UPDATE player SET name = NULL WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);

        $handler = $container->get(NotifyWhenGroupSolvingTimeEdited::class);
        $handler(new GroupSolvingTimeEdited(
            Uuid::fromString(PuzzleSolvingTimeFixture::TIME_12),
            Uuid::fromString(PlayerFixture::PLAYER_PRIVATE),
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE],
        ));
        $container->get(EntityManagerInterface::class)->flush();

        $edited = array_values(array_filter(
            $container->get(GetNotifications::class)->forPlayer(PlayerFixture::PLAYER_REGULAR, 20),
            static fn (PlayerNotification $n): bool => $n->notificationType === NotificationType::GroupSolvingTimeEdited,
        ));
        self::assertNotEmpty($edited);
        self::assertSame('#PLAYER2', $edited[0]->targetPlayerName);

        $message = $container->get(PushComposer::class)->forNotification($edited[0], self::ID, 'en');

        self::assertNotNull($message);
        self::assertStringStartsWith('#PLAYER2 edited your shared result for', $message->body);
    }

    /**
     * @param array<string, mixed> $extra more named constructor arguments (the reactions and "faster" fields)
     */
    private static function notification(NotificationType $type, bool $targetIsPrivate = false, string $teamName = 'Speedsters', array $extra = []): PlayerNotification
    {
        $arguments = [
            'notifiedAt' => new DateTimeImmutable('2026-10-14 12:00:00'),
            'readAt' => null,
            'notificationType' => $type,
            'targetPlayerId' => self::ID,
            'targetPlayerName' => $targetIsPrivate ? null : 'Jane Example',
            'targetPlayerAvatar' => null,
            'targetPlayerCountry' => null,
            'puzzleId' => self::ID,
            'puzzleName' => 'Night Sky',
            'manufacturerName' => 'Ravensburger',
            'piecesCount' => 1000,
            'time' => 3600,
            'firstAttempt' => true,
            'unboxed' => false,
            'puzzleImage' => null,
            'puzzleImageRatio' => null,
            'teamId' => self::ID,
            'players' => null,
            'transferId' => self::ID,
            'fromPlayerId' => self::ID,
            'fromPlayerName' => 'Jane Example',
            'toPlayerId' => self::ID,
            'toPlayerName' => 'John Example',
            'ownerPlayerId' => self::ID,
            'ownerPlayerName' => 'Jane Example',
            'lendingPuzzleId' => self::ID,
            'lendingPuzzleName' => 'Night Sky',
            'lendingManufacturerName' => 'Ravensburger',
            'lendingPiecesCount' => 1000,
            'changeRequestId' => self::ID,
            'changeRequestPuzzleId' => self::ID,
            'changeRequestPuzzleName' => 'Night Sky',
            'mergeRequestId' => self::ID,
            'mergeRequestPuzzleId' => self::ID,
            'mergeRequestPuzzleName' => 'Night Sky',
            'soldSwappedItemId' => self::ID,
            'ratingPuzzleName' => 'Night Sky',
            'ratingOtherPlayerName' => 'Jane Example',
            'ratingOtherPlayerId' => self::ID,
            'conversationId' => self::ID,
            'conversationInitiatorId' => self::ID,
            'conversationInitiatorName' => 'Jane Example',
            'conversationIsMarketplace' => true,
            'conversationPuzzleName' => 'Night Sky',
            'targetPlayerIsPrivate' => $targetIsPrivate,
            'teamName' => $teamName,
            'guestLinkRequestId' => self::ID,
            'guestLinkGuestName' => 'Guest Puzzler',
            'roundId' => self::ID,
            'roundName' => 'Final',
            'roundSlug' => 'final',
            'roundCompetitionName' => 'Winter Cup',
            'roundCompetitionSlug' => 'winter-cup',
            'roundSeriesSlug' => null,
            'partnerRequestId' => self::ID,
            'partnerRequestKind' => PartnerKind::Pair,
            'partnerCompetitionName' => 'Winter Cup',
            'partnerCompetitionSlug' => 'winter-cup',
            'borrowRequestId' => self::ID,
            'borrowItemsTotal' => 3,
            'borrowItemsYes' => 2,
            'listingRequestId' => self::ID,
            'listingItemsTotal' => 3,
            'listingItemsYes' => 1,
            'importId' => self::ID,
            'importFileName' => 'times.xlsx',
            'importRowsAdded' => 12,
            'importResultsTakenBack' => 4,
            'participantLinkCompetitionId' => self::ID,
            'participantLinkCompetitionName' => 'Winter Cup',
            'participantLinkCompetitionSlug' => 'winter-cup',
            'participantLinkParticipantName' => 'Jane E.',
        ];

        // @phpstan-ignore argument.type (the named arguments above, with the case's own fields)
        return new PlayerNotification(...[...$arguments, ...$extra]);
    }
}
