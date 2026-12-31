<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Value\AccountDeletionToken;
use SpeedPuzzling\Web\Value\PasswordResetToken;
use Symfony\Component\Routing\RouterInterface;

/**
 * Which links on this site open the apps instead of the browser (universal links on iOS, App Links on Android -
 * docs/features/mobile-apps/links-and-quick-actions.md). A short allow-list on purpose: Android compiles its match list
 * into the binary (`android/app/src/main/AndroidManifest.xml`, pinned to this list by NativeAppLinksTest), and every
 * page that sells membership (`#[NotInNativeApp]`), a voucher link or the membership page must stay in the browser -
 * NativeAppLinksTest walks the whole router and fails when such a route, or any route not listed here, would match.
 *
 * Each link is the exact shape of one route - an id path segment is a 36-character UUID (a token one its own fixed
 * length, TOKEN_PARAMETERS), nothing below it - so a new route under the same prefix (a PNG, a Turbo-less page,
 * `/password-reset/sent`) never opens the app by accident.
 *
 * The value is the tab the shell opens the link in (path configuration property `tab`, NativePathConfiguration).
 */
final readonly class NativeAppLinks
{
    /**
     * Route => the app tab it opens in. Changing this list needs a new binary for Android (the manifest) - keep it short.
     */
    public const array ROUTES = [
        'puzzle_detail' => 'puzzles',
        'puzzle_result_detail' => 'puzzles',
        // A box with several puzzles, beside its puzzles
        'puzzle_box' => 'puzzles',
        'player_profile' => 'community',
        // All results of a player: under the profile, in its tab
        'player_results' => 'community',
        // A player's short link /@code: 302 to the profile (docs/features/profile-link.md)
        'profile_link' => 'community',
        // The e-mailed sign-in link: opened in the app it signs the app in (the GET only renders a self-submitting form)
        'sign_in_link_check' => 'profile',
        // The e-mailed address confirmation (registration, a changed e-mail): the token proves the mailbox, the page
        // confirms and shows the outcome - grants no session, idempotent (StateChangingGetRoutesTest)
        'verify_email' => 'profile',
        // The e-mailed password reset: the form opens as the sign-in funnel's sheet, its POST signs the app in
        'password_reset' => 'profile',
        // The e-mailed account deletion (App Store 5.1.1(v): delete the account without leaving the app): the GET only
        // shows the last-chance page, the deletion is its CSRF + checkbox POST; signed in to another account it asks
        // first (ConfirmAccountDeletionController)
        'confirm_account_deletion' => 'profile',
        // The Home tab itself (/app/home, one redirect to the Hub or a guest's welcome page): the App Store's in-app
        // event "Puzzled 2026" links here - its Puzzled card is on the Home (AppHomeLinkController)
        'app_home_link' => 'home',
        // "Your registration" of the registration e-mails (docs/features/competitions-management/registration.md): in the tab
        // the event notifications open in (PushCategory::tab()). The personal link of somebody without an account
        // (guest_registration_link) stays in the browser: its address is the secret
        'my_registration' => 'home',
        // The QR code of a stopwatch for several people (docs/features/stopwatch.md "The join address"): the address is in
        // the Android build before the feature exists. In the tab of the stopwatch's quick action
        'stopwatch_join' => 'add',
    ];

    /**
     * Path parameters that are not an id: route => parameter => the token's exact length (lower-case hex).
     *
     * @var array<string, array<string, int>>
     */
    private const array TOKEN_PARAMETERS = [
        'password_reset' => ['token' => PasswordResetToken::LENGTH],
        'confirm_account_deletion' => ['token' => AccountDeletionToken::LENGTH],
        'stopwatch_join' => ['token' => 32],
    ];

    /** The route whose parameter is a player's code (ProfileLinkUrl): one shape per length, `{code:3}` … `{code:8}` */
    private const string CODE_ROUTE = 'profile_link';

    /** Every other path parameter of a linked route is an id - a UUID in the URL. */
    private const string ID = '{id}';

    /** A token parameter in a path template: `{hex:<length>}` */
    private const string TOKEN_PLACEHOLDER = '/\{(?:hex|code):(\d+)\}/';

    private const string ID_GLOB = '????????-????-????-????-????????????';

    private const string ID_ANDROID = '........-....-....-....-............';

    private const string ID_REGEX = '[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}';

    public function __construct(
        private RouterInterface $router,
    ) {
    }

    /**
     * Path templates of every linked route in every locale, an id written as `{id}` (e.g. `/en/puzzle/{id}`), a token
     * as `{hex:<length>}` (`/password-reset/{hex:64}`).
     *
     * @return array<string, string> path template => route (canonical name)
     */
    public function pathTemplates(): array
    {
        $templates = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (!array_key_exists($canonical, self::ROUTES)) {
                continue;
            }

            if ($canonical === self::CODE_ROUTE) {
                for ($length = ProfileLinkUrl::CODE_MIN_LENGTH; $length <= ProfileLinkUrl::CODE_MAX_LENGTH; $length++) {
                    $templates[str_replace('{code}', '{code:' . $length . '}', $route->getPath())] = $canonical;
                }

                continue;
            }

            $tokens = self::TOKEN_PARAMETERS[$canonical] ?? [];
            $template = (string) preg_replace_callback(
                '/\{([^}]+)\}/',
                static fn (array $match): string => isset($tokens[$match[1]]) ? '{hex:' . $tokens[$match[1]] . '}' : self::ID,
                $route->getPath(),
            );

            $templates[$template] = $canonical;
        }

        ksort($templates);

        return $templates;
    }

    /**
     * `applinks` components of the apple-app-site-association file. Each path both as text and percent-encoded (the
     * Japanese ones differ): which form iOS compares is not documented clearly enough to bet a link on it.
     *
     * @return list<array{'/': string, comment: string}>
     */
    public function appleComponents(): array
    {
        $components = [];

        foreach ($this->pathTemplates() as $template => $route) {
            foreach (self::variants($template) as $path) {
                $glob = (string) preg_replace_callback(
                    self::TOKEN_PLACEHOLDER,
                    static fn (array $match): string => str_repeat('?', (int) $match[1]),
                    str_replace(self::ID, self::ID_GLOB, $path),
                );
                $components[] = ['/' => $glob, 'comment' => $route];
            }
        }

        return $components;
    }

    /**
     * `android:pathPattern` values of the App Links intent filter (Android matches the decoded path, so text only).
     *
     * @return list<string>
     */
    public function androidPathPatterns(): array
    {
        return array_map(
            static fn (string $template): string => (string) preg_replace_callback(
                self::TOKEN_PLACEHOLDER,
                static fn (array $match): string => str_repeat('.', (int) $match[1]),
                str_replace(self::ID, self::ID_ANDROID, $template),
            ),
            array_keys($this->pathTemplates()),
        );
    }

    /**
     * Path configuration regexes (anchored, query allowed) of the links that open in the given tab.
     *
     * @return list<string>
     */
    public function patternsForTab(string $tab): array
    {
        $patterns = [];

        foreach ($this->pathTemplates() as $template => $route) {
            if (self::ROUTES[$route] !== $tab) {
                continue;
            }

            foreach (self::variants($template) as $path) {
                $escaped = (string) preg_replace('/[.\\\\+*?\[\]^$(){}|]/', '\\\\$0', $path);
                $regex = (string) preg_replace_callback(
                    '/\\\\\{(hex|code):(\d+)\\\\\}/',
                    static fn (array $match): string => ($match[1] === 'hex' ? '[0-9a-f]{' : '[0-9A-Za-z]{') . $match[2] . '}',
                    str_replace(preg_quote(self::ID, '/'), self::ID_REGEX, $escaped),
                );
                $patterns[] = '^' . $regex . '(?:\?.*)?$';
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * @return list<string>
     */
    private static function variants(string $template): array
    {
        $encoded = implode('/', array_map(
            static fn (string $segment): string => str_starts_with($segment, '{') || str_starts_with($segment, '@{') ? $segment : rawurlencode($segment),
            explode('/', $template),
        ));

        return $encoded === $template ? [$template] : [$template, $encoded];
    }
}
