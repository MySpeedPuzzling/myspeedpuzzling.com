<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * CopyRoundPeople refused as a whole - nothing was read further or written: a round that is not one of the event
 * (`unknown_round`, 404), a round without pairs/teams, of another category or the round itself (`wrong_round`, 422), the event
 * changing between the read and the write (`changed_meanwhile`, 409 - send it again).
 */
final class RoundPeopleNotCopied extends HttpException implements InternalApiErrorCode
{
    public const string UNKNOWN_ROUND = 'unknown_round';
    public const string WRONG_ROUND = 'wrong_round';
    public const string CHANGED_MEANWHILE = 'changed_meanwhile';

    private function __construct(
        int $status,
        string $message,
        private readonly string $errorCode,
    ) {
        parent::__construct($status, $message);
    }

    public static function unknownRound(string $roundId): self
    {
        return new self(404, sprintf('Round %s is not a round of this event. Nothing was changed.', $roundId), self::UNKNOWN_ROUND);
    }

    public static function soloRound(string $roundName): self
    {
        return new self(422, sprintf('"%s" is a solo round - only pairs and teams have people to copy. Nothing was changed.', $roundName), self::WRONG_ROUND);
    }

    public static function otherCategory(string $roundName): self
    {
        return new self(422, sprintf('"%s" is a round of another category - pairs go to pairs rounds, teams to teams rounds. Nothing was changed.', $roundName), self::WRONG_ROUND);
    }

    public static function sameRound(): self
    {
        return new self(422, 'The round itself cannot be one of the rounds its people are copied to. Nothing was changed.', self::WRONG_ROUND);
    }

    public static function changedMeanwhile(): self
    {
        return new self(409, 'The event\'s participants changed meanwhile - send it again. Nothing was changed.', self::CHANGED_MEANWHILE);
    }

    public function internalApiErrorCode(): string
    {
        return $this->errorCode;
    }
}
