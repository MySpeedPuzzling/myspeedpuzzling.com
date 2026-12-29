<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Organisers are spoken to like players: "ty" in Czech, "du" in German (.claude/rules/translations.md) - never both
 * voices on one page. Only the blocks no pair or team reads as "you" (they stay "vy" / "ihr").
 * An imperative alone ("Zkontrolujte") is not found there. The error messages (validators.*.yml) are short and nobody else
 * is named in them, so there it is, for everybody's forms. The e-mails (emails.*.yml) speak the same way since 2026-12-28;
 * only legal texts are formal.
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

    private const array FORMAL_EMAIL = [
        'cs' => '~(?<!\p{L})(?:v[áa]s|vám|vámi|vy|vaš\p{L}*|váš|jste|byste|\p{L}+(?:[ejiyďíá]te|ěte|šte|čte|ňte|ťte))(?!\p{L})~iu',
        'de' => '~(?<!\p{L})(?:Sie|Ihnen|Ihr\p{L}*)(?!\p{L})~u',
    ];

    /** Czech says nothing that depends on the reader's gender: "jsi složil", "abys viděl", "vyzkoušel/a" */
    private const string GENDERED_CZECH = '~(?<!\p{L})(?:jsi|ses|sis|abys|kdybys)(?: \p{L}+){0,3} \p{L}+l(?!\p{L})|\p{L}+l (?:jsi|ses|sis)(?!\p{L})|\p{L}l/a(?!\p{L})~iu';

    /** Not one reader: two people who agree on something, the reader's own words to us, "they" and "it" */
    private const array EMAILS_SAY = [
        'cs' => ['se domluvíte na', 'Potřebujete ještě další lidi?', 'Už mi nepište', 'Už mi neposílejte'],
        'de' => ['Moderatoren kümmern sich für alle um den Puzzle-Katalog: Sie prüfen', 'nach einer ruhigen Phase. Sie kommt'],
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

    public function testEmailsAreInformalToEverybody(): void
    {
        foreach (['Potvrďte svou adresu', 'Máte nové zprávy', 'Nežádali jste o něj?', 'Váš účet'] as $text) {
            self::assertSame(1, preg_match(self::FORMAL_EMAIL['cs'], $text), $text);
        }

        self::assertSame(1, preg_match(self::FORMAL_EMAIL['de'], 'den Grund finden Sie in der E-Mail'));

        foreach (['čas, který jsi s námi strávil', 'puzzle, která jsi složil', 'díky, že jsi to vyzkoušel/a'] as $text) {
            self::assertSame(1, preg_match(self::GENDERED_CZECH, $text), $text);
        }

        foreach (self::FORMAL_EMAIL as $locale => $formal) {
            $emails = Yaml::parseFile(dirname(__DIR__) . "/translations/emails.{$locale}.yml");
            self::assertIsArray($emails);
            $said = array_fill_keys(self::EMAILS_SAY[$locale], false);
            $found = [];

            array_walk_recursive($emails, static function (mixed $text, int|string $key) use ($formal, $locale, &$said, &$found): void {
                if (!is_string($text)) {
                    return;
                }

                foreach (array_keys($said) as $phrase) {
                    $said[$phrase] = $said[$phrase] || str_contains($text, $phrase);
                }

                $spoken = str_replace(array_keys($said), '', $text);

                if (preg_match($formal, $spoken) === 1 || ($locale === 'cs' && preg_match(self::GENDERED_CZECH, $spoken) === 1)) {
                    $found[] = "{$key}: {$text}";
                }
            });

            self::assertSame([], $found, "{$locale}: an e-mail says ty / du to one reader, without their gender");
            self::assertSame([], array_keys($said, false, true), "{$locale}: no e-mail says this any more, take it out of EMAILS_SAY");
        }
    }
}
