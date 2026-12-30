<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Doctrine\DBAL\Exception as DatabaseException;
use PDOException;
use Ramsey\Uuid\Uuid;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Stacktrace;

/**
 * An event of a refused statement goes to Sentry without the row: its values are not only in the error's text
 * (RefusedRowText takes them out of every text) but also in the arguments of the stack frames - the statement's
 * parameters, the message a handler got - and in the form that was sent. The names stay everywhere, and so do ids,
 * yes / no, and the statement itself, which has placeholders.
 */
final readonly class RefusedRowSentryScrubber
{
    public function scrub(Event $event): Event
    {
        if (!array_any($event->getExceptions(), self::isOfTheDatabase(...))) {
            return $event;
        }

        foreach ([$event->getStacktrace(), ...array_map(static fn (ExceptionDataBag $exception): null|Stacktrace => $exception->getStacktrace(), $event->getExceptions())] as $stacktrace) {
            foreach ($stacktrace?->getFrames() ?? [] as $frame) {
                $vars = $frame->getVars();
                $statement = str_starts_with($frame->getFunctionName() ?? '', 'Doctrine\\DBAL\\') && is_string($vars['sql'] ?? null) ? ['sql' => $vars['sql']] : [];
                $frame->setVars([...array_map(self::withoutValues(...), $vars), ...$statement]);
            }
        }

        $request = $event->getRequest();

        if (isset($request['data'])) {
            $request['data'] = self::withoutValues($request['data']);
            $event->setRequest($request);
        }

        return $event;
    }

    private static function isOfTheDatabase(ExceptionDataBag $exception): bool
    {
        return is_a($exception->getType(), DatabaseException::class, true) || is_a($exception->getType(), PDOException::class, true);
    }

    private static function withoutValues(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(self::withoutValues(...), $value),
            $value === null, is_bool($value) => $value,
            is_string($value) && Uuid::isValid($value) => $value,
            default => WithheldForm::WITHHELD,
        };
    }
}
