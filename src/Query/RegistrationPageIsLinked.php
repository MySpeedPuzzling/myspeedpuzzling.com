<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * Whether the registration card, "Your events" and the e-mails lead to "Your registration" (MyRegistrationController): at
 * every event that manages registration. An online event without questions of its own stays as it is until the events of
 * February 2027 are over - then this class goes (docs/TODO.md). "Online" is EventIsOnline's: an edition by its series.
 */
final class RegistrationPageIsLinked
{
    public static function at(bool $asksOwnQuestions, bool $isOnline): bool
    {
        return $asksOwnQuestions || $isOnline === false;
    }

    /**
     * The same in SQL - `$competition` is the alias of the event's row, `$series` of its series (LEFT JOINed)
     */
    public static function sql(string $competition, string $series): string
    {
        return "({$competition}.registration_has_own_questions OR NOT (" . EventIsOnline::sql($competition, $series) . '))';
    }
}
