<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNames\ParticipantNamesSetting;
use SpeedPuzzling\Web\Value\ParticipantNames\PublicNames;
use SpeedPuzzling\Web\Value\ParticipantNames\ShortenedNames;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The names an event's public pages show now (docs/features/competitions-management/participant-names-privacy.md).
 *
 * **No statement for an event showing full names**: every public reader selects the event's `participant_names` column
 * in the statement it runs anyway (sqlColumn()) and hands it here - NULL = PublicNames::full() at once. Only an event
 * that chose shortened names costs one statement (its setting, dates, zone and every participant's name - the set the
 * shortened names are told apart in), once per event and request.
 *
 * **One person's name hidden by the organisers** (hidden-names.md) is a fact of the person, not of the event: every
 * public reader selects sqlIsHidden() with the name, hands it to PublicNames::name(), and sorts by sqlOrder() - in the
 * place of the real name a hidden one would still give itself away. `HiddenNamesCoverageTest` knows every reader.
 */
final class GetPublicParticipantNames implements ResetInterface
{
    /** @var array<string, PublicNames> */
    private array $byEvent = [];

    public function __construct(
        private readonly Connection $database,
        private readonly ClockInterface $clock,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * The column a public reader adds to its statement: the event's choice (NULL = full names).
     */
    public static function sqlColumn(string $competitionAlias): string
    {
        return "{$competitionAlias}.participant_names";
    }

    /**
     * Whether the organisers hid this person's name - next to every name a public reader selects.
     */
    public static function sqlIsHidden(string $participantAlias): string
    {
        return "({$participantAlias}.name_hidden_at IS NOT NULL)";
    }

    /**
     * What a public list of people sorts by in place of the name: hidden ones come last (followed by the id).
     */
    public static function sqlOrder(string $participantAlias): string
    {
        return "CASE WHEN {$participantAlias}.name_hidden_at IS NULL THEN {$participantAlias}.name END";
    }

    /**
     * @param null|string $shown the event's `participant_names` (sqlColumn()) as the caller's statement read it
     */
    public function forEvent(string $competitionId, null|string $shown): PublicNames
    {
        if ($shown === null || ParticipantNamesShown::tryFrom($shown) === null) {
            return PublicNames::full($this->hiddenName());
        }

        $key = strtolower($competitionId);

        return $this->byEvent[$key] ??= $this->load($key);
    }

    /**
     * For a reader that has no statement of its own to carry the column (one statement whatever the event chose).
     */
    public function ofEvent(string $competitionId): PublicNames
    {
        $key = strtolower($competitionId);

        return $this->byEvent[$key] ??= $this->load($key);
    }

    /**
     * For a list that brings people of several events together (a ranking over time): which of the events shorten names
     * now, and in which order their names are typed. One statement; the caller tells the names apart over its own list.
     *
     * @param list<string> $competitionIds
     *
     * @return array<string, ParticipantNameOrder> event id (lower case) => order; an event showing full names is left out
     */
    public function eventsShorteningNow(array $competitionIds): array
    {
        if ($competitionIds === []) {
            return [];
        }

        $orders = [];
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT c.id, c.participant_names, c.participant_name_order, c.date_from, c.date_to, c.registration_timezone, c.location_country_code, cs.location_country_code AS series_country_code
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id IN (:ids) AND c.participant_names IS NOT NULL
SQL,
            ['ids' => $competitionIds],
            ['ids' => ArrayParameterType::STRING],
        );

        foreach ($rows as $row) {
            /** @var array{id: string, participant_names: null|string, participant_name_order: null|string, date_from: null|string, date_to: null|string, registration_timezone: null|string, location_country_code: null|string, series_country_code: null|string} $row */
            $setting = self::setting($row);

            if ($setting->shortensAt($this->clock->now())) {
                $orders[strtolower($row['id'])] = $setting->order;
            }
        }

        return $orders;
    }

    public function reset(): void
    {
        $this->byEvent = [];
    }

    /** The words the whole site has for somebody who is not shown */
    public function hiddenName(): string
    {
        return $this->translator->trans('secret_puzzler_name');
    }

    private function load(string $competitionId): PublicNames
    {
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    c.participant_names,
    c.participant_name_order,
    c.date_from,
    c.date_to,
    c.registration_timezone,
    c.location_country_code,
    cs.location_country_code AS series_country_code,
    (
        SELECT COALESCE(json_agg(cp.name), '[]')
        FROM competition_participant cp
        WHERE cp.competition_id = c.id AND cp.deleted_at IS NULL AND cp.name_hidden_at IS NULL
    ) AS names
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id = :competitionId
SQL,
            ['competitionId' => $competitionId],
        );

        if ($row === false) {
            return PublicNames::full($this->hiddenName());
        }

        /** @var array{participant_names: null|string, participant_name_order: null|string, date_from: null|string, date_to: null|string, registration_timezone: null|string, location_country_code: null|string, series_country_code: null|string, names: string} $row */
        $setting = self::setting($row);

        if ($setting->shortensAt($this->clock->now()) === false) {
            return PublicNames::full($this->hiddenName());
        }

        /** @var list<string> $names */
        $names = json_decode($row['names'], true, flags: JSON_THROW_ON_ERROR);

        return PublicNames::shortened(new ShortenedNames($names, $setting->order), $this->hiddenName());
    }

    /**
     * @param array{participant_names: null|string, participant_name_order: null|string, date_from: null|string, date_to: null|string, registration_timezone: null|string, location_country_code: null|string, series_country_code: null|string, ...} $row
     */
    private static function setting(array $row): ParticipantNamesSetting
    {
        $zone = RoundTimezone::resolve($row['registration_timezone'], $row['location_country_code'], $row['series_country_code']);
        $order = ParticipantNameOrder::tryFrom($row['participant_name_order'] ?? '') ?? ParticipantNameOrder::FirstLast;

        return new ParticipantNamesSetting(
            ParticipantNamesShown::tryFrom($row['participant_names'] ?? ''),
            $order,
            RegistrationAvailability::eventEndsAt(
                $row['date_from'] !== null ? new \DateTimeImmutable($row['date_from']) : null,
                $row['date_to'] !== null ? new \DateTimeImmutable($row['date_to']) : null,
                $zone,
            ),
        );
    }
}
