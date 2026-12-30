<?php

declare(strict_types=1);

use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PropertyInfo\PropertyInfoCacheExtractor;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    // The frozen test day lies before the real one
    $configurator->parameters()->set('namedTeammatesToldSince', '2026-01-01 00:00:00');

    $services = $configurator->services();

    $services->defaults()
        ->autoconfigure()
        ->autowire()
        ->public();

    // The suite runs at one frozen instant (docs/features/time-and-clock/README.md, R4): the app, the framework services
    // reading `clock` and the fixtures all see TestClock::FROZEN_NOW. A service of the container, not Clock::set() - a
    // static would carry a test's modify() into the next test of the same ParaTest worker; every kernel builds its own.
    // Strings as arguments: the container cannot dump a DateTimeImmutable
    $services->set('clock', MockClock::class)
        ->args([TestClock::FROZEN_NOW, 'UTC']);

    // Test clients keep their kernel between requests, as a FrankenPHP worker does (tests/KeptKernelBrowser.php)
    $services->set('test.client', \SpeedPuzzling\Web\Tests\KeptKernelBrowser::class)
        ->args([
            service('kernel'),
            param('test.client.parameters'),
            service('test.client.history'),
            service('test.client.cookiejar'),
            service('debug.log_processor')->nullOnInvalid(),
        ])
        ->share(false)
        ->public();

    // The apps' social sign-in callback policy, public so a test can swap it to try a closed scheme
    // (NativeSocialSignInTest); .env.test switches the https callback on (production default: off)
    $services->set(\SpeedPuzzling\Web\Services\Native\NativeAuthCallbackPolicy::class)
        ->args([
            '%env(bool:NATIVE_AUTH_HTTPS_CALLBACK_IOS)%',
            '%env(bool:NATIVE_AUTH_HTTPS_CALLBACK_ANDROID)%',
            '%env(bool:NATIVE_AUTH_SCHEME_FALLBACK_IOS)%',
            '%env(bool:NATIVE_AUTH_SCHEME_FALLBACK_ANDROID)%',
        ]);

    // Data fixtures
    $services->load('SpeedPuzzling\\Web\\Tests\\DataFixtures\\', __DIR__ . '/../tests/DataFixtures/{*.php}');

    // Puzzle Intelligence services (public for testing)
    $services->load('SpeedPuzzling\\Web\\Services\\PuzzleIntelligence\\', __DIR__ . '/../src/Services/PuzzleIntelligence/{*.php}')
        ->exclude([
            __DIR__ . '/../src/Services/PuzzleIntelligence/ChangedRowsSyncRun.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/RatingEntriesSync.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/ReconstructionScope.php',
        ]);

    // Insights builders and their read models (public for testing; nothing outside the tests uses them before Phase 6)
    $services->load('SpeedPuzzling\\Web\\Services\\Insights\\', __DIR__ . '/../src/Services/Insights/{*.php}')
        ->exclude([
            // values, not services (excluded in services.php too)
            __DIR__ . '/../src/Services/Insights/InsightsCriteria.php',
            __DIR__ . '/../src/Services/Insights/InsightsRow.php',
            __DIR__ . '/../src/Services/Insights/LearningFactors.php',
        ]);
    $services->set(\SpeedPuzzling\Web\Query\GetInsightsGroupResults::class)->public();
    $services->set(\SpeedPuzzling\Web\Query\GetInsightsRatingInputs::class)->public();
    $services->set(\SpeedPuzzling\Web\Query\GetInsightsShelf::class)->public();
    $services->set(\SpeedPuzzling\Web\Query\GetInsightsPaceHistory::class)->public();
    $services->set(\SpeedPuzzling\Web\Query\GetInsightsFingerprint::class)->public();

    // Competition participant services (public for testing)
    $services->set(\SpeedPuzzling\Web\Services\CompetitionParticipantImporter::class)->public();
    $services->set(\SpeedPuzzling\Web\Services\CompetitionParticipantExporter::class)->public();
    $services->set(\SpeedPuzzling\Web\Query\GetCompetitionParticipantsForManagement::class)->public();

    // Rolls back a nested DeletePlayer - proves its post-commit work is dropped
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\DeletePlayerThenFailHandler::class);

    // Fails a test whose form POST answers 200 - Turbo Drive would discard it in the browser
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\SilentFormSubmissionGuard::class)->tag('kernel.event_subscriber');

    // OAuth2 client secrets: bcrypt at its lowest cost. The fixtures hash their secrets and
    // the bundle verifies one on every token request - at the default cost 13 that made each
    // OAuth2 test spend ~half a second hashing.
    $services->set('league.oauth2_server.password_hasher', NativePasswordHasher::class)
        ->args([null, null, 4]);

    // FrameworkBundle drops the PropertyInfo cache in debug mode. Production has it; in
    // the suite every kernel boot re-parsed the doc blocks behind each Live Component
    // prop (phpDocumentor's ContextFactory) - an eighth of the suite's CPU time.
    $services->set('property_info.cache', PropertyInfoCacheExtractor::class)
        ->decorate('property_info')
        ->args([service('property_info.cache.inner'), service('cache.property_info')]);

    // No DNS in tests - every domain check fails open unless a test scripts the answer
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\ScriptedDnsRecordLookup::class);
    $services->alias(\SpeedPuzzling\Web\Services\Email\DnsRecordLookup::class, \SpeedPuzzling\Web\Tests\TestDouble\ScriptedDnsRecordLookup::class);

    // API usage counters without Redis - CI's functional tests run no Redis service
    // (RedisApiUsageCounterTest covers the Lua script against a real one)
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\InMemoryApiUsageCounter::class);
    $services->alias(\SpeedPuzzling\Web\Services\ApiUsage\ApiUsageCounter::class, \SpeedPuzzling\Web\Tests\TestDouble\InMemoryApiUsageCounter::class);
    // Home feed counters without Redis (the same reason)
    // Pair/team estimates: the forward path's stand-in with realistic estimates (docs/features/pair-team-predictions/README.md)
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\FakeLineUpEstimateSource::class);
    $services->alias(\SpeedPuzzling\Web\Services\Insights\LineUpEstimateSource::class, \SpeedPuzzling\Web\Tests\TestDouble\FakeLineUpEstimateSource::class);

    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\InMemoryFeedStatsCounter::class);
    $services->alias(\SpeedPuzzling\Web\Services\HomeFeed\FeedStatsCounter::class, \SpeedPuzzling\Web\Tests\TestDouble\InMemoryFeedStatsCounter::class);

    // Online competitions: presence and evidence storage without Redis and object storage - their doubles keep what a
    // test wrote for the next request of the same kernel (docs/features/online-competitions/)
    $services->alias(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence::class, \SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence::class);
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\InMemoryNextRoundTaps::class);
    $services->alias(\SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps::class, \SpeedPuzzling\Web\Tests\TestDouble\InMemoryNextRoundTaps::class);
    // Competitor heartbeats (toolkit reliability T2) without Redis - RedisCompetitorHeartbeatsTest covers the Lua script
    $services->set(\SpeedPuzzling\Web\Services\CompetitionToolkit\InMemoryCompetitorHeartbeats::class);
    $services->alias(\SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitorHeartbeats::class, \SpeedPuzzling\Web\Services\CompetitionToolkit\InMemoryCompetitorHeartbeats::class);
    $services->alias(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage::class, \SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage::class);
    // The time-lapse worker's ffmpeg (venue.md §5): CI's image has none - a stand-in that records its runs
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\FakeOnlineTimelapseFfmpeg::class)->public();
    $services->alias(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseFfmpeg::class, \SpeedPuzzling\Web\Tests\TestDouble\FakeOnlineTimelapseFfmpeg::class);

    // Live video (docs/features/online-competitions/venue.md §2): RealtimeKit's REST API answers from a static
    // MockHttpClient that records every request - no test ever talks to Cloudflare -, and the studio invitation signal
    // lives in the process instead of redis-state (both doubles survive the browser's kernel reboots)
    $services->set('realtimekit.http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::class, 'client']);
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\InMemoryStudioInviteSignal::class);
    $services->alias(\SpeedPuzzling\Web\Services\LiveVideo\StudioInviteSignal::class, \SpeedPuzzling\Web\Tests\TestDouble\InMemoryStudioInviteSignal::class);

    // The completeness check's CV worker (Phase 3, tools/online-cv/) answers from a static MockHttpClient that records
    // every request - no test talks to a real worker (it survives the browser's kernel reboots, like RealtimeKit's)
    $services->set('online_cv.test_http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\OnlineCvHttpMock::class, 'client']);
    $services->set(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineCvClient::class)
        ->arg('$httpClient', service('online_cv.test_http_client'));

    // Open Icecat (docs/features/barcode-scanner/missed-scan-suggestions.md): switched on, answering from a static
    // MockHttpClient that records every request ("not known" unless a test queued an answer), its cache kept per kernel
    $services->set('icecat.test_http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\IcecatHttpMock::class, 'client']);
    $services->set('icecat.test_cache', \Symfony\Component\Cache\Adapter\ArrayAdapter::class);

    // "Your event is live" (docs/features/live-event-shortcut.md): its per-player answer kept for the kernel's life, not
    // reset between requests (autoconfigure would tag it kernel.reset) - a warm request costs what production's Redis
    // hit costs (no statement), which the *QueryBudgetTest classes count. Every test boots a fresh kernel: no answer
    // outlives its test; a test that changes events by SQL between requests forgets the player's answer itself
    $services->set('live_event_shortcuts.test_cache', \Symfony\Component\Cache\Adapter\ArrayAdapter::class)
        ->autoconfigure(false);
    $services->set(\SpeedPuzzling\Web\Services\LiveEventShortcuts::class)
        ->arg('$cache', service('live_event_shortcuts.test_cache'));
    $services->set(\SpeedPuzzling\Web\Services\Icecat\IcecatLookup::class)
        ->arg('$httpClient', service('icecat.test_http_client'))
        ->arg('$icecatLookupCache', service('icecat.test_cache'))
        ->arg('$username', 'openIcecat-test');

    // Push notifications (docs/features/mobile-apps/push-notifications.md): APNs, FCM and Google's token endpoint answer
    // from a static MockHttpClient that records every request, with keys made for the test run - no test pushes for real
    // (the clients keep their production wiring to push.http_client - only that client is swapped)
    $services->set('push.http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\PushHttpMock::class, 'client'])
        ->public();
    $services->set(\SpeedPuzzling\Web\Services\Push\PushCredentials::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\PushHttpMock::class, 'credentials']);

    // The participant API's rate limits without Redis: the framework limiters of config/packages/test/rate_limiter.php
    // (RedisSlidingWindowLimiterTest covers the production limiter against a real Redis)
    foreach (['online_participant_ip', 'online_participant', 'online_heartbeat', 'online_participant_events', 'online_participant_media', 'online_people_ip', 'online_people'] as $name) {
        $services->alias('online_rate_limiter.' . $name, 'limiter.' . $name);
    }

    // The analytics studio's watch markers survive the browser's kernel reboots but never a test (AnalyticsStudioWatchPool,
    // emptied before every test by AnalyticsStudioWatchResetExtension)
    $services->set('analytics_studio_watch.test_pool', \SpeedPuzzling\Web\Tests\TestDouble\AnalyticsStudioWatchPool::class)
        ->autowire(false)
        ->autoconfigure(false);
    $services->set(\SpeedPuzzling\Web\Services\AnalyticsStudio\AnalyticsStudioWatch::class)
        ->arg('$analyticsStudioWatchCache', service('analytics_studio_watch.test_pool'));

    // The XP launch switch without a statement per page (production: Redis) - see FixedXpLaunchReadiness
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\FixedXpLaunchReadiness::class);
    $services->alias(\SpeedPuzzling\Web\Services\Xp\XpLaunchReadiness::class, \SpeedPuzzling\Web\Tests\TestDouble\FixedXpLaunchReadiness::class);

    // In-app store billing: the tests replace the stores' gateways with fakes (FakeStoreBillingGateway) and Stripe's
    // liveness answer - both public so a test can set() them
    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways::class)->public();
    $services->set('store_billing.http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\StoreBillingHttpMock::class, 'client']);
    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness::class)->public();
    // The billing tests sell (STORE_BILLING_ENABLED_* in .env.test) - the Terms drafts count as published for them, while
    // the legal pages keep reading LEGAL_TEXTS_V2 itself (ContactControllerTest); the gate is unit tested
    // (StoreBillingSettingsTest)
    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings::class)->autowire()
        ->arg('$legalTextsV2', true);
    $services->alias('test.store_billing.settings', \SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings::class)->public();
    // The App Store verifier trusts a test PKI in the endpoint tests (production always pins Apple's root)
    $services->alias('test.store_billing.app_store_verifier', \SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier::class)->public();

    // Mercure test double
    $services->set(NullMercureHub::class);
    $services->alias(HubInterface::class, NullMercureHub::class);

    // Social login providers talk to a Guzzle MockHandler - tests must never
    // call Google/Apple/Facebook (the static handler survives kernel reboots)
    $services->set('social_login.http_client', \GuzzleHttp\Client::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\SocialLoginHttpMock::class, 'client']);

    // SNS certificates + subscription confirmations never leave the process (static, like the social login mock)
    $services->set('ses_events.http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\SnsHttpMock::class, 'client']);

    // The finished-photo renditions of the internal image proxy (FinishedPhotoRendition) never leave the process
    $services->set('finished_photo.test_http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\FinishedPhotoHttpMock::class, 'client']);
    $services->set(\SpeedPuzzling\Web\Services\FinishedPhotoRendition::class)
        ->arg('$httpClient', service('finished_photo.test_http_client'))
        ->arg('$nginxProxyInternalUrl', '%nginxProxyInternalUrl%');

    // The covers of the Puzzled pictures (PuzzledCoverFetcher, the internal image proxy's renditions) never leave the process
    $services->set('puzzled_covers.test_http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\PuzzledCoversHttpMock::class, 'client']);
    $services->set(\SpeedPuzzling\Web\Services\Puzzled\PuzzledCoverFetcher::class)
        ->arg('$httpClient', service('puzzled_covers.test_http_client'))
        ->arg('$nginxProxyInternalUrl', '%nginxProxyInternalUrl%');

    // Google Sheets' export for the data import never leaves the process: the test says what Google answers, hop by
    // hop, and what every host resolves to (static, like the SNS mock)
    $services->set('data_import.google_http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\GoogleSheetHttpMock::class, 'client']);
    // A player's Puzzle Tracker photos (ImportPhotoFile) never leave the process either
    $services->set('data_import.photo_http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\ImportPhotoHttpMock::class, 'client']);
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\FixedHostAddresses::class);
    $services->alias(\SpeedPuzzling\Web\Services\DataImport\HostAddresses::class, \SpeedPuzzling\Web\Tests\TestDouble\FixedHostAddresses::class);

    // The revenue ledger (docs/features/revenue.md): Stripe from the facts a test gives, the Czech National Bank from a
    // fixed file or down - no test ever leaves the process
    $services->set(\SpeedPuzzling\Web\Tests\TestDouble\FakeStripeRevenueReader::class);
    $services->alias(\SpeedPuzzling\Web\Services\Revenue\StripeRevenueReader::class, \SpeedPuzzling\Web\Tests\TestDouble\FakeStripeRevenueReader::class);
    $services->set('cnb.test_http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\CnbHttpMock::class, 'client']);
    $services->set(\SpeedPuzzling\Web\Services\Revenue\CnbExchangeRates::class)
        ->arg('$httpClient', service('cnb.test_http_client'));

    // YouTube's oEmbed for the Broadcast's stream never leaves the process: every video plays unless a test says otherwise
    // (static, like the SNS mock)
    $services->set('youtube_oembed.http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\YoutubeOembedHttpMock::class, 'client']);

    // Cloudflare's siteverify for the Turnstile check never leaves the process (static, like the SNS mock)
    $services->set('turnstile.http_client', \Symfony\Component\HttpClient\MockHttpClient::class)
        ->factory([\SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock::class, 'client']);

    // S3 failover: the real FailoverS3Adapter stays wired (see
    // config/packages/test/oneup_flysystem.php), only the raw S3 adapter and
    // the local spool are swapped for in-memory doubles. setFailing(true) on
    // the toggleable double simulates an object storage outage. Both stamp Last-Modified from the (frozen) clock, as a
    // real store's clock agrees with the app's (ClockedInMemoryFilesystemAdapter).
    $services->set('app.storage.s3_adapter', \SpeedPuzzling\Web\Tests\TestDouble\ToggleableFailingFilesystemAdapter::class);
    $services->set('app.storage.spool_adapter', \SpeedPuzzling\Web\Tests\TestDouble\ClockedInMemoryFilesystemAdapter::class);
    $services->set('app.storage.result_images_adapter', \SpeedPuzzling\Web\Tests\TestDouble\ClockedInMemoryFilesystemAdapter::class);
};
