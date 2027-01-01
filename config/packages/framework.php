<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use ApiPlatform\Validator\Exception\ValidationException;
use SpeedPuzzling\Web\Exceptions\AutomaticRevealChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\CompetitionAlreadyInSeries;
use SpeedPuzzling\Web\Exceptions\CompetitionNotApprovable;
use SpeedPuzzling\Web\Exceptions\CompetitionNotConvertible;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundHasRegistrations;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationsChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundHasResults;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugAmbiguous;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugTaken;
use SpeedPuzzling\Web\Exceptions\NotAvailableInNativeApp;
use SpeedPuzzling\Web\Exceptions\OrganizationSlugTaken;
use SpeedPuzzling\Web\Exceptions\CompetitionTagShared;
use SpeedPuzzling\Web\Exceptions\FirstTryConflict;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleDifficultyEstimate;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleImageAnalysis;
use SpeedPuzzling\Web\Exceptions\InternalApiParticipantsNotAdded;
use SpeedPuzzling\Web\Exceptions\InternalApiPersonNamesChanged;
use SpeedPuzzling\Web\Exceptions\InternalApiRoundTeamsNotAdded;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionDivisions;
use SpeedPuzzling\Web\Exceptions\DivisionsInUse;
use SpeedPuzzling\Web\Exceptions\OnlineCameraModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineDetectionModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotUsed;
use SpeedPuzzling\Web\Exceptions\OnlineVideoNotConfigured;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleEanAlreadyInCatalogue;
use SpeedPuzzling\Web\Exceptions\NamePublicationNotConfirmed;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PlayerNotInGroupTime;
use SpeedPuzzling\Web\Exceptions\PuzzleImageChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleInTwoRoundsOfCategory;
use SpeedPuzzling\Web\Exceptions\PuzzleNameAlreadyPublic;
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
use SpeedPuzzling\Web\Services\Session\PostgresSessionHandler;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

return App::config([
    'framework' => [
        'secret' => '%env(APP_SECRET)%',
        'http_method_override' => false,
        'csrf_protection' => true,
        'session' => [
            'handler_id' => PostgresSessionHandler::class,
            // The metadata bag stamps "last used" into the session data. With the
            // default 0 it did so on every request, so every request rewrote the
            // row. Now it re-stamps at most once an hour, and a request writes the
            // row only when something in the session changed or that hour is up -
            // which is also what keeps the row's 30-day expiry sliding
            // (PostgresSessionHandler::updateTimestamp()). Nothing in the app
            // reads "last used".
            'metadata_update_threshold' => 3600,
            'cookie_secure' => 'auto',
            'cookie_samesite' => 'lax',
            // 30 days, matching remember_me (config/packages/security.php) so the
            // two agree on how long "stay signed in" means.
            //
            // Neither cookie renews itself, and an earlier version of this comment
            // wrongly claimed the session cookie did. It does not: PHP only emits
            // Set-Cookie for a session id it generated, and AbstractSessionListener
            // re-sends it only when the id changes. The remember-me cookie is
            // likewise only re-issued when it is consumed, which never happens
            // while a session is alive. Both were minted in the same instant at
            // login, so they expired together exactly 30 days later however active
            // the visitor had been - the sliding server-side row could not help,
            // because the browser had stopped sending the id.
            //
            // SlidingLoginCookiesSubscriber is what makes the window actually
            // slide, re-sending both cookies (at most once a day) for signed-in
            // visitors. These two values stay in step because that subscriber
            // renews them together.
            //
            // Affordable only since anonymous requests stopped creating sessions
            // (docs/features/return-url.md): at ~450 real sessions/day, 30-day
            // retention is on the order of 15k rows. At the previous rate of
            // 200k-1M crawler sessions/day this would have doubled a 1.8 GB table.
            // Existing rows keep their stored sess_lifetime until rewritten, so the
            // legacy anonymous rows still expire on the old, shorter clock.
            'cookie_lifetime' => '%loginLifetimeSeconds%',
            'gc_maxlifetime' => '%loginLifetimeSeconds%',
            'storage_factory_id' => 'session.storage.factory.native',
        ],
        'php_errors' => [
            'log' => true,
        ],
        // A request the client got wrong, already answered with its 4xx: a bot's garbage body, an API
        // client sending the wrong format, an internal-API call missing a field. Symfony logs uncaught
        // 4xx at error, which made each one a Sentry issue; info keeps them out (warning and above
        // become issues). Only the log level changes - unlike Sentry's ignore_exceptions, which
        // drops an event when ANY exception of its chain matches. Code that knows a 400 means a bug
        // logs it at error itself (StaleLiveComponentPageSubscriber).
        'exceptions' => [
            BadRequestHttpException::class => ['log_level' => 'info'],
            NotAcceptableHttpException::class => ['log_level' => 'info'],
            UnsupportedMediaTypeHttpException::class => ['log_level' => 'info'],
            // An /api/v1 request with invalid parameters or body, answered 422 with its violations (a limit above
            // 100, a brand name where the id belongs) - the API client's mistake, already explained to it
            ValidationException::class => ['log_level' => 'info'],
            // Moderators racing each other (or a stale form / internal-API call): the request was decided or the
            // puzzle changed after it was read - answered 409 / 422 with "read it again", nothing applied
            PuzzleChangeRequestAlreadyReviewed::class => ['log_level' => 'info'],
            PuzzleChangedMeanwhile::class => ['log_level' => 'info'],
            // An organiser's API client refused by competition management (a missing confirmation, a stale list of
            // puzzles to reveal, a stopwatch refusal, an invalid start) - answered 409 / 422 with the reason, nothing changed
            \SpeedPuzzling\Web\Api\V1\CompetitionManagementConflict::class => ['log_level' => 'info'],
            \SpeedPuzzling\Web\Api\V1\CompetitionManagementInvalidStart::class => ['log_level' => 'info'],
            // The internal API's refusals of an event change that breaks a rule - answered 409 with the reason,
            // nothing applied (docs/features/internal-api.md, Competitions and events)
            CompetitionSlugTaken::class => ['log_level' => 'info'],
            OrganizationSlugTaken::class => ['log_level' => 'info'],
            CompetitionSlugAmbiguous::class => ['log_level' => 'info'],
            CompetitionNotApprovable::class => ['log_level' => 'info'],
            CompetitionRoundHasResults::class => ['log_level' => 'info'],
            CompetitionRoundHasRegistrations::class => ['log_level' => 'info'],
            RoundRegistrationsChangedMeanwhile::class => ['log_level' => 'info'],
            CompetitionTagShared::class => ['log_level' => 'info'],
            PuzzleInTwoRoundsOfCategory::class => ['log_level' => 'info'],
            PuzzleEanAlreadyInCatalogue::class => ['log_level' => 'info'],
            // Turning an event into a series refused - an edition already, or the event holds what would be lost
            // (docs/features/events-page/high-frequency-series.md "The conversion tool")
            CompetitionAlreadyInSeries::class => ['log_level' => 'info'],
            CompetitionNotConvertible::class => ['log_level' => 'info'],
            // A secret competition puzzle guarding itself - answered 409 with the reason, nothing applied: a change
            // that would reveal it unconfirmed, an automatic reveal saved from a page showing another moment, a hidden
            // puzzle attached unhidden, a placeholder hidden by hand, a personal record before the reveal
            // (docs/features/competitions-management/README.md)
            SecretPuzzlesWouldBeRevealed::class => ['log_level' => 'info'],
            AutomaticRevealChangedMeanwhile::class => ['log_level' => 'info'],
            PuzzleIsStillSecret::class => ['log_level' => 'info'],
            PuzzleHiddenByHand::class => ['log_level' => 'info'],
            PuzzleNameAlreadyPublic::class => ['log_level' => 'info'],
            NamePublicationNotConfirmed::class => ['log_level' => 'info'],
            PuzzleNotRevealedYet::class => ['log_level' => 'info'],
            RoundPuzzlesNotAttachable::class => ['log_level' => 'info'],
            // Online timing through the internal API refused - answered 409 / 422 with the reason, nothing applied
            // (docs/features/internal-api.md, Online timing; the web pages catch these themselves)
            OnlineTimingNotAvailable::class => ['log_level' => 'info'],
            OnlineDetectionModeLocked::class => ['log_level' => 'info'],
            OnlineCameraModeLocked::class => ['log_level' => 'info'],
            OnlineVideoNotConfigured::class => ['log_level' => 'info'],
            OnlineTimingNotUsed::class => ['log_level' => 'info'],
            InternalApiParticipantsNotAdded::class => ['log_level' => 'info'],
            // The places of a person's name changed since they were listed (docs/features/internal-api.md, A person's name)
            InternalApiPersonNamesChanged::class => ['log_level' => 'info'],
            // Pairs/teams of a round refused (docs/features/internal-api.md, Pairs and teams of a round) - 409 / 422, nothing applied
            InternalApiRoundTeamsNotAdded::class => ['log_level' => 'info'],
            // An event's divisions or entries' divisions refused - answered 422 / 409 with the reason, nothing applied
            // (docs/features/internal-api.md, Divisions; the divisions page catches these itself)
            InvalidCompetitionDivisions::class => ['log_level' => 'info'],
            DivisionsInUse::class => ['log_level' => 'info'],
            // The image analysis pipeline sending an invalid analysis / difficulty estimate / model record, or an analysis
            // of a picture the puzzle no longer has - answered 422 / 409, nothing stored (docs/features/internal-api.md,
            // Puzzle image analysis, Puzzle difficulty labels and estimates)
            InvalidPuzzleImageAnalysis::class => ['log_level' => 'info'],
            InvalidPuzzleDifficultyEstimate::class => ['log_level' => 'info'],
            PuzzleImageChangedMeanwhile::class => ['log_level' => 'info'],
            // Replacing a pair/team member with a guest refused - the tracker, or not a member of that result
            // (docs/features/internal-api.md, Pairs and teams)
            PlayerNotInGroupTime::class => ['log_level' => 'info'],
            // API v1 refusing firstAttempt=true when somebody of the result already holds a first try - answered 422
            // with the reason, nothing saved (docs/features/first-try-integrity.md, WEB-FC)
            FirstTryConflict::class => ['log_level' => 'info'],
            // An event or series with participants, results or solving times asked back to draft - answered 409 naming what
            // is in the way, nothing changed (docs/features/organizations/README.md "Drafts"; the web pages catch it
            // themselves, WEB-KV)
            CannotUnpublish::class => ['log_level' => 'info'],
            // The internal API's other refusals of events, rounds and organizations - answered 409 / 422 with the reason, nothing
            // applied. Here is only what no web page lets through: there it would mean a button that should not be there
            RoundNotMovable::class => ['log_level' => 'info'],
            RoundMovedMeanwhile::class => ['log_level' => 'info'],
            OrganizationNotApprovable::class => ['log_level' => 'info'],
            OrganizationNotEmpty::class => ['log_level' => 'info'],
            SeriesAlreadyInOrganization::class => ['log_level' => 'info'],
            ActingPlayerNotOnOrganizationTeam::class => ['log_level' => 'info'],
            // Its refusals of a brand's approval, deletion or merge, of a mark on a time that is there (or gone) already and
            // of blocking an address nobody has - 409 / 422, nothing applied
            ManufacturerAlreadyApproved::class => ['log_level' => 'info'],
            ManufacturerInUse::class => ['log_level' => 'info'],
            ManufacturerNameTaken::class => ['log_level' => 'info'],
            InvalidManufacturerMerge::class => ['log_level' => 'info'],
            SolvingTimeAlreadyMarkedSuspicious::class => ['log_level' => 'info'],
            SolvingTimeNotSuspicious::class => ['log_level' => 'info'],
            PlayerHasNoEmailAddress::class => ['log_level' => 'info'],
            // The image pipeline proposing a picture twice, an unusable picture or an impossible tag - 409 / 422, nothing filed
            PuzzleImageAlreadyProposed::class => ['log_level' => 'info'],
            InvalidProposedPuzzleImage::class => ['log_level' => 'info'],
            InvalidPuzzleTagKey::class => ['log_level' => 'info'],
            // A purchase page asked for by a native app - answered 404 on purpose (docs/features/mobile-apps/README.md D5)
            NotAvailableInNativeApp::class => ['log_level' => 'info'],
        ],
        'trusted_headers' => ['x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'x-forwarded-port', 'x-forwarded-prefix'],
        'trusted_proxies' => '%env(TRUSTED_PROXIES)%',
    ],
]);
