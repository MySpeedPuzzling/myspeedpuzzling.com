<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\CallMeasurement;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\LiveVideo\CallMeasurementRuns;
use SpeedPuzzling\Web\Services\LiveVideo\CallMeasurementSettings;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Value\CallMeasurementRun;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What the two sides of a measuring run ask of the server, one `do` each: `start` a run, a `key` to its meeting, a `beat`
 * ("I am here, this is my step"), `end`. Every answer tells the open run and the other side's last beat, so nothing else
 * has to be read. No state of the site changes: a run lives in the cache (CallMeasurementRuns).
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class CallMeasurementRunController extends AbstractController
{
    public function __construct(
        private readonly CallMeasurementSettings $settings,
        private readonly CallMeasurementRuns $runs,
        private readonly OfficialResultsApi $api,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/admin/call/run', name: 'admin_call_measurement_run', methods: ['POST'])]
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

        try {
            return $this->answer($body);
        } catch (RealtimeKitRequestFailed $e) {
            $this->logger->info('A call of the measuring page to the video service failed', ['exception' => $e]);

            return OfficialResultsApi::error('video_unreachable', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws RealtimeKitRequestFailed
     */
    private function answer(array $body): JsonResponse
    {
        $do = $body['do'] ?? null;

        if ($do === 'start') {
            $mode = $body['mode'] ?? null;
            $codec = $body['codec'] ?? null;

            if (!in_array($mode, CallMeasurementRun::MODES, true) || !in_array($codec, CallMeasurementRun::CODECS, true)) {
                return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            $run = $this->runs->start($mode, $codec, detection: ($body['detection'] ?? null) === true);

            return OfficialResultsApi::json(['run' => $run->toArray(), 'other' => null]);
        }

        $id = is_string($body['run'] ?? null) ? $body['run'] : null;
        $run = $this->runs->open($id);

        if ($run === null) {
            return OfficialResultsApi::json(['run' => null, 'other' => null]);
        }

        if ($do === 'end' && $id !== null) {
            $this->runs->end();

            return OfficialResultsApi::json(['run' => null, 'other' => null]);
        }

        $answer = ['run' => $run->toArray()];

        if ($do === 'key' && $id !== null) {
            $answer['key'] = $this->runs->key($run, asHost: ($body['as'] ?? null) === 'host')->toArray();
        }

        $from = ($body['from'] ?? null) === CallMeasurementRuns::PHONE ? CallMeasurementRuns::PHONE : CallMeasurementRuns::PICTURES;

        if ($do === 'beat' && $id !== null) {
            $says = $body['says'] ?? null;
            $this->runs->beat($run, $from, is_array($says) ? $says : []);
        }

        $answer['other'] = $this->runs->lastBeat($run, $from === CallMeasurementRuns::PHONE ? CallMeasurementRuns::PICTURES : CallMeasurementRuns::PHONE);

        return OfficialResultsApi::json($answer);
    }
}
