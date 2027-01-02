<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use AsyncAws\Core\Configuration;
use AsyncAws\Core\HttpClient\AwsRetryStrategy;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Monolog\Level;
use Monolog\Processor\PsrLogMessageProcessor;
use Sentry\Monolog\BreadcrumbHandler as SentryBreadcrumbHandler;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Sentry\SentryBundle\Sentry;
use SpeedPuzzling\Web\Doctrine\RegexSchemaAssetFilter;
use SpeedPuzzling\Web\Services\Api\ApiDtoNormalizer;
use SpeedPuzzling\Web\Services\ApiUsage\ApiUsageCounter;
use SpeedPuzzling\Web\Services\ApiUsage\RedisApiUsageCounter;
use SpeedPuzzling\Web\Services\Doctrine\FixDoctrineMigrationTableSchema;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineStoreBreaker;
use SpeedPuzzling\Web\Services\OnlineRounds\RedisOnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\S3OnlineMediaStorage;
use SpeedPuzzling\Web\Services\RateLimiting\RedisSlidingWindowLimiterFactory;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\ResultImageCache;
use SpeedPuzzling\Web\Services\Sentry\SentryBeforeSend;
use SpeedPuzzling\Web\Services\Mailer\MailStreamRouting;
use SpeedPuzzling\Web\Services\Mailer\Sns\SnsMessageVerifier;
use SpeedPuzzling\Web\Services\SentryTracesSampler;
use SpeedPuzzling\Web\Services\Session\PostgresSessionHandler;
use SpeedPuzzling\Web\Services\Storage\FailoverS3Adapter;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageHttpClientFactory;
use SpeedPuzzling\Web\Services\Storage\ObjectStoragePatience;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\Services\Storage\UploadSpoolProcessor;
use SpeedPuzzling\Web\Services\StripeWebhookHandler;
use Stripe\StripeClient;
use Symfony\Bridge\Doctrine\SchemaListener\PdoSessionHandlerSchemaListener;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\Mailer\Bridge\Amazon\Transport\SesTransportFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

return static function (ContainerConfigurator $configurator): void {
    $parameters = $configurator->parameters();

    # https://symfony.com/doc/current/performance.html#dump-the-service-container-into-a-single-file
    $parameters->set('.container.dumper.inline_factories', true);

    $parameters->set('doctrine.orm.enable_lazy_ghost_objects', true);

    $parameters->set('uploadedAssetsBaseUrl', '%env(UPLOADS_BASE_URL)%/original');

    $parameters->set('nginxProxyBaseUrl', '%env(NGINX_PROXY_BASE_URL)%');
    $parameters->set('nginxProxyInternalUrl', '%env(NGINX_PROXY_INTERNAL_URL)%');
    $parameters->set('puzzlePuzzleUsername', '%env(PUZZLE_PUZZLE_USERNAME)%');
    $parameters->set('puzzlePuzzlePassword', '%env(PUZZLE_PUZZLE_PASSWORD)%');

    $parameters->set('stripeApiKey', '%env(STRIPE_API_KEY)%');
    $parameters->set('stripeWebhookSecret', '%env(STRIPE_WEBHOOK_SECRET)%');
    $parameters->set('bounceEmailDomain', '%env(BOUNCE_EMAIL_DOMAIN)%');

    $parameters->set('listmonkApiUrl', '%env(trim:string:LISTMONK_API_URL)%');
    $parameters->set('listmonkApiUser', '%env(trim:string:LISTMONK_API_USER)%');
    $parameters->set('listmonkApiToken', '%env(trim:string:LISTMONK_API_TOKEN)%');

    // Lifetime of a magic sign-in link. Single source for the firewall's login_link
    // config (config/packages/security.php) and for the copy that tells the user how
    // long the link is good for.
    $parameters->set('signInLinkLifetimeSeconds', 1800);

    // How long after its first use a sign-in link still signs in (second layer
    // against mail-provider link scanners, see SingleUseLoginLinkHandler). The
    // scanner fetch and the reader's click are seconds apart, so a short window
    // covers it while keeping the replay exposure of D18 to that minute.
    $parameters->set('signInLinkReuseGraceSeconds', 60);

    // How long "stay signed in" lasts, sliding. The single source for all four
    // places that have to agree, because a visitor is signed out the moment the
    // shortest of them lapses: the session cookie and the server-side row
    // (config/packages/framework.php), the remember-me cookie
    // (config/packages/security.php), and the PostgresSessionHandler row TTL below.
    $parameters->set('loginLifetimeSeconds', 2592000);

    // Failed S3 uploads are spooled here and re-uploaded by the
    // myspeedpuzzling:upload-spooled-files cron. Production mounts a persistent
    // named volume at this path (lily.srv compose.yaml) - without it the spool
    // dies with the container.
    $parameters->set('env(UPLOAD_SPOOL_DIR)', '%kernel.project_dir%/var/upload-spool');

    // Result share images kept for 48 hours (ResultImageCache) - a shared volume in production (lily.srv compose.yaml)
    $parameters->set('env(RESULT_IMAGES_DIR)', '%kernel.project_dir%/var/result-images');

    // Bot-blocker trust cookie secret (BotTrustCookieSigner). The committed
    // .env carries the empty default too; this container-level default is
    // belt-and-braces so a missing env can never 500 the site - empty means
    // the __bb_trust cookie is simply not issued.
    $parameters->set('env(CHALLENGE_COOKIE_SECRET)', '');

    // Pacing of the "Your results" e-mails (docs/features/duplicate-results.md, "Sending"): the cron runs every
    // 5 minutes, 5 e-mails a run, 60 s apart = one e-mail a minute; the day cap is a safety guard only. Env vars,
    // and the cron runs one-off containers, so a change applies from the next run.
    $parameters->set('env(RESULT_REVIEW_EMAILS_PER_RUN)', '5');
    $parameters->set('env(RESULT_REVIEW_EMAILS_PER_DAY)', '1000');
    $parameters->set('env(RESULT_REVIEW_EMAIL_SPACING_SECONDS)', '60');
    $parameters->set('result_review_emails_per_run', '%env(int:RESULT_REVIEW_EMAILS_PER_RUN)%');
    // The Times boards' guest cache (TimesBoardGuestCache) - on; off in .env.test (a query test reads a board, changes
    // the times and reads it again within one kernel)
    $parameters->set('env(TIMES_BOARD_GUEST_CACHE)', '1');
    // The Times boards' shared best times (TimesBoardSnapshot) - on (Jan, 2026-12-05); off in .env.test for the same
    // reason as the guest cache, the board tests run once more with it on (docs/features/feature_flags.md)
    $parameters->set('env(TIMES_BOARD_SNAPSHOT)', '1');
    // Home feed's guest rows, 30 seconds (HomeFeedGuestCache) - on; off in .env.test for the same reason
    $parameters->set('env(HOME_FEED_GUEST_CACHE)', '1');
    $parameters->set('result_review_emails_per_day', '%env(int:RESULT_REVIEW_EMAILS_PER_DAY)%');
    $parameters->set('result_review_email_spacing_seconds', '%env(int:RESULT_REVIEW_EMAIL_SPACING_SECONDS)%');

    // This installation is the sandbox (docs/features/sandbox/README.md): banner, noindex, a membership for everybody,
    // the sandbox-only commands allowed. 0 everywhere else - production never sets it.
    $parameters->set('env(SANDBOX)', '0');
    $parameters->set('sandbox', '%env(bool:SANDBOX)%');
    // Where the sandbox is, for the "Sandbox" section of the For developers page - empty = the section is not shown
    $parameters->set('env(SANDBOX_URL)', '');

    // Background photo uploads straight to object storage (docs/features/feature_flags.md): the kill switch, on by default
    $parameters->set('directPhotoUploads', '%env(bool:DIRECT_PHOTO_UPLOADS)%');

    // Up to 5 photos per result in the add/edit-time form (docs/features/result-photos.md, feature_flags.md): the kill
    // switch, on by default - 0 = the form shows the single photo field it always had (photos saved stay shown)
    $parameters->set('env(RESULT_PHOTOS)', '1');
    $parameters->set('resultPhotos', '%env(bool:RESULT_PHOTOS)%');

    // Hidden results (docs/features/hidden-results.md): "Don't show this result yet" in the add form. 0 = the field is
    // gone and the form is exactly as before; the owner's block, its actions and the release keep working
    $parameters->set('env(HIDDEN_RESULTS)', '1');
    $parameters->set('hiddenResults', '%env(bool:HIDDEN_RESULTS)%');

    // The player's own fields in the add-result form (docs/features/feature_flags.md): the kill switch, on by default -
    // 0 = the form never loads, shows or saves them (the custom fields page and the form on a result keep working)
    $parameters->set('env(CUSTOM_FIELDS_IN_ADD_FORM)', '1');
    $parameters->set('customFieldsInAddForm', '%env(bool:CUSTOM_FIELDS_IN_ADD_FORM)%');

    // Photos of the player's own copy of a collection puzzle (docs/features/feature_flags.md "COPY_PHOTOS"): a kill
    // switch, on by default - 0 = no photo section, no listing picker, every photo route 404 (the lily.srv images
    // nginx denies `private/` since 2026-12-06, so the photos are safe to be on)
    $parameters->set('env(COPY_PHOTOS)', '1');
    $parameters->set('copyPhotos', '%env(bool:COPY_PHOTOS)%');

    // The privacy policy and Terms drafts of the mobile apps work (docs/features/feature_flags.md "LEGAL_TEXTS_V2"):
    // off by default - the pages keep the texts in force until Jan approves the drafts (the *_v2 translation keys)
    $parameters->set('env(LEGAL_TEXTS_V2)', '0');
    $parameters->set('legalTextsV2', '%env(bool:LEGAL_TEXTS_V2)%');

    // The apps' native top bar layout (docs/features/mobile-apps/native-chrome.md "Top bar"): 1 = avatar left, title,
    // actions right (Jan's pick, default); 2 = avatar left, a search field in the middle; 3 = large title, all actions
    // right with the avatar last
    $parameters->set('env(NATIVE_TOP_BAR_VARIANT)', '1');
    $parameters->set('nativeTopBarVariant', '%env(trim:string:NATIVE_TOP_BAR_VARIANT)%');

    // The emergency brake for old app versions (docs/features/feature_flags.md "NATIVE_APP_MIN_VERSION_IOS / _ANDROID"):
    // empty = off (the default) - an app below the version gets the "please update" page (NativeAppMinimumVersionSubscriber)
    $parameters->set('env(NATIVE_APP_MIN_VERSION_IOS)', '');
    $parameters->set('nativeAppMinVersionIos', '%env(trim:string:NATIVE_APP_MIN_VERSION_IOS)%');
    $parameters->set('env(NATIVE_APP_MIN_VERSION_ANDROID)', '');
    $parameters->set('nativeAppMinVersionAndroid', '%env(trim:string:NATIVE_APP_MIN_VERSION_ANDROID)%');
    // ... and for one bad build of a version (the `build/<n>` token): empty = off (the default); an app without the token
    // counts as older only while it is set
    $parameters->set('env(NATIVE_APP_MIN_BUILD_IOS)', '');
    $parameters->set('nativeAppMinBuildIos', '%env(trim:string:NATIVE_APP_MIN_BUILD_IOS)%');
    $parameters->set('env(NATIVE_APP_MIN_BUILD_ANDROID)', '');
    $parameters->set('nativeAppMinBuildAndroid', '%env(trim:string:NATIVE_APP_MIN_BUILD_ANDROID)%');

    // The apps' links and the verified https callback of their social sign-in (docs/features/mobile-apps/
    // links-and-quick-actions.md): defaults here as well as in .env, so a missing variable never breaks sign-in.
    // Per platform: the https callback off and the custom scheme allowed until the device walk
    // (docs/features/feature_flags.md, NativeAuthCallbackPolicy)
    $parameters->set('env(NATIVE_AUTH_HTTPS_CALLBACK_IOS)', '0');
    $parameters->set('env(NATIVE_AUTH_HTTPS_CALLBACK_ANDROID)', '0');
    $parameters->set('env(NATIVE_AUTH_SCHEME_FALLBACK_IOS)', '1');
    $parameters->set('env(NATIVE_AUTH_SCHEME_FALLBACK_ANDROID)', '1');
    $parameters->set('env(ANDROID_APP_CERT_SHA256)', '');

    // The new puzzle's artists in the add-result form (docs/features/feature_flags.md): the kill switch, on by default -
    // 0 = the form never shows the artist picker nor saves artists (the moderators' forms keep theirs)
    $parameters->set('env(ARTISTS_IN_ADD_FORM)', '1');
    $parameters->set('artistsInAddForm', '%env(bool:ARTISTS_IN_ADD_FORM)%');

    // The add form's brand + event lists fetched after the page has drawn (docs/features/feature_flags.md): the kill
    // switch, on by default - 0 = the add form embeds both whole lists in the page again, as before
    $parameters->set('env(ADD_FORM_LISTS_AFTER_PAGE)', '1');
    $parameters->set('addFormListsAfterPage', '%env(bool:ADD_FORM_LISTS_AFTER_PAGE)%');

    // "I didn't finish within the time limit" in the add/edit-time form (docs/features/feature_flags.md): the kill switch,
    // on by default - 0 = the form never asks it and the round hint answers null (an unfinished result being edited
    // still shows its switch; the API and the import are not affected)
    $parameters->set('env(UNFINISHED_RESULTS_FORM)', '1');
    $parameters->set('unfinishedResultsForm', '%env(bool:UNFINISHED_RESULTS_FORM)%');
    // The add/edit form's "When was it?" day suggestion (docs/features/event-day-hint.md) - 0 = the form suggests nothing
    $parameters->set('env(EVENT_DAY_HINT)', '1');
    $parameters->set('eventDayHint', '%env(bool:EVENT_DAY_HINT)%');
    // The add/edit form asks about a far too fast time of a pair or team too (docs/features/suspicious-time-review.md,
    // "Pairs and teams while typing") - 0 = it asks them about a far too slow one only
    $parameters->set('env(TIME_QUESTION_TOGETHER)', '1');
    $parameters->set('timeQuestionTogether', '%env(bool:TIME_QUESTION_TOGETHER)%');

    // Boxes in the add form (docs/features/multi-box/README.md "The add form") - 0 = a scan lists the puzzles as before, no
    // "It comes in one box with …", no "Add the next puzzle"
    $parameters->set('env(BOXES_IN_ADD_FORM)', '1');
    $parameters->set('boxesInAddForm', '%env(bool:BOXES_IN_ADD_FORM)%');

    // "Who can see this puzzle?" of a new puzzle in the add form (docs/features/data-import/unlisted-puzzles.md "On the add
    // form") - 0 = not asked, every new puzzle is for everybody as before
    $parameters->set('env(ONLY_ME_IN_ADD_FORM)', '1');
    $parameters->set('onlyMeInAddForm', '%env(bool:ONLY_ME_IN_ADD_FORM)%');

    // "The box" beside the photos of the finished puzzle in the add/edit form (docs/features/result-photos.md "The photo of
    // the box") - 0 = the form asks for the finished puzzle only, as before
    $parameters->set('env(BOX_PHOTO_IN_ADD_FORM)', '1');
    $parameters->set('boxPhotoInAddForm', '%env(bool:BOX_PHOTO_IN_ADD_FORM)%');

    // Kill switch of "Back to the add form finds what was typed" (assets/form_set_aside.js,
    // .claude/rules/features/add-form.md): 0 = Back shows a fresh form, as before
    $parameters->set('env(ADD_FORM_KEEPS_TYPED)', '1');
    $parameters->set('addFormKeepsTyped', '%env(bool:ADD_FORM_KEEPS_TYPED)%');

    // "Kim named you as a teammate" (registration.md): answers from before it went live ring nobody's bell until they are changed.
    // UTC, a little after the deploy; goes once the events of January 2027 are over (docs/TODO.md)
    $parameters->set('namedTeammatesToldSince', '2026-12-31 05:00:00');

    // The day each app became public in its store (docs/features/feature_flags.md): Y-m-d, empty = not yet - nothing links
    // to that store; with both empty the app statistics show the test period. Defaults here: the footer reads it on every page
    $parameters->set('env(APP_PUBLIC_SINCE_IOS)', '');
    $parameters->set('env(APP_PUBLIC_SINCE_ANDROID)', '');
    // The members' list names the streak widget (feature_flags.md "STREAK_WIDGET_PUBLIC")
    $parameters->set('env(STREAK_WIDGET_PUBLIC)', '0');
    $parameters->set('env(APP_STORE_PROVIDER_TOKEN)', '');

    // The stores' daily numbers (docs/features/activity-analytics.md "Store numbers"): empty = that store is not read
    $parameters->set('env(APP_STORE_CONNECT_KEY_ID)', '');
    $parameters->set('env(APP_STORE_CONNECT_ISSUER_ID)', '');
    $parameters->set('env(APP_STORE_CONNECT_PRIVATE_KEY)', '');
    $parameters->set('env(GOOGLE_PLAY_REPORTS_BUCKET)', '');

    // Puzzle Q&A - questions routed to the players who solved the puzzle, tips, the puzzle page's "Tips and questions"
    // (docs/features/feature_flags.md "FEED_QA", docs/features/home-feed/phase-5-puzzle-qa.md): its own switch - ships
    // dark, admins always, and while dark only admins are routed to (PuzzleQaFeature). No .env line.
    $parameters->set('env(FEED_QA)', '0');
    $parameters->set('feedQa', '%env(bool:FEED_QA)%');

    // The dark look (docs/features/feature_flags.md "DARK_MODE"): nobody | admins | everybody, any other word = nobody
    $parameters->set('env(DARK_MODE)', 'everybody');
    $parameters->set('darkMode', '%env(string:DARK_MODE)%');

    // A big collection's page with a part of its rows (docs/features/feature_flags.md "COLLECTION_WINDOW"): nobody | admins |
    // everybody, any other word = nobody
    $parameters->set('env(COLLECTION_WINDOW)', 'everybody');
    $parameters->set('collectionWindow', '%env(string:COLLECTION_WINDOW)%');

    // The same collection's page for everybody but its owner (docs/features/feature_flags.md "VISITOR_COLLECTION_WINDOW")
    $parameters->set('env(VISITOR_COLLECTION_WINDOW)', 'everybody');
    $parameters->set('visitorCollectionWindow', '%env(string:VISITOR_COLLECTION_WINDOW)%');

    // The same for "Solved puzzles" (docs/features/feature_flags.md "SOLVED_WINDOW")
    $parameters->set('env(SOLVED_WINDOW)', 'admins');
    $parameters->set('solvedWindow', '%env(string:SOLVED_WINDOW)%');

    // And for "Unsolved puzzles" (docs/features/feature_flags.md "UNSOLVED_WINDOW")
    $parameters->set('env(UNSOLVED_WINDOW)', 'admins');
    $parameters->set('unsolvedWindow', '%env(string:UNSOLVED_WINDOW)%');

    // And for the wishlist (docs/features/feature_flags.md "WISHLIST_WINDOW")
    $parameters->set('env(WISHLIST_WINDOW)', 'admins');
    $parameters->set('wishlistWindow', '%env(string:WISHLIST_WINDOW)%');

    // The same lists of somebody else (docs/features/feature_flags.md "VISITOR_LISTS_WINDOW")
    $parameters->set('env(VISITOR_LISTS_WINDOW)', 'admins');
    $parameters->set('visitorListsWindow', '%env(string:VISITOR_LISTS_WINDOW)%');

    // One puzzle's times: a tap brings only its new rows (docs/features/feature_flags.md "PUZZLE_TIMES_IN_STEPS")
    $parameters->set('env(PUZZLE_TIMES_IN_STEPS)', 'everybody');
    $parameters->set('puzzleTimesInSteps', '%env(string:PUZZLE_TIMES_IN_STEPS)%');

    // The apps' menu that lies under the page (docs/features/feature_flags.md "SIDE_MENU_IOS, SIDE_MENU_ANDROID"), one switch per
    // phone: nobody | admins | everybody, any other word = nobody
    $parameters->set('env(SIDE_MENU_IOS)', 'everybody');
    $parameters->set('sideMenuIos', '%env(string:SIDE_MENU_IOS)%');
    $parameters->set('env(SIDE_MENU_ANDROID)', 'everybody');
    $parameters->set('sideMenuAndroid', '%env(string:SIDE_MENU_ANDROID)%');

    // A stopwatch for several people (docs/features/feature_flags.md "STOPWATCH_TOGETHER"): nobody | admins | everybody, any other
    // word = nobody
    $parameters->set('env(STOPWATCH_TOGETHER)', 'everybody');
    $parameters->set('stopwatchTogether', '%env(string:STOPWATCH_TOGETHER)%');

    // One clock on several phones, by who made the stopwatch (docs/features/feature_flags.md "STOPWATCH_SAME_CLOCK"): nobody | admins |
    // everybody, any other word = nobody
    $parameters->set('env(STOPWATCH_SAME_CLOCK)', 'nobody');
    $parameters->set('stopwatchSameClock', '%env(string:STOPWATCH_SAME_CLOCK)%');

    // The website's bar with the five places on a phone (docs/features/feature_flags.md "PHONE_BAR_WEB"): nobody | admins |
    // everybody, any other word = nobody
    $parameters->set('env(PHONE_BAR_WEB)', 'admins');
    $parameters->set('phoneBarWeb', '%env(string:PHONE_BAR_WEB)%');

    // The list under a field goes down to the keyboard on a phone (docs/features/feature_flags.md "LISTS_TO_KEYBOARD"): nobody |
    // admins | everybody, any other word = nobody
    $parameters->set('env(LISTS_TO_KEYBOARD)', 'admins');
    $parameters->set('listsToKeyboard', '%env(string:LISTS_TO_KEYBOARD)%');

    // Puzzle chess, two people and one phone (docs/features/feature_flags.md "PUZZLE_CHESS"): nobody | admins | everybody, any other
    // word = nobody
    $parameters->set('env(PUZZLE_CHESS)', 'admins');
    $parameters->set('puzzleChess', '%env(string:PUZZLE_CHESS)%');

    // "What did you solve?" on a puzzle that comes in bags (docs/features/feature_flags.md "BAG_QUESTION"): nobody | admins |
    // everybody, any other word = nobody
    $parameters->set('env(BAG_QUESTION)', 'everybody');
    $parameters->set('bagQuestion', '%env(string:BAG_QUESTION)%');

    // The candidate prediction model's rows (docs/features/feature_flags.md): live and by the backfill cron only while 1.
    $parameters->set('predictionCandidateRows', '%env(bool:PREDICTION_CANDIDATE_ROWS)%');

    // Which model makes the shown prediction (docs/features/feature_flags.md): v3 (the statistical model, default) or v7
    // (the candidate) - ShownPredictionModel::fromSetting(), an unknown value = v3.
    $parameters->set('predictionShownModel', '%env(PREDICTION_SHOWN_MODEL)%');

    // The pair/team prediction model's rows (docs/features/feature_flags.md): written by its daily command only while 1.
    $parameters->set('predictionGroupRows', '%env(bool:PREDICTION_GROUP_ROWS)%');

    // The imgproxy preset display pictures are served with (DisplayImages) - empty = the original upload
    $parameters->set('displayImagePreset', '%env(trim:string:DISPLAY_IMAGE_PRESET)%');

    // Online competitions' evidence uploads: an empty ONLINE_MEDIA_PUBLIC_ENDPOINT falls back to this (OnlineMediaStores)
    $parameters->set('online_media_s3_endpoint', '%env(S3_ENDPOINT)%');

    // Online competitions' finish detection (docs/features/online-competitions/README.md §5.7, implementation-plan.md
    // WP 2.1): where the participant's page loads MediaPipe and its models from - the one place (OnlineDetectorAssets →
    // the page's config). Pinned versions on their CDNs, never `latest`; the bench pins the same ones
    // (assets/online/hands_up_signal.js DETECTOR_ASSETS) and bin/fetch-online-detector.mjs copies exactly these files -
    // OnlineDetectorAssetsTest keeps all of them equal.
    $parameters->set('onlineDetectorAssets', [
        'tasksVisionUrl' => 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.1.0/vision_bundle.mjs',
        'wasmBaseUrl' => 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@1.1.0/wasm',
        'poseModelUrl' => 'https://storage.googleapis.com/mediapipe-models/pose_landmarker/pose_landmarker_lite/float16/1/pose_landmarker_lite.task',
        'gestureModelUrl' => 'https://storage.googleapis.com/mediapipe-models/gesture_recognizer/gesture_recognizer/float16/1/gesture_recognizer.task',
    ]);
    // Our own copy of those files (README §5.7 "Downloads"): empty = the CDNs above (dev, tests); the production image
    // serves them itself and sets /online-detector/<version>-<models> (Dockerfile) - an env on the box still overrides it
    $parameters->set('env(ONLINE_DETECTOR_BASE_URL)', '');
    $parameters->set('onlineDetectorBaseUrl', '%env(trim:string:ONLINE_DETECTOR_BASE_URL)%');

    $services = $configurator->services();

    $services->defaults()
        ->autoconfigure()
        ->autowire()
        ->public()
        ->bind('$uploadedAssetsBaseUrl', '%uploadedAssetsBaseUrl%')
        ->bind('$nginxProxyBaseUrl', '%nginxProxyBaseUrl%')
        ->bind('$nginxProxyInternalUrl', '%nginxProxyInternalUrl%')
        ->bind('$puzzlePuzzleUsername', '%puzzlePuzzleUsername%')
        ->bind('$puzzlePuzzlePassword', '%puzzlePuzzlePassword%')
        // lily.srv's drain-first rollout creates it in an old container (HealthCheckLivenessController)
        ->bind('$drainMarkerPath', '/tmp/drain')
        ->bind('$bounceEmailDomain', '%bounceEmailDomain%')
        ->bind('$signInLinkLifetimeSeconds', '%signInLinkLifetimeSeconds%')
        ->bind('$signInLinkReuseGraceSeconds', '%signInLinkReuseGraceSeconds%')
        ->bind('$kernelSecret', '%kernel.secret%')
        ->bind('$displayImagePreset', '%displayImagePreset%')
        // Puzzled 2026 share cards (PuzzledCardRenderer): the personality emblems, drawn from public/ like the web uses them
        ->bind('$puzzledEmblemDirectory', '%kernel.project_dir%/public/img/puzzled/personality')
        ->bind('$feedQa', '%feedQa%')
        ->bind('$darkMode', '%darkMode%')
        ->bind('$collectionWindowAudience', '%collectionWindow%')
        ->bind('$visitorCollectionWindowAudience', '%visitorCollectionWindow%')
        ->bind('$solvedWindowAudience', '%solvedWindow%')
        ->bind('$unsolvedWindowAudience', '%unsolvedWindow%')
        ->bind('$puzzleTimesInStepsAudience', '%puzzleTimesInSteps%')
        ->bind('$wishlistWindowAudience', '%wishlistWindow%')
        ->bind('$visitorListsWindowAudience', '%visitorListsWindow%')
        ->bind('$sideMenuIos', '%sideMenuIos%')
        ->bind('$sideMenuAndroid', '%sideMenuAndroid%')
        ->bind('$phoneBarWeb', '%phoneBarWeb%')
        ->bind('$stopwatchTogetherAudience', '%stopwatchTogether%')
        ->bind('$stopwatchSameClockAudience', '%stopwatchSameClock%')
        ->bind('$listsToKeyboardAudience', '%listsToKeyboard%')
        ->bind('$puzzleChessAudience', '%puzzleChess%')
        ->bind('$bagQuestionAudience', '%bagQuestion%')
        ->bind('$resultReviewEmailsPerRun', '%result_review_emails_per_run%')
        ->bind('$resultReviewEmailsPerDay', '%result_review_emails_per_day%')
        ->bind('$resultReviewEmailSpacingSeconds', '%result_review_email_spacing_seconds%')
        ->bind('$googleClientId', '%env(trim:string:GOOGLE_CLIENT_ID)%')
        ->bind('$googleClientSecret', '%env(trim:string:GOOGLE_CLIENT_SECRET)%')
        ->bind('$facebookAppId', '%env(trim:string:FACEBOOK_APP_ID)%')
        ->bind('$facebookAppSecret', '%env(trim:string:FACEBOOK_APP_SECRET)%')
        ->bind('$appleClientId', '%env(trim:string:APPLE_CLIENT_ID)%')
        ->bind('$appleTeamId', '%env(trim:string:APPLE_TEAM_ID)%')
        ->bind('$appleKeyId', '%env(trim:string:APPLE_KEY_ID)%')
        ->bind('$applePrivateKey', '%env(trim:string:APPLE_PRIVATE_KEY)%')
        ->bind('$appleAppId', '%env(trim:string:APPLE_APP_ID)%')
        ->bind('$microsoftClientId', '%env(trim:string:MICROSOFT_CLIENT_ID)%')
        ->bind('$microsoftClientSecret', '%env(trim:string:MICROSOFT_CLIENT_SECRET)%')
        ->bind('$microsoftClientSecretExpiresAt', '%env(trim:string:MICROSOFT_CLIENT_SECRET_EXPIRES_AT)%')
        ->bind('$androidAppCertSha256', '%env(trim:string:ANDROID_APP_CERT_SHA256)%')
        ->bind('$nativeAuthHttpsCallbackIos', '%env(bool:NATIVE_AUTH_HTTPS_CALLBACK_IOS)%')
        ->bind('$nativeAuthHttpsCallbackAndroid', '%env(bool:NATIVE_AUTH_HTTPS_CALLBACK_ANDROID)%')
        ->bind('$nativeAuthSchemeFallbackIos', '%env(bool:NATIVE_AUTH_SCHEME_FALLBACK_IOS)%')
        ->bind('$nativeAuthSchemeFallbackAndroid', '%env(bool:NATIVE_AUTH_SCHEME_FALLBACK_ANDROID)%')
        ->bind('$listmonkApiUrl', '%listmonkApiUrl%')
        ->bind('$listmonkApiUser', '%listmonkApiUser%')
        ->bind('$listmonkApiToken', '%listmonkApiToken%');

    // The `sessions` table keeps the layout Symfony's PdoSessionHandler defines, and
    // that handler's schema listener is what keeps it in Doctrine's schema (without
    // it doctrine:schema:validate fails and migrations:diff drops the table).
    // DoctrineBundle's own listener only looks at session.handler, which is now
    // PostgresSessionHandler, so this one is handed a PdoSessionHandler that exists
    // only to describe the table - it never serves a request, and connects only
    // when a schema command asks it to.
    $services->set('app.sessions_table_schema_listener', PdoSessionHandlerSchemaListener::class)
        ->args([inline_service(PdoSessionHandler::class)->args([env('DATABASE_URL')])])
        ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema']);

    $services->set(PsrLogMessageProcessor::class)
        ->tag('monolog.processor');

    // Controllers (excluding Test directory - registered only in dev/test environments)
    $services->load('SpeedPuzzling\\Web\\Controller\\', __DIR__ . '/../src/Controller/**/{*Controller.php}')
        ->exclude([__DIR__ . '/../src/Controller/Test/']);

    // Twig extensions
    $services->load('SpeedPuzzling\\Web\\Twig\\', __DIR__ . '/../src/Twig/{*TwigExtension.php}');

    // Repositories
    $services->load('SpeedPuzzling\\Web\\Repository\\', __DIR__ . '/../src/Repository/{*Repository.php}');

    // Form types
    $services->load('SpeedPuzzling\\Web\\FormType\\', __DIR__ . '/../src/FormType/**/{*.php}');

    // Message handlers
    $services->load('SpeedPuzzling\\Web\\MessageHandler\\', __DIR__ . '/../src/MessageHandler/**/{*.php}');

    // Console commands
    $services->load('SpeedPuzzling\\Web\\ConsoleCommands\\', __DIR__ . '/../src/ConsoleCommands/**/{*.php}');

    // Services
    $services->load('SpeedPuzzling\\Web\\Services\\', __DIR__ . '/../src/Services/**/{*.php}')
        ->exclude([
            // league provider subclass, constructed by SocialLoginProviders - not a service
            __DIR__ . '/../src/Services/SocialLogin/AppleProviderWithInlineKey.php',
            // what is noted of one person, made by RoundRegistrations for a change of it - not a service
            __DIR__ . '/../src/Services/PersonsRoundRegistrations.php',
            // value object, not a service
            __DIR__ . '/../src/Services/Storage/SpooledOperation.php',
            // made per operation by ObjectStorageTracing / around the S3 client's transport, not services
            __DIR__ . '/../src/Services/Storage/ObjectStorageSpan.php',
            __DIR__ . '/../src/Services/Storage/ObjectStorageAttemptCounter.php',
            __DIR__ . '/../src/Services/Storage/PatientObjectStorageHttpClient.php',
            __DIR__ . '/../src/Services/Storage/ObjectStorageRetryStrategy.php',
            __DIR__ . '/../src/Services/Storage/ObjectStorageNotAsked.php',
            // exception internal to EmailDomainMailCheck, not a service
            __DIR__ . '/../src/Services/Email/DnsLookupFailed.php',
            // value object built by PuzzleResponseFactory::insightsFor(), not a service
            __DIR__ . '/../src/Services/Api/PuzzleInsightsBatch.php',
            // the count of one sheet's rows, made by ImportColumnDecisions - not a service
            __DIR__ . '/../src/Services/DataImport/UndatedSolvesCount.php',
            // SQL fragment of one typed search, built by the queries - not a service
            __DIR__ . '/../src/Services/PuzzleTextSearch.php',
            // SQL of one filter by own fields, built by the pages for their queries - not a service
            __DIR__ . '/../src/Services/OwnFieldFilter/OwnFieldFilterSql.php',
            // one opened file of SpreadsheetReader and the parts that read it - not services
            __DIR__ . '/../src/Services/SpreadsheetReader/Xlsx/',
            __DIR__ . '/../src/Services/SpreadsheetReader/Csv/',
            __DIR__ . '/../src/Services/SpreadsheetReader/TemporaryFolder.php',
            // one planning run of ParticipantImportPlanner and its values - not services
            __DIR__ . '/../src/Services/ParticipantImport/Plan/',
            // one planning run of SheetChangesPlanner / RoundPeopleCopyPlanner and their results - not services
            __DIR__ . '/../src/Services/ParticipantsSheet/Plan/',
            // what an approval in the sheet left behind, read for its undo by ApprovalUndo - not services
            __DIR__ . '/../src/Services/ParticipantsSheet/Undo/{ApprovalBefore,KeptApproval}.php',
            // what a prediction reconstruction makes, built by ReconstructionScopeProvider - not a service
            __DIR__ . '/../src/Services/PuzzleIntelligence/ReconstructionScope.php',
            // the counters of one suspicious time scan, created per run by its handler - not a service
            __DIR__ . '/../src/Services/SuspiciousTimes/SuspiciousTimeScanTally.php',
            // one key of a rate limit, made by its factory; the factories are set up per limit below (online_rate_limiter.*)
            __DIR__ . '/../src/Services/RateLimiting/',
            // in-app store billing: decoded store data, values - not services
            __DIR__ . '/../src/Services/StoreBilling/Apple/AppStoreNotification.php',
            __DIR__ . '/../src/Services/StoreBilling/Apple/AppStoreTransaction.php',
            __DIR__ . '/../src/Services/StoreBilling/Google/GooglePlayNotification.php',
            // the prediction model's in-memory data of one batch run or evaluation, and the priors' values - not services
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/FirstAttemptSet.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/PriorLookup.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/PredictionEngine.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/RepeatHistory.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/EvaluationGroups.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/NormalEquations.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/SampleBuckets.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/AttemptFlags.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/CandidateEngine.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/CandidateSamples.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/CandidateEvidenceColumns.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/CandidateFitProgress.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/NotIdentifiable.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/EvaluationContext.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/UnboxedFirstTries.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/TasteRows.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/TasteFit.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/PictureFactorsLookup.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/AdjustedPace.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Model/CandidatePaceOffsets.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Prior/PriorContext.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Prior/PriorEstimate.php',
            // the pair/team model's one prediction (inputs, result) and its forward state - values, not services
            __DIR__ . '/../src/Services/PuzzleIntelligence/Group/GroupRowInputs.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Group/GroupRowPrediction.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/Group/GroupForwardState.php',
            // one sync of ChangedRowsSync / of the rating entries, opened per batch step - not services
            __DIR__ . '/../src/Services/PuzzleIntelligence/ChangedRowsSyncRun.php',
            __DIR__ . '/../src/Services/PuzzleIntelligence/RatingEntriesSync.php',
            // the in-memory state of one Insights computation (a player's rating portfolios and what-ifs) - not services
            __DIR__ . '/../src/Services/Insights/Model/',
            // the Insights page's filter state, one prepared result row and the learning factors of one build - values, not services
            __DIR__ . '/../src/Services/Insights/InsightsCriteria.php',
            __DIR__ . '/../src/Services/Insights/InsightsRow.php',
            __DIR__ . '/../src/Services/Insights/LearningFactors.php',
        ]);

    // framework.session.handler_id. After the Services load, which would otherwise
    // redefine it. The row TTL is explicit on purpose: the fallback of Symfony's own
    // handlers, ini_get('session.gc_maxlifetime'), is only right while
    // NativeSessionStorage::setOptions() gets to apply it, which it skips once headers
    // are sent or a session is active - in FrankenPHP workers that could silently
    // shrink the rows to php.ini's 24 minutes.
    $services->set(PostgresSessionHandler::class)
        ->arg('$lifetimeSeconds', param('loginLifetimeSeconds'));

    $services->set(\SpeedPuzzling\Web\Services\TimesBoardGuestCache::class)
        ->arg('$enabled', '%env(bool:TIMES_BOARD_GUEST_CACHE)%');

    $services->set(\SpeedPuzzling\Web\Services\HomeFeed\HomeFeedGuestCache::class)
        ->arg('$enabled', '%env(bool:HOME_FEED_GUEST_CACHE)%');

    $services->set(\SpeedPuzzling\Web\Services\TimesBoardSnapshot::class)
        ->arg('$enabled', '%env(bool:TIMES_BOARD_SNAPSHOT)%');

    // The bus's transaction (config/packages/messenger.php): Symfony's doctrine_transaction for every message but a
    // HandledOutsideTransaction one
    $services->set(\SpeedPuzzling\Web\Services\MessengerMiddleware\TransactionMiddleware::class)
        ->arg('$transaction', inline_service(\Symfony\Bridge\Doctrine\Messenger\DoctrineTransactionMiddleware::class)->args([service('doctrine')]));

    // Constraint validators with dependencies (EmailDomainAcceptsMailValidator) - autoconfigured as validators
    $services->load('SpeedPuzzling\\Web\\Validator\\', __DIR__ . '/../src/Validator/{*Validator.php}');
    // Symfony's validator of `Range` is ours: the limits as the site writes numbers
    $services->set('validator.range', \SpeedPuzzling\Web\Validator\PlainNumberRangeValidator::class)
        ->autoconfigure(false)
        ->args([service('property_accessor')->nullOnInvalid(), service('clock')->nullOnInvalid()])
        ->tag('validator.constraint_validator', ['alias' => \Symfony\Component\Validator\Constraints\RangeValidator::class]);

    $services->load('SpeedPuzzling\\Web\\Query\\', __DIR__ . '/../src/Query/**/{*.php}');
    $services->load('SpeedPuzzling\\Web\\BadgeConditions\\', __DIR__ . '/../src/BadgeConditions/**/{*.php}');
    $services->load('SpeedPuzzling\\Web\\Security\\', __DIR__ . '/../src/Security/**/{*.php}')
        ->exclude([
            __DIR__ . '/../src/Security/OAuth2User.php',
            __DIR__ . '/../src/Security/PatUser.php',
            __DIR__ . '/../src/Security/NativeWidgetUser.php',
            __DIR__ . '/../src/Security/ApiUser.php',
            __DIR__ . '/../src/Security/SignInLinkPasswordPrompt.php',
            __DIR__ . '/../src/Security/SocialRegistrationRequired.php',
            __DIR__ . '/../src/Security/SocialLoginFailed.php',
            __DIR__ . '/../src/Security/SignInCodeRejected.php',
            __DIR__ . '/../src/Security/LoginFormIncomplete.php',
        ]);

    // Single-use magic sign-in links (D18, issue #147): wraps the handler the
    // login_link firewall factory builds for the `main` firewall, so both the
    // issuing side (RequestSignInLinkHandler) and the consuming side (the
    // LoginLinkAuthenticator) go through the consumption bookkeeping.
    $services->set(\SpeedPuzzling\Web\Security\SingleUseLoginLinkHandler::class)
        ->decorate('security.authenticator.login_link_handler.main')
        ->arg('$inner', service('.inner'));
    $services->load('SpeedPuzzling\\Web\\EventSubscriber\\', __DIR__ . '/../src/EventSubscriber/**/{*.php}');

    // Sliding 30-day login. Neither argument is autowirable: the remember-me
    // handler is registered by the firewall factory under a per-firewall string
    // id (there is no RememberMeHandlerInterface alias), and the session options
    // are a container parameter rather than a service.
    $services->set(\SpeedPuzzling\Web\EventSubscriber\SlidingLoginCookiesSubscriber::class)
        ->arg('$rememberMeHandler', service('security.authenticator.remember_me_handler.main'))
        ->arg('$sessionOptions', param('session.storage.options'));

    // A remember-me sign-in that raced a sign-out ends signed out (same per-firewall handler id as above)
    $services->set(\SpeedPuzzling\Web\EventSubscriber\RememberMeSignInRaceGuard::class)
        ->arg('$rememberMeHandler', service('security.authenticator.remember_me_handler.main'));

    // API Resource Providers and Processors
    $services->load('SpeedPuzzling\\Web\\Api\\', __DIR__ . '/../src/Api/**/{*Provider.php,*Processor.php}');

    // The nested API DTOs are normalized with the same snake_case converter API Platform
    // uses for the resources themselves (config/packages/api_platform.php)
    $services->set(ApiDtoNormalizer::class)
        ->arg('$nameConverter', service('serializer.name_converter.camel_case_to_snake_case'));

    // A wrongly typed request field stays a 400 (API Platform 5 would answer 422) - see the class
    $services->set(\SpeedPuzzling\Web\Services\Api\TypeMismatchStaysBadRequest::class)
        ->decorate('api_platform.state.denormalization_violation_factory');

    // Components
    $services->load('SpeedPuzzling\\Web\\Component\\', __DIR__ . '/../src/Component/**/{*.php}');

    /** @see https://github.com/doctrine/migrations/issues/1406 */
    $services->set(FixDoctrineMigrationTableSchema::class)
        ->autoconfigure(false)
        ->arg('$dependencyFactory', service('doctrine.migrations.dependency_factory'))
        ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema']);

    // Custom RegexSchemaAssetFilter to avoid DBAL deprecation warning
    // Replaces the built-in schema_filter config with same regex pattern
    $services->set(RegexSchemaAssetFilter::class)
        ->args(['~^(?!tmp_|custom_)~'])
        ->tag('doctrine.dbal.schema_filter');

    // Short timeouts plus one immediate retry: a slow Hetzner answer costs a
    // few seconds, a dead object storage still degrades a request by seconds,
    // not minutes - and the upload spool catches what the retry does not.
    $services->set('app.storage.s3_http_client', HttpClientInterface::class)
        ->factory([ObjectStorageHttpClientFactory::class, 'create'])
        ->args([
            service('monolog.logger.object_storage'),
            null, // own transport - autowiring would hand it the framework http_client
            service(Sentry::class),
            service(ObjectStoragePatience::class),
        ]);

    // Measures how long a web request has waited - never the app's clock, which tests freeze
    $services->set(ObjectStoragePatience::class)
        ->arg('$clock', inline_service(MonotonicClock::class));

    // Amazon SES (docs/features/mass-mailing/README.md): stream marking, suppression and which transport sends
    // (SES first, the retry, the pause, the transactional fallback) sit in front of the mailer's transports; SNS
    // certificates and subscription confirmations are fetched with a client of their own (tests swap it,
    // config/services_test.php)
    $services->set(MailStreamRouting::class)
        ->decorate('mailer.transports')
        ->args([
            '$inner' => service('.inner'),
        ]);

    // ses+https (MAILER_DSN): Symfony's factory hands AsyncAws the framework's HTTP client, and AsyncAws adds its
    // retries (throttling, 5xx, a dropped connection) only to a client it creates itself - so the factory gets a
    // client of its own: retried twice (1 s, 2 s) and bounded, instead of PHP's 60 s socket timeout per wait
    $services->set('ses.http_client', RetryableHttpClient::class)
        ->args([
            inline_service(HttpClientInterface::class)
                ->factory([HttpClient::class, 'create'])
                ->args([['timeout' => 10, 'max_duration' => 20]]),
            inline_service(AwsRetryStrategy::class),
            2,
            service('logger'),
        ]);

    // The Puzzled pictures fetch their covers (up to 600 for the colour mosaic, 9 for a share card) from the internal
    // image proxy at once: a client of its own, because the framework's keeps 6 connections per host (600 covers = 100
    // rounds); how long one may take is given per request (PuzzledCoverFetcher::fetch())
    $services->set('puzzled_covers.http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['timeout' => 10, 'max_duration' => 20], \SpeedPuzzling\Web\Services\Puzzled\PuzzledCoverFetcher::CONCURRENT]);

    $services->set(\SpeedPuzzling\Web\Services\Puzzled\PuzzledCoverFetcher::class)
        ->arg('$httpClient', service('puzzled_covers.http_client'));

    $services->set('mailer.transport_factory.amazon', SesTransportFactory::class)
        ->args([service('event_dispatcher'), service('ses.http_client'), service('logger')])
        ->tag('mailer.transport_factory');

    $services->set('ses_events.http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['timeout' => 5, 'max_redirects' => 0]]);

    // Google Sheets' export for the data import (GoogleSheetFile; tests swap it, config/services_test.php): no redirect
    // is followed by the client - every hop is checked by hand - and every time bound is given per request
    $services->set('data_import.google_http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0]]);

    // A photo a player uploaded to Puzzle Tracker (ImportPhotoFile; tests swap it, config/services_test.php): the address is
    // the key to the photo, so a client of its own - no request log, no HTTP span ever sees it
    $services->set('data_import.photo_http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0]]);

    // YouTube's oEmbed for the Broadcast's stream (YoutubeOembed; tests swap it, config/services_test.php): only the video's
    // plain watch link is sent, every time bound is given per request
    $services->set('youtube_oembed.http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0]]);

    // Cloudflare's siteverify for the Turnstile check (tests swap it, config/services_test.php)
    $services->set('turnstile.http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0]]);

    // Cloudflare RealtimeKit (RealtimeKitApi; tests swap it, config/services_test.php): our account and app ids are in
    // every URL, so a client of its own - Sentry's HTTP spans and the framework client's request log never see them
    $services->set('realtimekit.http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0]]);

    $services->set(SnsMessageVerifier::class)
        ->args([
            '$httpClient' => service('ses_events.http_client'),
            '$cache' => service('sns_certificate_cache'),
            '$allowedTopicArns' => env('SES_EVENTS_TOPIC_ARNS'),
        ]);

    // AsyncAws logs every failed request at error level before it throws. The
    // caller decides what the failure means (a spooled upload, a missing file,
    // a 404 page), so these go to their own channel: kept in the logs for the
    // request URL they carry, kept out of Sentry (prod/monolog.php).
    $services->set(S3Client::class)
        ->args([
            '$configuration' => [
                Configuration::OPTION_REGION => env('S3_REGION'),
                Configuration::OPTION_ENDPOINT => env('S3_ENDPOINT'),
                Configuration::OPTION_ACCESS_KEY_ID => env('S3_ACCESS_KEY'),
                Configuration::OPTION_SECRET_ACCESS_KEY => env('S3_SECRET_KEY'),
                Configuration::OPTION_PATH_STYLE_ENDPOINT => true,
            ],
            '$httpClient' => service('app.storage.s3_http_client'),
            '$logger' => service('monolog.logger.object_storage'),
        ]);

    // S3 failover stack: oneup's `object_storage` filesystem uses FailoverS3Adapter
    // (config/packages/oneup_flysystem.php), which wraps the raw S3 adapter
    // with a local spool. The processor deliberately gets the raw adapter -
    // retries must not re-spool in a loop. Tests swap the two `app.storage.*`
    // adapter services for in-memory doubles (config/services_test.php).
    $services->set('app.storage.s3_adapter', AsyncAwsS3Adapter::class)
        ->args([
            service(S3Client::class),
            env('S3_BUCKET'),
        ]);

    $services->set('app.storage.spool_adapter', LocalFilesystemAdapter::class)
        ->args([
            env('UPLOAD_SPOOL_DIR'),
            null,
            \LOCK_EX,
            LocalFilesystemAdapter::DISALLOW_LINKS,
            null,
            true, // lazyRootCreation: dev/test must not require the dir upfront
        ]);

    // Result share images (ResultImageCache) live on local disk, never in the bucket. Production mounts a volume
    // shared by web, api and the cron containers here (lily.srv compose.yaml); without it each container keeps
    // its own cards and the prune cron cannot reach them.
    $services->set('app.storage.result_images_adapter', LocalFilesystemAdapter::class)
        ->args([
            env('RESULT_IMAGES_DIR'),
            null,
            \LOCK_EX,
            LocalFilesystemAdapter::DISALLOW_LINKS,
            null,
            true, // lazyRootCreation
        ]);

    $services->set('app.storage.result_images', Filesystem::class)
        ->args([service('app.storage.result_images_adapter')]);

    $services->set(ResultImageCache::class)
        ->arg('$filesystem', service('app.storage.result_images'));

    // Preview cards of galleries and event photos (docs/features/galleries.md §5.3) - the same local disk, under cards/
    $services->set(CardCache::class)
        ->arg('$filesystem', service('app.storage.result_images'));

    $services->set(UploadSpool::class)
        ->arg('$spoolAdapter', service('app.storage.spool_adapter'));

    $services->set(FailoverS3Adapter::class)
        ->arg('$inner', service('app.storage.s3_adapter'));

    $services->set(UploadSpoolProcessor::class)
        ->arg('$s3Adapter', service('app.storage.s3_adapter'));

    // The revenue ledger reads Stripe through this (docs/features/revenue.md) - tests swap in a fake
    $services->alias(\SpeedPuzzling\Web\Services\Revenue\StripeRevenueReader::class, \SpeedPuzzling\Web\Services\Revenue\StripeApiRevenueReader::class);

    $services->set(StripeClient::class)
        ->args([
            param('stripeApiKey'),
        ]);

    // Empty = the monthly/yearly plan switch is off (docs/features/stripe.md "Switching plans")
    $services->set(\SpeedPuzzling\Web\Services\Membership\MembershipPlanSwitching::class)
        ->arg('$portalConfigurationId', '%env(STRIPE_PLAN_SWITCH_PORTAL_CONFIGURATION)%');

    $services->set(StripeWebhookHandler::class)
        ->args([
            param('stripeWebhookSecret'),
        ]);

    // In-app store billing (docs/features/mobile-apps/research/H-billing-verification.md): the stores' server APIs
    // through one client (tests swap it, config/services_test.php); credentials from env, empty = every call fails
    $services->set('store_billing.http_client', HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0]]);

    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier::class)
        ->arg('$bundleId', '%env(trim:string:APP_STORE_BUNDLE_ID)%')
        ->arg('$appAppleId', '%env(trim:string:APP_STORE_APP_APPLE_ID)%')
        ->arg('$trustedRootsDer', null);

    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreServerApi::class)
        ->arg('$httpClient', service('store_billing.http_client'))
        ->arg('$cache', service('store_billing_token_cache'))
        ->arg('$keyId', '%env(trim:string:APP_STORE_SERVER_API_KEY_ID)%')
        ->arg('$issuerId', '%env(trim:string:APP_STORE_SERVER_API_ISSUER_ID)%')
        ->arg('$privateKey', '%env(string:APP_STORE_SERVER_API_PRIVATE_KEY)%')
        ->arg('$bundleId', '%env(trim:string:APP_STORE_BUNDLE_ID)%');

    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\Apple\AppleIntroOfferEligibilitySigner::class)
        ->arg('$keyId', '%env(trim:string:APP_STORE_SERVER_API_KEY_ID)%')
        ->arg('$issuerId', '%env(trim:string:APP_STORE_SERVER_API_ISSUER_ID)%')
        ->arg('$privateKey', '%env(string:APP_STORE_SERVER_API_PRIVATE_KEY)%')
        ->arg('$bundleId', '%env(trim:string:APP_STORE_BUNDLE_ID)%');

    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayDeveloperApi::class)
        ->arg('$httpClient', service('store_billing.http_client'))
        ->arg('$cache', service('store_billing_token_cache'))
        ->arg('$packageName', '%env(trim:string:GOOGLE_PLAY_PACKAGE_NAME)%')
        ->arg('$serviceAccountJson', '%env(string:GOOGLE_PLAY_SERVICE_ACCOUNT_JSON)%');

    $services->set(\SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch::class)
        ->arg('$iosPublicSince', '%env(trim:string:APP_PUBLIC_SINCE_IOS)%')
        ->arg('$androidPublicSince', '%env(trim:string:APP_PUBLIC_SINCE_ANDROID)%');

    $services->set(\SpeedPuzzling\Web\Services\Native\StreakWidget::class)
        ->arg('$public', '%env(bool:STREAK_WIDGET_PUBLIC)%');

    $services->set(\SpeedPuzzling\Web\Services\AppAnalytics\AppStoreReports::class)
        ->arg('$httpClient', service('store_billing.http_client'))
        ->arg('$appAppleId', '%env(trim:string:APP_STORE_APP_APPLE_ID)%')
        ->arg('$keyId', '%env(trim:string:APP_STORE_CONNECT_KEY_ID)%')
        ->arg('$issuerId', '%env(trim:string:APP_STORE_CONNECT_ISSUER_ID)%')
        ->arg('$privateKey', '%env(string:APP_STORE_CONNECT_PRIVATE_KEY)%');

    $services->set(\SpeedPuzzling\Web\Services\AppAnalytics\GooglePlayReports::class)
        ->arg('$httpClient', service('store_billing.http_client'))
        ->arg('$bucket', '%env(trim:string:GOOGLE_PLAY_REPORTS_BUCKET)%')
        ->arg('$packageName', '%env(trim:string:GOOGLE_PLAY_PACKAGE_NAME)%')
        ->arg('$serviceAccountJson', '%env(string:GOOGLE_PLAY_SERVICE_ACCOUNT_JSON)%');

    $services->set(\SpeedPuzzling\Web\Services\AppAnalytics\StoreLinks::class)
        ->arg('$appStoreAppId', '%env(trim:string:APP_STORE_APP_APPLE_ID)%')
        ->arg('$appStoreProviderToken', '%env(trim:string:APP_STORE_PROVIDER_TOKEN)%')
        ->arg('$googlePlayPackageName', '%env(trim:string:GOOGLE_PLAY_PACKAGE_NAME)%');

    $services->set(\SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayPushVerifier::class)
        ->arg('$audience', '%env(trim:string:GOOGLE_PLAY_PUSH_AUDIENCE)%')
        ->arg('$serviceAccountEmail', '%env(trim:string:GOOGLE_PLAY_PUSH_SERVICE_ACCOUNT_EMAIL)%');

    // Dedicated Guzzle client for the league social-login providers: a named
    // service so tests can swap in a MockHandler-backed client and no real
    // provider HTTP ever happens in the test suite
    $services->set('social_login.http_client', \GuzzleHttp\Client::class);

    $services->set(\SpeedPuzzling\Web\Services\SocialLogin\SocialLoginProviders::class)
        ->arg('$httpClient', service('social_login.http_client'));

    // Fetches Apple's and Microsoft's JWKS through the same (test-mockable) client
    $services->set(\SpeedPuzzling\Web\Services\SocialLogin\CachedJwks::class)
        ->arg('$httpClient', service('social_login.http_client'));

    // The deprecated Sentry\Monolog\Handler (removed in sentry/sentry 5.0) was split
    // in two, and both are needed. Both start at Warning: warnings are problems we want
    // to see too. This one captures log messages - and deliberately SKIPS every record
    // carrying an 'exception' in its context...
    $services->set(LogToSentryIssueHandler::class)
        ->args([
            Level::Warning,
            true, // bubble
            true, // fillExtraContext
        ]);

    // ...which is exactly what this one captures: uncaught exceptions (Symfony logs
    // them with the exception attached) and every `'exception' => $e` log call. With
    // only the handler above, none of them reached Sentry from 2026-07-12 until this
    // was added.
    $services->set(ExceptionToSentryIssueHandler::class)
        ->args([
            Level::Warning,
            true, // bubble
        ]);

    // Sentry Breadcrumb Handler for capturing logs as breadcrumbs
    $services->set(SentryBreadcrumbHandler::class)
        ->args([
            Level::Info,
        ]);

    // API usage counters (docs/features/api/usage-statistics.md) live in their own
    // Redis (`redis-state`: noeviction + AOF). Lazy: the subscriber is built on every
    // request, the connection only on an API request. Short timeouts - the counting
    // runs after the response, but it still holds a FrankenPHP thread while it waits.
    $services->set('api_usage.redis', \Redis::class)
        ->factory([RedisAdapter::class, 'createConnection'])
        ->args([
            env('REDIS_STATE_DSN'),
            ['class' => \SpeedPuzzling\Web\Services\RestingRedis::class, 'lazy' => true, 'timeout' => 0.5, 'read_timeout' => 0.5],
        ]);

    $services->set(RedisApiUsageCounter::class)
        ->arg('$redis', service('api_usage.redis'));

    $services->alias(ApiUsageCounter::class, RedisApiUsageCounter::class);

    // Home feed counters (feed_daily_stats, docs/features/home-feed/ranking.md): redis-state, the API usage counters'
    // connection - config/services_test.php keeps the in-process double
    $services->set(\SpeedPuzzling\Web\Services\HomeFeed\RedisFeedStatsCounter::class)
        ->arg('$redis', service('api_usage.redis'));
    $services->alias(\SpeedPuzzling\Web\Services\HomeFeed\FeedStatsCounter::class, \SpeedPuzzling\Web\Services\HomeFeed\RedisFeedStatsCounter::class);

    // Pair/team estimates (docs/features/pair-team-predictions/README.md): the UI reads every line-up estimate through
    // the forward path of model v2 (one statement per call); NullLineUpEstimateSource here would switch them off -
    // config/services_test.php swaps in a fake with realistic estimates that can hand calls to the real source
    $services->alias(\SpeedPuzzling\Web\Services\Insights\LineUpEstimateSource::class, \SpeedPuzzling\Web\Services\Insights\GroupLineUpEstimateSource::class);

    // Online competitions (docs/features/online-competitions/): presence in redis-state (the API usage counters'
    // connection), evidence in object storage - config/services_test.php keeps the in-process doubles
    $services->set(RedisOnlinePresence::class)
        ->arg('$redis', service('api_usage.redis'));
    $services->alias(OnlinePresence::class, RedisOnlinePresence::class);
    // "Get ready for …" tapped on the page of a round that is over (OnlineAccess) - redis-state too
    $services->alias(\SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps::class, \SpeedPuzzling\Web\Services\OnlineRounds\RedisNextRoundTaps::class);

    // Competitor heartbeats (competition toolkit reliability hardening T2): redis-state too, never Postgres -
    // config/services_test.php keeps the in-process double
    $services->set(\SpeedPuzzling\Web\Services\CompetitionToolkit\RedisCompetitorHeartbeats::class)
        ->arg('$redis', service('api_usage.redis'));
    $services->alias(\SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitorHeartbeats::class, \SpeedPuzzling\Web\Services\CompetitionToolkit\RedisCompetitorHeartbeats::class);

    // The participant API's rate limits (OnlineParticipantApi): every link is a possibly hostile client, so the count
    // must hold when many requests come at the same moment - one atomic Lua call per request on the cache Redis
    // (RedisSlidingWindowLimiterFactory). Framework limiters count in PHP: without a lock parallel requests all pass,
    // and a lock on Redis makes every waiting request sleep in 100 ms steps on a PHP worker (measured:
    // docs/features/online-competitions/README.md §6). Short timeouts - the heartbeat never waits long; a Redis that
    // does not answer lets the request through. config/services_test.php points the API at framework limiters.
    $services->set('online_rate_limiter.redis', \Redis::class)
        ->factory([RedisAdapter::class, 'createConnection'])
        ->args([
            env('REDIS_CACHE_DSN'),
            ['class' => \SpeedPuzzling\Web\Services\RestingRedis::class, 'lazy' => true, 'timeout' => 0.5, 'read_timeout' => 0.5],
        ]);

    $onlineRateLimits = [
        // Per client IP, before anything else: links guessed at, or one network flooding. Generous - a club or a
        // family on one connection: 150 phones in one hall beat 3,000 times a minute before the start (one every 3 s,
        // round_state.js HEARTBEAT_BEFORE_START_MS), with their photos and state fetches on top
        'online_participant_ip' => 6_000,
        // Per link: a phone sends a heartbeat every 3 s before the start, event batches, photo uploads every 10 s before the start and
        // the state fetches around it - a few dozen requests a minute even with two devices on one link
        'online_participant' => 300,
        // Per link, heartbeats alone (OnlineParticipantApi::admitHeartbeat() - the address does not count): every 3 s before
        // the start = 20 a minute per device, so four devices and a few reloads stay far below
        'online_heartbeat' => 300,
        // Per link and endpoint: event batches (up to 50 events each) and presigned uploads - far above a phone
        // catching up after an outage, far below a flood of rows
        'online_participant_events' => 60,
        'online_participant_media' => 60,
        // Who is who (`…/people`, live video only) counts on its own, per IP and per link, so that a heartbeat is never
        // refused because of it: a page reads at most every 3 s (people.js), mostly once a minute
        'online_people_ip' => 6_000,
        'online_people' => 90,
    ];

    foreach ($onlineRateLimits as $name => $limit) {
        $services->set('online_rate_limiter.' . $name, RedisSlidingWindowLimiterFactory::class)
            ->args([
                '$redis' => service('online_rate_limiter.redis'),
                '$id' => $name,
                '$limit' => $limit,
                '$intervalSeconds' => 60,
                '$keyPrefix' => 'online_rate_limit:',
            ]);
    }

    $services->set(OnlineParticipantApi::class)
        ->arg('$onlineParticipantIpLimiter', service('online_rate_limiter.online_participant_ip'))
        ->arg('$onlineParticipantLimiter', service('online_rate_limiter.online_participant'))
        ->arg('$onlineHeartbeatLimiter', service('online_rate_limiter.online_heartbeat'))
        ->arg('$onlineParticipantEventsLimiter', service('online_rate_limiter.online_participant_events'))
        ->arg('$onlineParticipantMediaLimiter', service('online_rate_limiter.online_participant_media'))
        ->arg('$onlinePeopleIpLimiter', service('online_rate_limiter.online_people_ip'))
        ->arg('$onlinePeopleLimiter', service('online_rate_limiter.online_people'));

    // The circuit breaker's failure counters (OnlineStoreBreaker) - asked only while a second store is configured
    $services->set(OnlineStoreBreaker::class)
        ->arg('$redis', service('api_usage.redis'));

    // The primary store is the site's bucket: the server reaches it through the site's S3Client, a browser through
    // ONLINE_MEDIA_PUBLIC_ENDPOINT (empty = S3_ENDPOINT, production's public Hetzner endpoint). The online media's own
    // bucket (ONLINE_MEDIA_PRIMARY_*) takes new uploads while it is configured; the second store is optional (empty
    // endpoint = none).
    $services->set(OnlineMediaStores::class)
        ->args([
            '$primaryClient' => service(S3Client::class),
            '$primaryRegion' => env('S3_REGION'),
            '$primaryBucket' => env('S3_BUCKET'),
            '$primaryAccessKey' => env('S3_ACCESS_KEY'),
            '$primarySecretKey' => env('S3_SECRET_KEY'),
            '$primaryPublicEndpoint' => env('ONLINE_MEDIA_PUBLIC_ENDPOINT')->default('online_media_s3_endpoint'),
            '$secondaryEndpoint' => env('ONLINE_MEDIA_SECONDARY_ENDPOINT'),
            '$secondaryRegion' => env('ONLINE_MEDIA_SECONDARY_REGION'),
            '$secondaryBucket' => env('ONLINE_MEDIA_SECONDARY_BUCKET'),
            '$secondaryAccessKey' => env('ONLINE_MEDIA_SECONDARY_ACCESS_KEY'),
            '$secondarySecretKey' => env('ONLINE_MEDIA_SECONDARY_SECRET_KEY'),
            '$secondaryPathStyle' => env('ONLINE_MEDIA_SECONDARY_PATH_STYLE')->bool(),
            '$httpClient' => service('app.storage.s3_http_client'),
            '$logger' => service('monolog.logger.object_storage'),
            // The CV worker of the completeness check reads by URLs made for this one (OnlineCvInputs)
            '$primaryServerEndpoint' => env('S3_ENDPOINT'),
            // The online media's own bucket (venue.md §6: Cloudflare R2, EU) - empty endpoint = new uploads stay in S3_BUCKET
            '$dedicatedEndpoint' => env('ONLINE_MEDIA_PRIMARY_ENDPOINT'),
            '$dedicatedRegion' => env('ONLINE_MEDIA_PRIMARY_REGION'),
            '$dedicatedBucket' => env('ONLINE_MEDIA_PRIMARY_BUCKET'),
            '$dedicatedAccessKey' => env('ONLINE_MEDIA_PRIMARY_ACCESS_KEY'),
            '$dedicatedSecretKey' => env('ONLINE_MEDIA_PRIMARY_SECRET_KEY'),
            '$dedicatedPathStyle' => env('ONLINE_MEDIA_PRIMARY_PATH_STYLE')->bool(),
            // The own bucket set only in part is said here, once per worker process (Sentry)
            '$configurationLogger' => service('logger'),
        ]);
    $services->alias(OnlineMediaStorage::class, S3OnlineMediaStorage::class);
    // The time-lapse worker's ffmpeg (venue.md §5) - tests swap in FakeOnlineTimelapseFfmpeg (config/services_test.php)
    $services->alias(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseFfmpeg::class, \SpeedPuzzling\Web\Services\OnlineRounds\ProcessOnlineTimelapseFfmpeg::class);

    // Sentry Traces Sampler with profiling trigger support
    $services->set(SentryTracesSampler::class)
        ->arg('$profilingSecret', env('PROFILING_TRIGGER_SECRET'))
        ->arg('$defaultTracesSampleRate', env('SENTRY_TRACES_SAMPLE_RATE')->float());

    $services->set('sentry.traces_sampler', \Closure::class)
        ->factory([service(SentryTracesSampler::class), '__invoke']);

    // No personal link's token of an online competition reaches Sentry, and nothing a player typed into their own
    // fields - the SDK attaches the request body to every event (config/packages/sentry.php, SentryBeforeSend)
    $services->set('sentry.before_send', \Closure::class)
        ->factory([service(SentryBeforeSend::class), 'beforeSend']);
    $services->set('sentry.before_breadcrumb', \Closure::class)
        ->factory([service(SentryBeforeSend::class), 'beforeBreadcrumb']);

    // APNs and FCM get an HTTP client of their own, without the framework's logger: an APNs request URL ends in the
    // phone's push token, and the http_client channel's info lines would carry it into Sentry breadcrumbs and Loki
    // (docs/features/mobile-apps/push-notifications.md). Not autoconfigured, so nobody hands it a logger
    $services->set('push.http_client', HttpClientInterface::class)
        ->factory([\Symfony\Component\HttpClient\HttpClient::class, 'create'])
        ->args([['max_duration' => 20]])
        ->autowire(false)
        ->autoconfigure(false);
    $services->set(\SpeedPuzzling\Web\Services\Push\ApnsClient::class)
        ->arg('$httpClient', service('push.http_client'));
    $services->set(\SpeedPuzzling\Web\Services\Push\FcmClient::class)
        ->arg('$httpClient', service('push.http_client'));
};
