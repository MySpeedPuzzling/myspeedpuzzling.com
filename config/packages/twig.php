<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\Email\EmailHtmlToTextConverter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SocialLogin\SocialLoginSettings;
use SpeedPuzzling\Web\Services\Organizations\ViewerOrganizing;
use SpeedPuzzling\Web\Services\Unlisted\ViewerUnlistedPuzzles;

return App::config([
    'twig' => [
        'form_themes' => ['bootstrap_5_layout.html.twig'],
        'date' => [
            'timezone' => 'Europe/Prague',
        ],
        'globals' => [
            'ga_tracking' => '%env(GA_TRACKING)%',
            'logged_user' => '@' . RetrieveLoggedUserProfile::class,
            'get_notifications' => '@' . GetNotifications::class,
            'get_conversations' => '@' . GetConversations::class,
            'mercure_public_url' => '%env(MERCURE_PUBLIC_URL)%',
            'images_base_url' => '%env(NGINX_PROXY_BASE_URL)%',
            // Social login (auth hardening PR 2): which provider buttons render.
            // Depends on configuration only, never on the visitor, so every
            // visitor of /login and /register gets the same buttons.
            'social_login' => '@' . SocialLoginSettings::class,
            // Meta app id for the fb:app_id Open Graph tag (empty = tag omitted)
            'facebook_app_id' => '%env(trim:string:FACEBOOK_APP_ID)%',
            // "Instagram story" in the picture editor of the apps - see docs/features/feature_flags.md (empty = no button)
            'instagram_stories_app_id' => '%env(trim:string:INSTAGRAM_STORIES_APP_ID)%',
            // The apps' native top bar layout (docs/features/mobile-apps/native-chrome.md "Top bar"): 1, 2 or 3,
            // default 1 - switching is an env change, no release (the shells draw whichever layout the page sends)
            'native_top_bar_variant' => '%nativeTopBarVariant%',
            // Pairs & teams picker rollout - see docs/features/feature_flags.md
            'pairs_teams_picker_public' => '%pairsTeamsPickerPublic%',
            // Background photo uploads (kill switch) - see docs/features/feature_flags.md
            'direct_photo_uploads' => '%directPhotoUploads%',
            // Photos of the player's own copy (docs/features/collections/home-collection/) - see docs/features/feature_flags.md
            'copy_photos' => '%copyPhotos%',
            // The sandbox (docs/features/sandbox/README.md): its banner + noindex meta, and where it is for developers
            'sandbox' => '%sandbox%',
            'sandbox_url' => '%env(trim:string:SANDBOX_URL)%',
            // Whether the menu shows "Unlisted puzzles" - remembered in the session, never a statement per page
            'viewer_unlisted' => '@' . ViewerUnlistedPuzzles::class,
            // What the signed-in player organizes ("Manage events" in the menu, links on the own profile) - the same
            'viewer_organizing' => '@' . ViewerOrganizing::class,
        ],
        'paths' => [
            '%kernel.project_dir%/public/img' => 'images',
            '%kernel.project_dir%/public/css' => 'styles',
        ],
        // The plain-text part of e-mails keeps links and paragraphs (Symfony's default strip_tags() drops every URL)
        'mailer' => [
            'html_to_text_converter' => EmailHtmlToTextConverter::class,
        ],
    ],
]);
