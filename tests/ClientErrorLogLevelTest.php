<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use RuntimeException;
use SpeedPuzzling\Web\Exceptions\AutomaticRevealChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\CompetitionAlreadyInSeries;
use SpeedPuzzling\Web\Exceptions\CompetitionNotApprovable;
use SpeedPuzzling\Web\Exceptions\CompetitionNotConvertible;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundHasResults;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugAmbiguous;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugTaken;
use SpeedPuzzling\Web\Exceptions\CompetitionTagShared;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\FirstTryConflict;
use SpeedPuzzling\Web\Exceptions\DivisionsInUse;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Exceptions\InternalApiPersonNamesChanged;
use SpeedPuzzling\Web\Exceptions\InternalApiRoundTeamsNotAdded;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionDivisions;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleDifficultyEstimate;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleImageAnalysis;
use SpeedPuzzling\Web\Exceptions\NotAvailableInNativeApp;
use SpeedPuzzling\Web\Exceptions\PuzzleImageChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleEanAlreadyInCatalogue;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PuzzleInTwoRoundsOfCategory;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\RoundPuzzlesNotAttachable;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use SpeedPuzzling\Web\Exceptions\ActingPlayerNotOnOrganizationTeam;
use SpeedPuzzling\Web\Exceptions\CannotUnpublish;
use SpeedPuzzling\Web\Exceptions\InvalidManufacturerMerge;
use SpeedPuzzling\Web\Exceptions\InvalidProposedPuzzleImage;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleTagKey;
use SpeedPuzzling\Web\Exceptions\ManufacturerAlreadyApproved;
use SpeedPuzzling\Web\Exceptions\ManufacturerInUse;
use SpeedPuzzling\Web\Exceptions\ManufacturerNameTaken;
use SpeedPuzzling\Web\Exceptions\OrganizationNotApprovable;
use SpeedPuzzling\Web\Exceptions\OrganizationNotEmpty;
use SpeedPuzzling\Web\Exceptions\PlayerHasNoEmailAddress;
use SpeedPuzzling\Web\Exceptions\PuzzleImageAlreadyProposed;
use SpeedPuzzling\Web\Exceptions\RoundMovedMeanwhile;
use SpeedPuzzling\Web\Exceptions\RoundNotMovable;
use SpeedPuzzling\Web\Exceptions\SeriesAlreadyInOrganization;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadyMarkedSuspicious;
use SpeedPuzzling\Web\Exceptions\SolvingTimeNotSuspicious;
use SpeedPuzzling\Web\Value\FirstTryAssessment;
use SpeedPuzzling\Web\Value\RoundNotMovableReason;
use SpeedPuzzling\Web\Value\SeriesConversionBlocker;
use SpeedPuzzling\Web\Value\UnpublishBlocker;
use Stringable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * A request the client got wrong is answered with its 4xx and logged at info, so it never becomes
 * a Sentry issue (WEB-8F "Could not decode request body", WEB-BH, WEB-D0, WEB-FC first try already held). So is a moderation race - the
 * request was decided or the puzzle changed after it was read (WEB-D2). Other failures keep Symfony's levels
 * and stay visible.
 */
final class ClientErrorLogLevelTest extends KernelTestCase
{
    #[DataProvider('uncaughtExceptions')]
    public function testUncaughtExceptionIsLoggedAt(Throwable $exception, string $expectedLevel): void
    {
        self::bootKernel();

        /** @var ErrorListener $productionListener */
        $productionListener = self::getContainer()->get('exception_listener');

        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->levels[] = is_string($level) ? $level : 'unexpected';
            }
        };

        $listener = new ErrorListener(null, $logger, false, $this->exceptionsMapping($productionListener));
        $listener->logKernelException(new ExceptionEvent(
            self::$kernel ?? throw new RuntimeException('Kernel not booted'),
            Request::create('/internal-api/puzzle-change-requests/x/reject', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        ));

        self::assertSame([$expectedLevel], $logger->levels);
    }

    /**
     * @return iterable<string, array{Throwable, string}>
     */
    public static function uncaughtExceptions(): iterable
    {
        yield '400 bad request' => [new BadRequestHttpException('"rejectionReason" is required.'), LogLevel::INFO];
        yield '406 not acceptable' => [new NotAcceptableHttpException('Requested format "application/json" is not supported.'), LogLevel::INFO];
        yield '415 unsupported media type' => [new UnsupportedMediaTypeHttpException(), LogLevel::INFO];
        yield '409 change request already reviewed' => [new PuzzleChangeRequestAlreadyReviewed(), LogLevel::INFO];
        yield '422 puzzle changed meanwhile' => [new PuzzleChangedMeanwhile(), LogLevel::INFO];
        yield '409 slug taken' => [new CompetitionSlugTaken('wjpc-2026'), LogLevel::INFO];
        yield '409 slug of several editions' => [new CompetitionSlugAmbiguous('ejj-68', ['a', 'b']), LogLevel::INFO];
        yield '409 competition not approvable' => [new CompetitionNotApprovable('The competition is already approved.'), LogLevel::INFO];
        yield '409 round with results' => [new CompetitionRoundHasResults(3), LogLevel::INFO];
        yield '409 shared tag' => [new CompetitionTagShared('WJPC', 2), LogLevel::INFO];
        yield '409 puzzle in two rounds of a category' => [new PuzzleInTwoRoundsOfCategory('solo', 'Final'), LogLevel::INFO];
        yield '409 known EAN' => [new PuzzleEanAlreadyInCatalogue(['x']), LogLevel::INFO];
        yield '409 converting an edition into a series' => [new CompetitionAlreadyInSeries(), LogLevel::INFO];
        yield '409 an event that cannot become the series' => [new CompetitionNotConvertible([SeriesConversionBlocker::Rounds]), LogLevel::INFO];
        yield '409 secret puzzles a change would reveal' => [new SecretPuzzlesWouldBeRevealed([['id' => 'x', 'name' => 'Secret', 'revealsAt' => null, 'previousRevealsAt' => null, 'scope' => 'everywhere', 'everywhere' => true, 'hiddenElsewhereUntil' => null]]), LogLevel::INFO];
        yield '409 automatic reveal changed meanwhile' => [new AutomaticRevealChangedMeanwhile(new DateTimeImmutable('2030-10-24 08:10:00'), null), LogLevel::INFO];
        yield '409 secret puzzle attached unhidden' => [new PuzzleIsStillSecret('x'), LogLevel::INFO];
        yield '409 placeholder hidden by hand' => [new PuzzleHiddenByHand(), LogLevel::INFO];
        yield '404 purchase page in a native app' => [new NotAvailableInNativeApp(), LogLevel::INFO];
        yield '409 internal API round puzzles not attachable' => [new RoundPuzzlesNotAttachable('Hidden puzzles cannot be attached.'), LogLevel::INFO];
        yield '409 personal record before the reveal' => [new PuzzleNotRevealedYet('x', null, 'Europe/Prague'), LogLevel::INFO];
        yield '422 internal API team refused' => [InternalApiRoundTeamsNotAdded::inAnotherTeam(['Robin Example is in "A", not in "B"']), LogLevel::INFO];
        yield '409 internal API places of a name changed' => [new InternalApiPersonNamesChanged(), LogLevel::INFO];
        yield '400 invalid internal API input' => [new InternalApiInvalidInput(['name' => 'is required.']), LogLevel::INFO];
        yield '422 invalid image analysis' => [new InvalidPuzzleImageAnalysis(['result' => 'is required.']), LogLevel::INFO];
        yield '422 invalid difficulty estimate' => [new InvalidPuzzleDifficultyEstimate(['items' => 'must be a list of 1 to 500 estimates.']), LogLevel::INFO];
        yield '409 image changed since it was analysed' => [new PuzzleImageChangedMeanwhile('0123456789abcdef'), LogLevel::INFO];
        yield '422 API first try already held' => [new FirstTryConflict('A first attempt of this puzzle is already recorded for you.', new FirstTryAlreadyTaken(FirstTryAssessment::nothing(new DateTimeImmutable('2026-11-06 07:01:25')))), LogLevel::INFO];
        yield '422 divisions refused' => [new InvalidCompetitionDivisions('duplicate_name', 'Senior'), LogLevel::INFO];
        yield '409 divisions in use' => [new DivisionsInUse(3), LogLevel::INFO];
        yield '409 back to draft with participants' => [new CannotUnpublish([UnpublishBlocker::Participants]), LogLevel::INFO];
        yield '409 round not movable' => [new RoundNotMovable(RoundNotMovableReason::HasEntries), LogLevel::INFO];
        yield '409 round moved meanwhile' => [new RoundMovedMeanwhile(), LogLevel::INFO];
        yield '409 organization not waiting for approval' => [new OrganizationNotApprovable(), LogLevel::INFO];
        yield '409 organization not empty' => [new OrganizationNotEmpty(1, 0), LogLevel::INFO];
        yield '409 series in an organization already' => [new SeriesAlreadyInOrganization(), LogLevel::INFO];
        yield '422 acting player outside the organization' => [new ActingPlayerNotOnOrganizationTeam('Nobody of its team.'), LogLevel::INFO];
        yield '409 brand approved already' => [new ManufacturerAlreadyApproved('Approved already.'), LogLevel::INFO];
        yield '409 brand in use' => [new ManufacturerInUse('A puzzle is of this brand.'), LogLevel::INFO];
        yield '409 brand name taken' => [new ManufacturerNameTaken('Another brand has the name.'), LogLevel::INFO];
        yield '422 brand merge refused' => [new InvalidManufacturerMerge('A brand cannot be merged into itself.'), LogLevel::INFO];
        yield '409 time marked already' => [new SolvingTimeAlreadyMarkedSuspicious(), LogLevel::INFO];
        yield '409 time not marked' => [new SolvingTimeNotSuspicious(), LogLevel::INFO];
        yield '409 no e-mail address to block' => [new PlayerHasNoEmailAddress(), LogLevel::INFO];
        yield '409 picture proposed already' => [new PuzzleImageAlreadyProposed('x', 'crop'), LogLevel::INFO];
        yield '422 proposed picture unusable' => [new InvalidProposedPuzzleImage(['image' => 'is required.']), LogLevel::INFO];
        yield '422 no tag key' => [new InvalidPuzzleTagKey('nonsense'), LogLevel::INFO];
        // Symfony 8.2 logs a 4xx at warning (before: error) - still a Sentry issue (config/packages/prod/monolog.php)
        yield '409 conflict stays visible' => [new ConflictHttpException('A team with results cannot be deleted.'), LogLevel::WARNING];
        yield 'a bug stays critical' => [new RuntimeException('A new entity was found'), LogLevel::CRITICAL];
    }

    /**
     * @return array<class-string, array{log_level: string|null, status_code: int<100,599>|null, log_channel: string|null}>
     */
    private function exceptionsMapping(ErrorListener $listener): array
    {
        /** @var array<class-string, array{log_level: string|null, status_code: int<100,599>|null, log_channel: string|null}> $mapping */
        $mapping = (new \ReflectionProperty(ErrorListener::class, 'exceptionsMapping'))->getValue($listener);

        return $mapping;
    }
}
