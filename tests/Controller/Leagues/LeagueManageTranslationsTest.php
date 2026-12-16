<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanProblemKind;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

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
        $translator = self::getContainer()->get('translator');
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
        foreach ([LeagueLinkRefused::NOT_IN_LEAGUE, LeagueLinkRefused::TEAM_REMOVED, LeagueLinkRefused::TWO_TEAMS_IN_DIVISION, LeagueLinkRefused::NOT_A_MAKE_UP, LeagueLinkRefused::NOT_AN_EARLIER_WEEK] as $reason) {
            $keys[] = 'league_link.errors.' . $reason;
        }
        foreach ([...LeagueRuleFamilies::SINGLE, ...LeagueRuleFamilies::LISTS] as $family) {
            $keys[] = 'league_manage.rules.family.' . $family;
            $keys[] = 'league_manage.rules.family_help.' . $family;
        }

        foreach (LeaguePuzzlePlanProblemKind::cases() as $kind) {
            $keys[] = 'league_manage.puzzle_plan.problem.' . $kind->value;
        }
        foreach (['cell.repeat', 'cell.over_copies', 'cell.not_in_set', 'noun.solo', 'noun.duo', 'noun.team', 'key.played', 'key.missed', 'key.by_hand', 'key.conflict', 'sets.mode.league', 'sets.mode.divisions'] as $key) {
            $keys[] = 'league_manage.puzzle_plan.' . $key;
        }

        foreach ($keys as $key) {
            self::assertTrue($catalogue->defines($key), sprintf('%s is missing in %s', $key, $locale));
        }
    }

    /**
     * The rules form labels every strategy by its translation prefix (J20) - name, help, each param and each choice.
     */
    #[DataProvider('locales')]
    public function testEveryRegisteredStrategyIsLabelled(string $locale): void
    {
        $translator = self::getContainer()->get('translator');
        $catalogue = $translator->getCatalogue($locale);
        $families = self::getContainer()->get(LeagueRuleFamilies::class);
        $missing = [];

        foreach ([...LeagueRuleFamilies::SINGLE, ...LeagueRuleFamilies::LISTS] as $family) {
            foreach ($families->strategies($family) as $strategy) {
                $keys = [$strategy->nameKey(), $strategy->helpKey()];
                foreach ($strategy->paramsSchema() as $param) {
                    $keys[] = $strategy->translationPrefix() . '.params.' . $param->name;
                    foreach ($param->choices as $choice) {
                        $keys[] = $strategy->translationPrefix() . '.choices.' . $param->name . '.' . $choice;
                    }
                }
                foreach ($keys as $key) {
                    if ($catalogue->defines($key) === false) {
                        $missing[] = $key;
                    }
                }
            }
        }

        self::assertSame([], $missing, $locale);
    }

    public function testTheEnglishTextsAvoidTheFeaturesForbiddenWords(): void
    {
        $translator = self::getContainer()->get('translator');

        foreach ($translator->getCatalogue('en')->all('messages') as $key => $text) {
            if (str_starts_with($key, 'league_manage.') || str_starts_with($key, 'league_link.')) {
                self::assertIsString($text);
                self::assertDoesNotMatchRegularExpression('/\b(editions?|entrants?|standings?|legs?|rivals?)\b/i', $text, $key);
            }
        }
    }
}
