<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Organisers are spoken to like players: "ty" in Czech, "du" in German (.claude/rules/translations.md) - never both
 * voices on one page. Only the blocks no pair or team reads as "you" (they stay "vy" / "ihr").
 * An imperative alone ("Zkontrolujte") is not found there. The error messages (validators.*.yml) are short and nobody else
 * is named in them, so there it is, for everybody's forms.
 */
final class OrganisersInformalTest extends TestCase
{
    private const array FORMAL = [
        'cs' => '~(?<!\p{L})(?:vás|vám|vámi|váš|vaše|vaší|vašeho|vašemu|vašem|vašich|vašim|vašimi|vaši|jste|můžete|uvidíte)(?!\p{L})~iu',
        'de' => '~(?<!\p{L})Ihnen(?!\p{L})|(?<!\p{L})(?:bitte|wenn|bis|bevor|sobald|falls|nur|\p{L}+e[rl]?n) Sie(?!\p{L})~u',
    ];

    private const array FORMAL_ERROR = [
        'cs' => '~(?<!\p{L})(?:v[áa]s|vám|vámi|vaš\p{L}*|váš|jste|\p{L}+(?:[ejiyď]te|ěte|šte|čte|ňte|ťte))(?!\p{L})~iu',
        'de' => '~(?<!\p{L})(?:Sie|Ihnen|Ihr\p{L}*)(?!\p{L})~u',
    ];

    private const array BLOCKS = [
        'admin', 'analytics_studio', 'competition', 'competition_display', 'competition_standing', 'competition_toolkit',
        'drafts', 'drafts_core', 'entry_divisions', 'event_photos', 'event_wizard', 'event_wizard_evening',
        'event_wizard_series', 'for_organizers', 'name_tags', 'official_results', 'organization_page',
        'participant_claim_link', 'participant_link_suggestions', 'participant_linking', 'participants_sheet',
        'participants_sheet_core', 'participants_sheet_people', 'participants_sheet_round', 'participants_sheet_server',
        'relay_result', 'results_import', 'results_replace', 'seating', 'standing_division', 'start_time_hint', 'team_tickets',
    ];

    public function testOrganisersAreSpokenToInformally(): void
    {
        foreach (self::FORMAL as $locale => $formal) {
            $messages = Yaml::parseFile(dirname(__DIR__) . "/translations/messages.{$locale}.yml");
            self::assertIsArray($messages);

            $found = [];

            foreach (self::BLOCKS as $block) {
                $texts = $messages[$block] ?? null;
                self::assertIsArray($texts, "The block {$block} is gone: take it out here");

                array_walk_recursive($texts, static function (mixed $text, int|string $key) use ($formal, $block, &$found): void {
                    if (is_string($text) && preg_match($formal, $text) === 1) {
                        $found[] = "{$block} … {$key}: {$text}";
                    }
                });
            }

            self::assertSame([], $found, "{$locale}: organisers are spoken to with ty / du");
        }
    }

    public function testErrorMessagesAreInformalToEverybody(): void
    {
        self::assertSame(1, preg_match(self::FORMAL_ERROR['cs'], 'Každý tým napište na samostatný řádek.'));
        self::assertSame(1, preg_match(self::FORMAL_ERROR['de'], 'Wählen Sie mindestens einen Spieler aus.'));

        foreach (self::FORMAL_ERROR as $locale => $formal) {
            $messages = Yaml::parseFile(dirname(__DIR__) . "/translations/validators.{$locale}.yml");
            self::assertIsArray($messages);
            $found = [];

            array_walk_recursive($messages, static function (mixed $text, int|string $key) use ($formal, &$found): void {
                if (is_string($text) && preg_match($formal, $text) === 1) {
                    $found[] = "{$key}: {$text}";
                }
            });

            self::assertSame([], $found, "{$locale}: an error message says ty / du");
        }
    }
}
