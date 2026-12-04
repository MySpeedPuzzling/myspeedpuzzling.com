<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueCategoryLocked;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Exceptions\LeagueWeeksChanged;
use SpeedPuzzling\Web\Exceptions\UnknownLeagueRule;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The league endpoints' refusals (docs/features/internal-api.md "Leagues"): the league handlers' exceptions as JSON
 * with a stable `code` a script branches on, plus what names the culprit (`field`, `roundId`, `participantIds`, …).
 * Each keeps its own status - 422 for an input the league cannot take, 409 for a conflict with what is stored (a taken
 * address or ticket, weeks changed meanwhile, divisions in use, a person on two teams of a division) - and nothing was
 * written (one transaction per message). Codes are never renamed.
 */
final class LeagueApiRefusal
{
    /**
     * Dispatches a league message; a refusal of its handler becomes the JSON answer instead of the envelope.
     */
    public static function dispatch(MessageBusInterface $messageBus, object $message): Envelope|JsonResponse
    {
        try {
            return $messageBus->dispatch($message);
        } catch (HttpException $exception) {
            return self::of($exception) ?? throw $exception;
        }
    }

    /**
     * Null for an exception that is no league refusal (a 404 of an unknown id, a bug) - the caller rethrows it.
     */
    public static function of(HttpException $exception): null|JsonResponse
    {
        return match (true) {
            $exception instanceof LeagueInputRefused => self::json($exception, $exception->reason, ['field' => $exception->field]),
            $exception instanceof UnknownLeagueRule => self::json($exception, 'unknown_rule', ['family' => $exception->family, 'key' => $exception->key]),
            $exception instanceof InvalidLeagueRules => self::json($exception, 'invalid_rule', ['field' => $exception->field]),
            $exception instanceof LeagueSlugTaken => self::json($exception, 'slug_taken', ['slug' => $exception->slug]),
            $exception instanceof LeagueCategoryLocked => self::json($exception, 'category_locked'),
            $exception instanceof LeagueHomeInvalid => self::json($exception, 'home_invalid'),
            $exception instanceof LeagueAccessDenied => self::json($exception, 'access_denied'),
            $exception instanceof LeagueDivisionsInUse => self::json($exception, 'divisions_' . $exception->reason, [
                'divisionNames' => $exception->divisionNames,
                'entrantCount' => $exception->entrantCount,
                'weekRoundCount' => $exception->weekRoundCount,
            ]),
            $exception instanceof LeagueWeeksChanged => self::json($exception, 'weeks_changed', ['currentVersion' => $exception->currentVersion]),
            $exception instanceof LeagueRoundRefused => self::json($exception, 'round_' . $exception->reason, ['roundId' => $exception->roundId]),
            $exception instanceof LeagueExternalIdTaken => self::json($exception, 'ticket_taken', ['ticket' => $exception->externalId]),
            $exception instanceof LeagueLinkRefused => self::json($exception, $exception->reason, ['participantIds' => $exception->participantIds]),
            default => null,
        };
    }

    /**
     * A refusal the endpoint itself finds before dispatching (e.g. an unknown rule key, a stale roster preview).
     *
     * @param array<string, mixed> $extra
     */
    public static function refused(int $status, string $code, string $error, array $extra = []): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'code' => $code] + $extra, $status);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function json(HttpException $exception, string $code, array $extra = []): JsonResponse
    {
        $status = $exception->getStatusCode();

        return new JsonResponse(
            ['error' => $exception->getMessage() !== '' ? $exception->getMessage() : (Response::$statusTexts[$status] ?? 'Error'), 'code' => $code] + $extra,
            $status,
        );
    }
}
