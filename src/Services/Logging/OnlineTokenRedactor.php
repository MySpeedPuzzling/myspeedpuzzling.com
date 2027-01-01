<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Logging;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueCheckInRepeat;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use SpeedPuzzling\Web\Value\OnlinePairingCodeText;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;

/**
 * A personal link's token is the access right to a participant's online competition (docs/features/online-
 * competitions/README.md §5.4), a claim link's token links a participant to an account - neither may reach Sentry or the
 * logs. Replaces with REDACTED:
 * - every token in a link's path: `/api/compete/<token>`, `/<locale>/compete/<token>`, `/compete/<token>` (the link
 *   without a language, stream RP), `/soutezit/<token>` (the Czech page) - also with JSON-escaped (`\/`) or URL-encoded
 *   (`%2F`) slashes;
 * - every personal claim link's token (docs/features/competitions-management/participant-linking.md §6.5, R4): the
 *   claim page `/<locale>/claim/<token>` and the link without a language `/claim/<token>` - a claim token links whoever
 *   opens it signed in;
 * - every e-mailed account link's token: the account deletion `/delete-account/<token>`, the password reset
 *   `/password-reset/<token>` and `/undo-email-change/<token>` (64 hex, each a power over an account for an hour or days; `send_default_pii` sends the URL and the
 *   Referer) - by the routes' loose shape, so a truncated token or one with junk appended goes too;
 * - every shared stopwatch's code (docs/features/stopwatch.md "The join address": whoever has it may join): `/s/<token>`, the
 *   same way as the account links;
 * - every gallery link's token (docs/features/galleries.md §3.4: whoever has it sees the gallery): the short link
 *   `/g/<token>` and the card `/g/<token>/card-<version>.jpg`, the page at every localised path (`/galerie/`,
 *   `/<locale>/galerie/`, `/en/gallery/`, `/es/galeria/`, `/ja/ギャラリー/` - the Japanese one also percent-encoded);
 * - every join link's token (docs/features/online-competitions/join-link.md §3.4: whoever has it may join the event's
 *   rounds): `/join/<token>`, `/<locale>/join/<token>`, `/pripojit/<token>` (the Czech page);
 * - the current request's own token wherever it appears (route parameters, query parameters of a logged statement),
 *   when the request is one of the `compete_*`, `participant_claim*` or `online_join*` routes, a gallery link's route
 *   (`gallery_link`, `gallery`, `gallery_card`), or the account deletion / password reset page - and on the join page
 *   also the personal link the browser's join cookie holds (OnlineJoinCookie); on the pairing page's POST the pairing
 *   code typed there (venue.md §4 - in the body, which Sentry sends);
 * - on the online venue's routes (`online_venue*`, docs/features/online-competitions/venue.md §3) the secrets of its three
 *   cookies (OnlineVenueCookie): a guest's personal link, a waiting check-in's secret and "Send your time"'s sender key
 *   (venue-parts.md §5) - the venue's URLs carry none -
 *   and the one its check-in form posts (the same kind of secret, before the check-in is made); the door's QR key in its
 *   cookie and in the address, and the remembered device's signed check-in (venue.md §3 "As built: the door");
 * - every program link's token of the Broadcast (`/program/<token>`, venue-parts.md §3 "As built: B": whoever has it
 *   watches the event's puzzle cameras), also on the routes `online_program*` from the request; a commentator seat's
 *   link (`/broadcast-seat/<token>`, B3: whoever has it talks on the broadcast) the same, on `online_broadcast_seat*`;
 * - every venue door key as a query parameter (`?k=` / `&k=` / a query string starting with `k=`, 22 characters), on any
 *   address and without a request - the QR code's address is `/play/{slug}?k=<key>`.
 * Used by RedactOnlineTokensProcessor (Monolog) and OnlineTokenSentryScrubber (Sentry), both through redactReport(), which
 * also takes the values of a row the database refused out of its error (RefusedRowText). Stateless - the current token
 * is read from the request stack each time.
 */
final readonly class OnlineTokenRedactor
{
    public const string REDACTED = '[redacted]';
    /** In place of a whole text the patterns failed on (a PCRE limit): it may hold a token, and an empty text would hide that */
    public const string UNREADABLE = '[left out: this text could not be checked for private links]';

    private const string SLASH = '(?:\\\\?/|%2F)';
    private const string TOKEN_CHARACTER = '[1-9A-HJ-NP-Za-km-z]';
    private const int MAX_DEPTH = 8;
    private const int MAX_CHAIN = 30;

    /**
     * The e-mailed account links whose path carries a token (AccountDeletionToken, PasswordResetToken: 64 hex), and the code
     * of a shared stopwatch (32 hex). Matched by
     * the routes' own loose shape (`[0-9a-zA-Z]{1,128}`, so a wrapped or truncated link still reaches them) from 16
     * characters on - a token cut short or with junk appended is still most of a secret; shorter paths (`sent`) are not.
     */
    private const array ACCOUNT_LINK_ROUTES = ['confirm_account_deletion', 'password_reset', 'undo_email_change', 'stopwatch_join', 'stopwatch_join_by_code'];
    private const string ACCOUNT_TOKEN_SHAPE = '[0-9a-zA-Z]{16,}';
    private const string ACCOUNT_TOKEN = '/^' . self::ACCOUNT_TOKEN_SHAPE . '$/';

    /** The routes whose `token` is a gallery link's (docs/features/galleries.md §5.3, §5.4) - `gallery` is localised */
    private const array GALLERY_ROUTES = ['gallery_link', 'gallery', 'gallery_card'];

    /** The gallery page's path in each language, `/g` the short link (and its card) - the Japanese one also percent-encoded */
    private const string GALLERY_SEGMENT = '(?:g|galerie|gallery|galeria|ギャラリー|%E3%82%AE%E3%83%A3%E3%83%A9%E3%83%AA%E3%83%BC)';

    /**
     * The online venue QR code's door key as a query parameter (VenueDoorKeys::QUERY_PARAMETER, `k`): `?k=`, `&k=`, a
     * query string that starts with it (Sentry's `query_string`), also URL-encoded - a 22-character key only
     */
    private const string DOOR_KEY_PATTERN = '/(^|[?&]|%(?:25)?3F|%(?:25)?26)(k(?:=|%(?:25)?3D))([1-9A-HJ-NP-Za-km-z]{22})(?![1-9A-HJ-NP-Za-km-z])/i';

    /** The Broadcast's program link (BroadcastLinkToken: 43 characters of base64url) - from 16 on, as the account links */
    private const string PROGRAM_TOKEN_SHAPE = '[A-Za-z0-9_-]{16,}';

    /** A slash, JSON-escaped or URL-encoded - also encoded twice (a `return=` inside a `return=`) */
    private const string ACCOUNT_SLASH = '(?:\\\\?/|%(?:25)?2F)';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @param list<string> $knownTokens tokens to redact wherever they stand, besides the current request's (tokensIn())
     */
    public function redact(string $text, array $knownTokens = []): string
    {
        if ($text === '') {
            return $text;
        }

        foreach ([...$this->currentTokens(), ...$knownTokens] as $literal) {
            if (str_contains($text, $literal)) {
                $text = str_replace($literal, self::REDACTED, $text);
            }
        }

        $patterns = array_filter([
            self::mayHoldAnAccountLinkPath($text) ? [self::accountLinkPattern(), '$1' . self::REDACTED] : null,
            self::mayHoldADoorKey($text) ? [self::DOOR_KEY_PATTERN, '$1$2' . self::REDACTED] : null,
            self::mayHoldAProgramPath($text) ? [self::programPattern(), '$1' . self::REDACTED] : null,
            self::mayHoldAGalleryPath($text) ? [self::galleryPattern(), '$1' . self::REDACTED] : null,
            self::mayHoldALinkPath($text) ? [self::pattern(), '$1' . self::REDACTED] : null,
        ]);

        return $patterns === [] ? $text : preg_replace(array_column($patterns, 0), array_column($patterns, 1), $text) ?? self::UNREADABLE;
    }

    /**
     * The same for a text of an error report (a log line, a Sentry event): also without the values of a refused row
     * (RefusedRowText)
     *
     * @param list<string> $knownTokens
     */
    public function redactReport(string $text, array $knownTokens = []): string
    {
        return $this->redact(RefusedRowText::withoutValues($text), $knownTokens);
    }

    /**
     * Every text of a report in an array (keys stay), recursively - objects and other values as they are
     *
     * @param list<string> $knownTokens
     */
    public function redactValue(mixed $value, array $knownTokens = [], int $depth = 0): mixed
    {
        if (is_string($value)) {
            return $this->redactReport($value, $knownTokens);
        }

        if (!is_array($value) || $depth >= self::MAX_DEPTH) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->redactValue($item, $knownTokens, $depth + 1);
        }

        return $value;
    }

    public function containsToken(string $text): bool
    {
        return $this->redact($text) !== $text;
    }

    /**
     * An exception's message, its previous ones' and those a Messenger exception wraps - rewritten in place: the same
     * object, so its class (the log level and Sentry's ignore rules go by class), code, trace and headers stay; only the
     * text loses the token and the values of a refused row (RefusedRowText). The router's
     * 404 / 405 carry the whole URI ("No route found for "GET …/api/compete/<token>/…""), a lookup's error the token.
     *
     * @param list<string> $knownTokens
     */
    public function redactThrowable(\Throwable $throwable, array $knownTokens = []): void
    {
        foreach (self::chain($throwable) as $link) {
            $message = $link->getMessage();
            $redacted = $this->redactReport($message, $knownTokens);

            if ($redacted !== $message) {
                (new \ReflectionProperty($link instanceof \Error ? \Error::class : \Exception::class, 'message'))->setValue($link, $redacted);
            }
        }
    }

    /**
     * The tokens in a link's paths in the texts of a value (a string, the strings of an array, an exception's messages -
     * other objects are not looked into) - to redact them wherever else they stand
     *
     * @return list<string>
     */
    public function tokensIn(mixed $value, int $depth = 0): array
    {
        if ($value instanceof \Throwable) {
            return $this->tokensIn(array_map(static fn (\Throwable $link): string => $link->getMessage(), self::chain($value)), $depth + 1);
        }

        if (is_string($value)) {
            $tokens = [];

            if (self::mayHoldAnAccountLinkPath($value) && preg_match_all(self::accountLinkPattern(), $value, $accountMatches) !== false) {
                $tokens = $accountMatches[2];
            }

            if (self::mayHoldADoorKey($value) && preg_match_all(self::DOOR_KEY_PATTERN, $value, $keyMatches) !== false) {
                $tokens = [...$tokens, ...$keyMatches[3]];
            }

            if (self::mayHoldAProgramPath($value) && preg_match_all(self::programPattern(), $value, $programMatches) !== false) {
                $tokens = [...$tokens, ...$programMatches[2]];
            }

            if (self::mayHoldALinkPath($value) && preg_match_all(self::pattern(), $value, $matches) !== false) {
                $tokens = [...$tokens, ...array_filter($matches[2], OnlineToken::looksValid(...))];
            }

            if (self::mayHoldAGalleryPath($value) && preg_match_all(self::galleryPattern(), $value, $galleryMatches) !== false) {
                $tokens = [...$tokens, ...array_filter($galleryMatches[2], OnlineToken::looksValid(...))];
            }

            return array_values(array_unique($tokens));
        }

        if (!is_array($value) || $depth >= self::MAX_DEPTH) {
            return [];
        }

        $tokens = [];

        foreach ($value as $item) {
            foreach ($this->tokensIn($item, $depth + 1) as $token) {
                $tokens[$token] = true;
            }
        }

        return array_keys($tokens);
    }

    /**
     * The tokens of the request being handled, when it is one of a personal link's routes - on the join page also the
     * personal link its cookie holds
     *
     * @return list<string>
     */
    private function currentTokens(): array
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null) {
            return [];
        }

        $route = $request->attributes->get('_route');
        $token = $request->attributes->get('token');

        if (in_array($route, self::ACCOUNT_LINK_ROUTES, true) && is_string($token) && preg_match(self::ACCOUNT_TOKEN, $token) === 1) {
            return [$token];
        }

        if (is_string($route) && (str_starts_with($route, 'online_program') || str_starts_with($route, 'online_broadcast_seat')) && is_string($token) && preg_match('~^' . self::PROGRAM_TOKEN_SHAPE . '$~', $token) === 1) {
            return [$token];
        }

        $tokens = [];

        // The wait page of the private address for solving in advance (venue-parts.md §7)
        $waitToken = $request->attributes->get('waitToken');

        if (is_string($waitToken) && OnlineToken::looksValid($waitToken)) {
            $tokens[] = $waitToken;
        }

        // A pairing code typed at /pair (docs/features/online-competitions/venue.md §4) - as typed and as compared
        if ($route === 'online_pair_page' && $request->isMethod('POST')) {
            // Read through all(): get() throws on an array (`code[]=`), and a log line must never fail the request
            $typed = $request->request->all()['code'] ?? null;

            if (is_string($typed) && strlen(trim($typed)) >= 4) {
                $tokens[] = trim($typed);
                $normalized = OnlinePairingCodeText::normalize($typed);

                if ($normalized !== null && $normalized !== trim($typed)) {
                    $tokens[] = $normalized;
                }
            }
        }

        if (is_string($route) && str_starts_with($route, 'online_join')) {
            $cookie = $request->cookies->all()[OnlineJoinCookie::NAME] ?? null;

            if (is_string($cookie) && OnlineToken::looksValid($cookie)) {
                $tokens[] = $cookie;
            }
        }

        if (is_string($route) && str_starts_with($route, 'online_venue')) {
            foreach ([OnlineVenueCookie::NAME, OnlineVenueCookie::WAIT_NAME, OnlineVenueCookie::SENDER_NAME, OnlineVenueCookie::KEY_NAME] as $name) {
                $cookie = $request->cookies->all()[$name] ?? null;

                if (is_string($cookie) && OnlineToken::looksValid($cookie)) {
                    $tokens[] = $cookie;
                }
            }

            // The venue QR code's door key in the address, before it goes into its cookie (venue.md §3 "As built: the door");
            // `?k[]=…` is an array - all(), never get(), which would throw while the 400 is being logged
            $doorKey = $request->query->all()[VenueDoorKeys::QUERY_PARAMETER] ?? null;

            if (is_string($doorKey) && OnlineToken::looksValid($doorKey)) {
                $tokens[] = $doorKey;
            }

            // A remembered device: `<check-in id>.<moment>.<signature>` - the whole value, then the signature alone
            $known = $request->cookies->all()[OnlineVenueCookie::KNOWN_NAME] ?? null;

            if (is_string($known) && substr_count($known, '.') === 2) {
                $tokens = [...$tokens, $known, explode('.', $known)[2]];
            }

            // `<number>.<signature>` - the whole value first, then the number alone
            $device = $request->cookies->all()[OnlineVenueCookie::DEVICE_NAME] ?? null;

            if (is_string($device) && OnlineToken::looksValid(explode('.', $device, 2)[0])) {
                $tokens = [...$tokens, $device, explode('.', $device, 2)[0]];
            }

            $formKey = $request->request->all()[VenueCheckInRepeat::FORM_FIELD] ?? null;

            if (is_string($formKey) && OnlineToken::looksValid($formKey)) {
                $tokens[] = $formKey;
            }
        }

        if (!is_string($route) || !(str_starts_with($route, 'compete_') || str_starts_with($route, 'participant_claim') || str_starts_with($route, 'guest_registration_link') || str_starts_with($route, 'online_join') || str_starts_with($route, 'online_advance') || self::isAGalleryRoute($route)) || !is_string($token) || OnlineToken::looksValid($token) === false) {
            return $tokens;
        }

        return [$token, ...$tokens];
    }

    /**
     * @return list<\Throwable> the exception, its previous ones and every one Messenger wrapped (a message with two
     *                          failing handlers has only the first of them as its previous one)
     */
    private static function chain(\Throwable $throwable): array
    {
        $chain = [];
        $waiting = [$throwable];

        while (($link = array_shift($waiting)) !== null && count($chain) < self::MAX_CHAIN) {
            if (in_array($link, $chain, true)) {
                continue;
            }

            $chain[] = $link;

            if ($link->getPrevious() !== null) {
                $waiting[] = $link->getPrevious();
            }

            if ($link instanceof WrappedExceptionsInterface) {
                array_push($waiting, ...array_values($link->getWrappedExceptions()));
            }
        }

        return $chain;
    }

    /**
     * A cheap test before the pattern: the text names one of the links' paths
     */
    private static function mayHoldALinkPath(string $text): bool
    {
        return stripos($text, 'compete') !== false
            || stripos($text, 'soutezit') !== false
            || stripos($text, 'claim') !== false
            || stripos($text, 'join') !== false
            || stripos($text, 'registra') !== false
            || stripos($text, 'solve-ahead') !== false
            || stripos($text, 'resit-predem') !== false
            || stripos($text, 'pripojit') !== false;
    }

    /**
     * A localised route is registered once per locale (`gallery.en`)
     */
    private static function isAGalleryRoute(string $route): bool
    {
        return in_array(explode('.', $route, 2)[0], self::GALLERY_ROUTES, true);
    }

    /**
     * A cheap test before the gallery pattern: a `g` segment (with any slash) or one of the page's localised names
     */
    private static function mayHoldADoorKey(string $text): bool
    {
        return stripos($text, 'k=') !== false || stripos($text, 'k%3D') !== false || stripos($text, 'k%253D') !== false;
    }

    private static function mayHoldAGalleryPath(string $text): bool
    {
        return stripos($text, '/g/') !== false
            || stripos($text, '\\/g\\/') !== false
            || stripos($text, '%2Fg%2F') !== false
            || stripos($text, 'galer') !== false
            || stripos($text, 'galle') !== false
            || str_contains($text, 'ギャラリー')
            || stripos($text, '%E3%82%AE') !== false;
    }

    private static function mayHoldAnAccountLinkPath(string $text): bool
    {
        return stripos($text, 'delete-account') !== false
            || stripos($text, 'password-reset') !== false
            || stripos($text, 'undo-email-change') !== false
            // `/s/` as it stands, with JSON-escaped slashes, URL-encoded once or twice
            || stripos($text, '/s/') !== false
            || stripos($text, '/s\\/') !== false
            || stripos($text, '2Fs%2') !== false;
    }

    /**
     * `/delete-account/<token>`, `/password-reset/<token>`, `/undo-email-change/<token>` - also with JSON-escaped, URL-encoded or twice-encoded slashes
     */
    private static function mayHoldAProgramPath(string $text): bool
    {
        return stripos($text, 'program') !== false || stripos($text, 'broadcast-seat') !== false;
    }

    private static function programPattern(): string
    {
        $slash = self::ACCOUNT_SLASH;

        return '~(' . $slash . '(?:program|broadcast-seat)' . $slash . ')(' . self::PROGRAM_TOKEN_SHAPE . ')(?![A-Za-z0-9_-])~';
    }

    private static function accountLinkPattern(): string
    {
        $slash = self::ACCOUNT_SLASH;

        return '~(' . $slash . '(?:delete-account|password-reset|undo-email-change|s)' . $slash . ')(' . self::ACCOUNT_TOKEN_SHAPE . ')(?![0-9a-zA-Z])~i';
    }

    /**
     * `/g/<token>`, `/galerie/<token>`, `/<locale>/gallery/<token>`… - also with JSON-escaped or URL-encoded slashes
     */
    private static function galleryPattern(): string
    {
        $slash = self::SLASH;
        $character = self::TOKEN_CHARACTER;

        return '~((?:' . $slash . '(?:cs|de|en|es|fr|ja))?' . $slash . self::GALLERY_SEGMENT . $slash . ')(' . $character . '{' . OnlineToken::LENGTH . '})(?!' . $character . ')~i';
    }

    private static function pattern(): string
    {
        $slash = self::SLASH;
        $character = self::TOKEN_CHARACTER;
        $locale = '(?:cs|de|en|es|fr|ja)';

        return '~((?:(?:' . $slash . '(?:api|' . $locale . '))?' . $slash . 'compete|' . $slash . 'soutezit|' . $slash . 'pripojit|' . $slash . 'registrace|' . $slash . 'resit-predem(?:' . $slash . 'cekani)?|(?:' . $slash . $locale . ')?' . $slash . '(?:claim|join|registration|solve-ahead(?:' . $slash . 'wait)?))' . $slash . ')(' . $character . '{' . OnlineToken::LENGTH . '})(?!' . $character . ')~i';
    }
}
