<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\StartTimeHint;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\StartTimeHint\StartTimeZoneLabel;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The zone named under a round's start: the events pages' generic name + the city ("Eastern Time (Toronto)"), the name
 * alone for a zone only assumed (no country), the city alone without a name of its own.
 */
final class StartTimeZoneLabelTest extends TestCase
{
    public function testNamesTheZoneAndItsCity(): void
    {
        $english = new StartTimeZoneLabel(new EventsPageDates(self::translator('en')));

        self::assertSame('Eastern Time (Toronto)', $english->of('America/Toronto'));
        self::assertSame('Central Time (Chicago)', $english->of('America/Chicago'));
        self::assertSame('Central European Time (Prague)', $english->of('Europe/Prague'));
        self::assertSame('Eastern Time (Indianapolis)', $english->of('America/Indiana/Indianapolis'));
        self::assertSame('Argentina Standard Time (Buenos Aires)', $english->of('America/Argentina/Buenos_Aires'));
        // No country on the event: the fallback zone, named without a place it is not known to be in
        self::assertSame('Central European Time', $english->of('Europe/Prague', assumed: true));
        // ICU has no generic name: the city
        self::assertSame('UTC', $english->of('UTC'));

        $czech = new StartTimeZoneLabel(new EventsPageDates(self::translator('cs')));
        self::assertSame('severoamerický východní čas (Toronto)', $czech->of('America/Toronto'));
    }

    private static function translator(string $locale): TranslatorInterface
    {
        return new class ($locale) implements TranslatorInterface {
            public function __construct(
                private readonly string $locale,
            ) {
            }

            /**
             * @param array<string, mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], null|string $domain = null, null|string $locale = null): string
            {
                return $id;
            }

            public function getLocale(): string
            {
                return $this->locale;
            }
        };
    }
}
