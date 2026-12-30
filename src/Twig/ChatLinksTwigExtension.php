<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `chat_links` - a chat message as HTML with its web addresses as links. The text is escaped first and only
 * http(s) addresses become links, so nothing a player types turns into markup. Our own pages open in place,
 * other sites in a new tab with nofollow/ugc. A gallery's link of ours (`/g/<token>`, the page at a localised path) opens
 * as a whole document (`data-turbo="false"`): a Turbo visit from a page that loaded Google Analytics would report its
 * token (docs/features/galleries.md §3.4).
 *
 * The same for other texts people type: `chat_links(new_tab: true)` where nobody may be led away from the page (a form being
 * filled in, an e-mail) - every address, ours too, opens in a new tab. `only_link` is the address of a text that holds just one.
 */
final class ChatLinksTwigExtension extends AbstractExtension
{
    // Matched on the escaped text: ends at whitespace, an escaped < > " ' (never part of an address as typed), or a quote,
    // bracket, comma or full stop of a language that puts no space around them
    private const string URL_PATTERN = '~(?<![a-z0-9_])https?://(?:(?!&(?:lt|gt|quot|apos);)[^\s<“”„«»。、，（）「」『』【】])+~iu';

    // The path of a gallery's link - the short `/g/`, the page in every language (OnlineTokenRedactor::GALLERY_SEGMENT)
    private const string GALLERY_PATH_PATTERN = '~^(?:/[a-z]{2})?/(?:g|galerie|gallery|galeria|ギャラリー|%E3%82%AE%E3%83%A3%E3%83%A9%E3%83%AA%E3%83%BC)/~iu';

    // Punctuation that ends the sentence rather than the address: "see https://example.com." / "(https://x.com)"
    private const string TRAILING_PATTERN = '~(?:[.,;:!?…]|&amp;|[)\]])$~u';

    public function __construct(
        readonly private RequestStack $requestStack,
    ) {
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('chat_links', $this->linkify(...), ['is_safe' => ['html']]),
            new TwigFilter('only_link', self::onlyLink(...)),
        ];
    }

    public function linkify(string $text, bool $newTab = false): string
    {
        return (string) preg_replace_callback(self::URL_PATTERN, function (array $match) use ($newTab): string {
            $url = self::withoutTheSentence($match[0]);

            if ($url === null) {
                return $match[0];
            }

            $attributes = match (true) {
                $newTab => ' target="_blank" rel="noopener nofollow ugc"',
                $this->isOwnSite($url) === false => ' target="_blank" rel="noopener noreferrer nofollow ugc"',
                self::isGalleryLink($url) => ' data-turbo="false"',
                default => '',
            };

            return '<a href="' . $url . '"' . $attributes . '>' . $url . '</a>' . substr($match[0], strlen($url));
        }, self::escaped($text));
    }

    /**
     * The address in the text when there is exactly one (it may stand there twice), read by the same rules - not escaped
     */
    public static function onlyLink(null|string $text): null|string
    {
        preg_match_all(self::URL_PATTERN, self::escaped($text ?? ''), $matches);
        $urls = array_unique(array_filter(array_map(self::withoutTheSentence(...), $matches[0])));

        return count($urls) === 1 ? html_entity_decode(array_first($urls), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    }

    private static function escaped(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Without the punctuation of the sentence it stands in - null when nothing is left of it
     */
    private static function withoutTheSentence(string $url): null|string
    {
        while (preg_match(self::TRAILING_PATTERN, $url, $end) === 1) {
            // A closing bracket belongs to the address while it has an opening one ("…/Puzzle_(game)")
            $opening = [')' => '(', ']' => '['][$end[0]] ?? null;

            if ($opening !== null && substr_count($url, $opening) >= substr_count($url, $end[0])) {
                break;
            }

            $url = substr($url, 0, -strlen($end[0]));
        }

        return preg_match('~^https?://[^/?#]~i', $url) === 1 ? $url : null;
    }

    private static function isGalleryLink(string $escapedUrl): bool
    {
        $path = parse_url(html_entity_decode($escapedUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_PATH);

        return is_string($path) && preg_match(self::GALLERY_PATH_PATTERN, $path) === 1;
    }

    private function isOwnSite(string $escapedUrl): bool
    {
        $host = parse_url(html_entity_decode($escapedUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_HOST);

        if (!is_string($host)) {
            return false;
        }

        $host = strtolower($host);

        if ($host === 'myspeedpuzzling.com' || str_ends_with($host, '.myspeedpuzzling.com')) {
            return true;
        }

        return $host === $this->requestStack->getMainRequest()?->getHost();
    }
}
