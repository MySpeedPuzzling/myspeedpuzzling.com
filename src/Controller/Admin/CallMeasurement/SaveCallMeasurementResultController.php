<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\CallMeasurement;

use DateTimeImmutable;
use SpeedPuzzling\Web\Message\SaveCallMeasurementResult;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\LiveVideo\CallMeasurementSettings;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Value\CallMeasurementRun;
use SpeedPuzzling\Web\Value\CallMeasurementWarmth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The phone sends the result of a finished measuring run. The run is long closed here when the phone had no connection at
 * the end, so it is not asked for: an admin's phone is believed.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class SaveCallMeasurementResultController extends AbstractController
{
    public const int TEXT_BYTES_AT_MOST = 100_000;
    private const int PHONE_NAME_LENGTH_AT_MOST = 100;
    private const int DURATION_SECONDS_AT_MOST = 86_400;

    public function __construct(
        private readonly CallMeasurementSettings $settings,
        private readonly OfficialResultsApi $api,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/admin/call/result', name: 'admin_call_measurement_save_result', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        if ($this->settings->isOn() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->api->hasValidCsrfHeader($request) === false) {
            return OfficialResultsApi::error('invalid_csrf_token', JsonResponse::HTTP_FORBIDDEN);
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $message = self::message($body);

        if ($message === null) {
            return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->messageBus->dispatch($message);

        return OfficialResultsApi::json(['saved' => true]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function message(array $body): null|SaveCallMeasurementResult
    {
        $runId = $body['runId'] ?? null;
        $mode = $body['mode'] ?? null;
        $codec = $body['codec'] ?? null;
        $detection = $body['detection'] ?? null;
        $startedAtMs = $body['startedAtMs'] ?? null;
        $durationSeconds = $body['durationSeconds'] ?? null;
        $text = $body['text'] ?? null;

        if (
            !is_string($runId) || preg_match('/\A[0-9a-f]{12}\z/', $runId) !== 1
            || !is_string($mode) || !in_array($mode, CallMeasurementRun::MODES, true)
            || !is_string($codec) || !in_array($codec, CallMeasurementRun::CODECS, true)
            || !is_bool($detection)
            || !is_int($startedAtMs) || $startedAtMs < 0 || $startedAtMs > 4_102_444_800_000
            || !is_int($durationSeconds) || $durationSeconds < 0 || $durationSeconds > self::DURATION_SECONDS_AT_MOST
            || !is_string($text) || trim($text) === '' || strlen($text) > self::TEXT_BYTES_AT_MOST || str_contains($text, "\0")
        ) {
            return null;
        }

        $phoneName = is_string($body['phoneName'] ?? null) ? trim(str_replace("\0", '', $body['phoneName'])) : '';

        return new SaveCallMeasurementResult(
            runId: $runId,
            mode: $mode,
            codec: $codec,
            detection: $detection,
            startedAt: new DateTimeImmutable('@' . intdiv($startedAtMs, 1000)),
            durationSeconds: $durationSeconds,
            text: $text,
            phoneName: $phoneName === '' ? null : mb_substr($phoneName, 0, self::PHONE_NAME_LENGTH_AT_MOST),
            batteryBefore: self::percent($body['batteryBefore'] ?? null),
            batteryAfter: self::percent($body['batteryAfter'] ?? null),
            warmth: is_string($body['warmth'] ?? null) ? CallMeasurementWarmth::tryFrom($body['warmth']) : null,
        );
    }

    private static function percent(mixed $value): null|int
    {
        return is_int($value) && $value >= 0 && $value <= 100 ? $value : null;
    }
}
