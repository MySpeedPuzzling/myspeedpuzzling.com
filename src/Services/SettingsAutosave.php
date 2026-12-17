<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings pages' switches save as they are flipped (assets/controllers/settings_autosave_controller.js,
 * docs/features/settings.md): the script posts the switch's form with this header and counts only `{"saved": true}` as
 * saved. Without the header (no script) the same form is an ordinary post answered by a redirect and a flash.
 */
final class SettingsAutosave
{
    public const string HEADER = 'X-Settings-Autosave';

    public static function isAskedBy(Request $request): bool
    {
        return $request->headers->get(self::HEADER) === '1';
    }

    public static function answer(bool $saved): JsonResponse
    {
        return new JsonResponse(['saved' => $saved], $saved ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
