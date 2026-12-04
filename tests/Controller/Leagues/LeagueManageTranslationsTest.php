<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organiser pages' texts built from a value (a warning kind, a refusal reason, a rule family) exist in all 6
 * locales - a missing one would show the raw key - and never use the words the feature avoids.
 */
final class LeagueManageTranslationsTest extends KernelTestCase
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (self::LOCALES as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testEveryKeyBuiltFromAValueExists(string $locale): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $catalogue = $translator->getCatalogue($locale);

        $keys = [];
        foreach (LeagueWarningKind::cases() as $kind) {
            $keys[] = 'league_manage.warnings.' . $kind->value;
        }
        foreach ([LeagueInputRefused::EMPTY, LeagueInputRefused::TOO_LONG, LeagueInputRefused::DUPLICATE, LeagueInputRefused::TOO_MANY, LeagueInputRefused::UNKNOWN, LeagueInputRefused::DIVISION_REQUIRED, LeagueInputRefused::DIVISION_NOT_ALLOWED, LeagueInputRefused::INVALID_SLUG] as $reason) {
            $keys[] = 'league_manage.errors.' . $reason;
        }
        foreach ([LeagueRoundRefused::UNKNOWN, LeagueRoundRefused::CATEGORY, LeagueRoundRefused::DUPLICATE] as $reason) {
            $keys[] = 'league_manage.weeks.round_refused.' . $reason;
        }
        foreach ([LeagueLinkRefused::NOT_IN_LEAGUE, LeagueLinkRefused::TEAM_REMOVED, LeagueLinkRefused::TWO_TEAMS_IN_DIVISION] as $reason) {
            $keys[] = 'league_link.errors.' . $reason;
        }
        foreach ([...LeagueRuleFamilies::SINGLE, ...LeagueRuleFamilies::LISTS] as $family) {
            $keys[] = 'league_manage.rules.family.' . $family;
            $keys[] = 'league_manage.rules.family_help.' . $family;
        }

        foreach ($keys as $key) {
            self::assertTrue($catalogue->defines($key), sprintf('%s is missing in %s', $key, $locale));
        }
    }

    public function testTheEnglishTextsAvoidTheFeaturesForbiddenWords(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);

        foreach ($translator->getCatalogue('en')->all('messages') as $key => $text) {
            if (str_starts_with($key, 'league_manage.') || str_starts_with($key, 'league_link.')) {
                self::assertDoesNotMatchRegularExpression('/\b(editions?|entrants?|standings?|legs?|rivals?)\b/i', $text, $key);
            }
        }
    }
}
