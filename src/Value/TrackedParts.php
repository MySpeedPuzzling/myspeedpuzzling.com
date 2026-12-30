<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * The sheets and scripts of a page that Turbo compares (`data-turbo-track="reload"`): when they differ from those of the
 * page on the screen, it throws the answer away and loads the page once more. The same rule as Turbo's
 * `HeadSnapshot.trackedElementSignature`, as eight hexadecimal digits; assets/tracked_parts.js says the browser's side.
 */
final readonly class TrackedParts
{
    public const string HEADER = 'X-Tracked-Parts';

    /**
     * What the browser says it has, null when it says nothing that can be read
     */
    public static function said(null|string $header): null|string
    {
        return $header !== null && preg_match('/\A[0-9a-f]{8}\z/', $header) === 1 ? $header : null;
    }

    /**
     * Null when this is no whole page
     */
    public static function ofPage(string $html): null|string
    {
        if (stripos($html, '<html') === false) {
            return null;
        }

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $parts = [];

        foreach ($document->head->childNodes ?? [] as $element) {
            if (!$element instanceof Element || $element->getAttribute('data-turbo-track') !== 'reload' || $element->localName === 'noscript') {
                continue;
            }

            // The nonce is another one in every answer
            if ($element->hasAttribute('nonce')) {
                $element->setAttribute('nonce', '');
            }

            $parts[$document->saveHtml($element)] = true;
        }

        return hash('crc32b', implode('', array_keys($parts)));
    }
}
