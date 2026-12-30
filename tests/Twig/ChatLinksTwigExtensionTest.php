<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Twig\ChatLinksTwigExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ChatLinksTwigExtensionTest extends TestCase
{
    private const string EXTERNAL = ' target="_blank" rel="noopener noreferrer nofollow ugc"';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function messages(): iterable
    {
        yield 'plain text is only escaped' => ['5 < 6 & "ok" isn\'t it', '5 &lt; 6 &amp; &quot;ok&quot; isn&apos;t it'];
        yield 'an address mid sentence' => [
            'look at https://example.com/a?b=1&c=2 please',
            'look at <a href="https://example.com/a?b=1&amp;c=2"' . self::EXTERNAL . '>https://example.com/a?b=1&amp;c=2</a> please',
        ];
        yield 'the full stop ends the sentence' => [
            'See https://example.com.',
            'See <a href="https://example.com"' . self::EXTERNAL . '>https://example.com</a>.',
        ];
        yield 'brackets around the address' => [
            '(https://example.com/x)',
            '(<a href="https://example.com/x"' . self::EXTERNAL . '>https://example.com/x</a>)',
        ];
        yield 'a bracket that belongs to the address' => [
            'https://en.wikipedia.org/wiki/Puzzle_(game)',
            '<a href="https://en.wikipedia.org/wiki/Puzzle_(game)"' . self::EXTERNAL . '>https://en.wikipedia.org/wiki/Puzzle_(game)</a>',
        ];
        yield 'quotes around the address' => [
            '"https://example.com"',
            '&quot;<a href="https://example.com"' . self::EXTERNAL . '>https://example.com</a>&quot;',
        ];
        yield 'markup inside an address stays text' => [
            'https://example.com/"><script>alert(1)</script>',
            '<a href="https://example.com/"' . self::EXTERNAL . '>https://example.com/</a>&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;',
        ];
        yield 'only http and https' => ['javascript:alert(1) ftp://example.com', 'javascript:alert(1) ftp://example.com'];
        yield 'our own pages open in place' => [
            'https://myspeedpuzzling.com/en/puzzle/1',
            '<a href="https://myspeedpuzzling.com/en/puzzle/1">https://myspeedpuzzling.com/en/puzzle/1</a>',
        ];
        yield 'the sandbox is ours too' => [
            'https://sandbox.myspeedpuzzling.com/en',
            '<a href="https://sandbox.myspeedpuzzling.com/en">https://sandbox.myspeedpuzzling.com/en</a>',
        ];
        yield 'the host the page is served from' => [
            'http://localhost:8080/en/hub',
            '<a href="http://localhost:8080/en/hub">http://localhost:8080/en/hub</a>',
        ];
        // A gallery's link loads the whole page: no Turbo visit from a page with Google Analytics (galleries §3.4)
        yield 'a gallery link of ours opens as a whole page' => [
            'https://myspeedpuzzling.com/g/KBEDZWxX6iwgDPyoVAGdw9',
            '<a href="https://myspeedpuzzling.com/g/KBEDZWxX6iwgDPyoVAGdw9" data-turbo="false">https://myspeedpuzzling.com/g/KBEDZWxX6iwgDPyoVAGdw9</a>',
        ];
        yield 'a gallery page of ours too' => [
            'https://myspeedpuzzling.com/galerie/KBEDZWxX6iwgDPyoVAGdw9 a https://myspeedpuzzling.com/en/gallery/KBEDZWxX6iwgDPyoVAGdw9',
            '<a href="https://myspeedpuzzling.com/galerie/KBEDZWxX6iwgDPyoVAGdw9" data-turbo="false">https://myspeedpuzzling.com/galerie/KBEDZWxX6iwgDPyoVAGdw9</a> a <a href="https://myspeedpuzzling.com/en/gallery/KBEDZWxX6iwgDPyoVAGdw9" data-turbo="false">https://myspeedpuzzling.com/en/gallery/KBEDZWxX6iwgDPyoVAGdw9</a>',
        ];
        yield 'another site\'s /g/ is just another site' => [
            'https://example.com/g/abc',
            '<a href="https://example.com/g/abc"' . self::EXTERNAL . '>https://example.com/g/abc</a>',
        ];
        yield 'a scheme alone is no link' => ['https:// nothing', 'https:// nothing'];
        yield 'not in the middle of a word' => ['xhttps://example.com', 'xhttps://example.com'];
        yield 'no host' => ['https:///nothing', 'https:///nothing'];
        yield 'square brackets and an ellipsis' => [
            '[https://example.com/x]…',
            '[<a href="https://example.com/x"' . self::EXTERNAL . '>https://example.com/x</a>]…',
        ];
        yield 'Japanese puts no spaces around it' => [
            '詳細（https://example.com/x）はhttps://example.com/y。',
            '詳細（<a href="https://example.com/x"' . self::EXTERNAL . '>https://example.com/x</a>）は<a href="https://example.com/y"' . self::EXTERNAL . '>https://example.com/y</a>。',
        ];
    }

    #[DataProvider('messages')]
    public function testLinks(string $message, string $expected): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('http://localhost:8080/en/messages/1'));

        self::assertSame($expected, (new ChatLinksTwigExtension($requestStack))->linkify($message));
    }

    /** On a form nobody is led away from what they typed - by an address of ours neither */
    public function testInANewTabEveryAddressIs(): void
    {
        $link = static fn (string $url): string => '<a href="' . $url . '" target="_blank" rel="noopener nofollow ugc">' . $url . '</a>';

        self::assertSame(
            '&lt;b&gt; ' . $link('https://example.com/a?b=1&amp;c=2') . ', ' . $link('https://myspeedpuzzling.com/en/events') . '.',
            (new ChatLinksTwigExtension(new RequestStack()))->linkify('<b> https://example.com/a?b=1&c=2, https://myspeedpuzzling.com/en/events.', newTab: true),
        );
    }

    /**
     * @return iterable<string, array{null|string, null|string}>
     */
    public static function textsWithAddresses(): iterable
    {
        yield 'one' => ['We keep a list (https://example.com/a?b=1&c=2).', 'https://example.com/a?b=1&c=2'];
        yield 'the same twice' => ['https://example.com/a, again: https://example.com/a.', 'https://example.com/a'];
        yield 'two' => ['https://example.com/a or https://example.com/b', null];
        yield 'none' => ['We keep a list.', null];
        yield 'only a scheme' => ['https:// nothing', null];
        yield 'another scheme' => ['javascript:alert(1)', null];
        yield 'markup behind it' => ['https://example.com/"onclick="alert(1)', 'https://example.com/'];
        yield 'no text' => [null, null];
    }

    #[DataProvider('textsWithAddresses')]
    public function testTheOnlyAddressOfAText(null|string $text, null|string $url): void
    {
        self::assertSame($url, ChatLinksTwigExtension::onlyLink($text));
    }

    public function testWithoutARequestOnlyOurDomainIsInternal(): void
    {
        $extension = new ChatLinksTwigExtension(new RequestStack());

        self::assertSame(
            '<a href="http://localhost/x"' . self::EXTERNAL . '>http://localhost/x</a>',
            $extension->linkify('http://localhost/x'),
        );
    }
}
