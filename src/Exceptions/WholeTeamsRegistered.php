<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A setting that says what a registered pair or team is - its size, the kind of round, that one person registers it, that
 * people choose their rounds, that the event is in person - cannot change while somebody has a place in the round or waits for
 * one. Thrown before anything changed. `reason` is a key of whole_team.settings.registered.*
 */
final class WholeTeamsRegistered extends ConflictHttpException
{
    public const string ROUND = 'round';
    public const string NOT_BY_ROUND = 'not_by_round';
    public const string EVENT_ONLINE = 'event_online';

    /**
     * @param self::* $reason
     * @param non-empty-list<string> $roundNames
     */
    public function __construct(
        public readonly string $reason,
        public readonly array $roundNames,
    ) {
        parent::__construct('Somebody is registered in: ' . implode(', ', $roundNames));
    }

    public function translationKey(): string
    {
        return 'whole_team.settings.registered.' . $this->reason;
    }

    /**
     * @return array{'%rounds%': string}
     */
    public function translationParameters(): array
    {
        return ['%rounds%' => implode(', ', $this->roundNames)];
    }
}
