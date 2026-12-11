<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Query\GetAiExportRows;
use SpeedPuzzling\Web\Value\AiExport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\EnumRequirement;
use Throwable;

/**
 * An AI export (docs/features/internal-api.md "AI exports"): NDJSON, one record per line, streamed in chunks straight
 * from the database (GetAiExportRows) - the myspeedpuzzling/ai repository reads each export whole every run. Opened by
 * INTERNAL_API_TOKEN or the scoped INTERNAL_API_AI_TOKEN.
 *
 * One info line per call on the `ai_export` channel (export, rows, ms - Loki, never Sentry). A failure after the
 * first byte cannot change the status any more: the stream then ends with a line that is not JSON, so a reader that
 * parses every line fails and starts again instead of taking a shorter export as complete; the failure itself is
 * logged on the default channel (→ Sentry).
 */
final class AiExportController extends AbstractController
{
    public const string CONTENT_TYPE = 'application/x-ndjson';

    public const string FAILURE_LINE = '#export-failed';

    private const int FLUSH_EVERY = 1000;

    // The web's max_execution_time is 120 s; a whole export over a busy server may need longer. A limit still, so a
    // stuck stream cannot hold a worker forever. A fatal error (this limit, memory) skips FAILURE_LINE - the stream
    // then just ends, which is why a reader must also check the record count it expects is plausible
    private const int TIME_LIMIT_SECONDS = 900;

    public function __construct(
        private readonly GetAiExportRows $getAiExportRows,
        #[Autowire(service: 'monolog.logger.ai_export')]
        private readonly LoggerInterface $exportLogger,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/internal-api/ai/exports/{name}',
        requirements: ['name' => new EnumRequirement(AiExport::class)],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, AiExport $name): StreamedResponse
    {
        // No parameters yet - refused rather than ignored, so a future `since` never silently returns everything
        if ($request->query->count() > 0) {
            $errors = [];

            foreach (array_keys($request->query->all()) as $parameter) {
                $errors[(string) $parameter] = 'is not a parameter of this endpoint (it takes none).';
            }

            throw new InternalApiInvalidInput($errors);
        }

        $response = new StreamedResponse(function () use ($name): void {
            set_time_limit(self::TIME_LIMIT_SECONDS);
            $started = hrtime(true);
            $rows = 0;

            try {
                foreach ($this->getAiExportRows->rows($name) as $record) {
                    echo json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
                    $rows++;

                    if ($rows % self::FLUSH_EVERY === 0) {
                        flush();
                    }
                }
            } catch (Throwable $exception) {
                echo "\n", self::FAILURE_LINE, "\n";
                flush();

                $this->logger->error('AI export {export} failed after {rows} rows', [
                    'export' => $name->value,
                    'rows' => $rows,
                    'exception' => $exception,
                ]);

                return;
            }

            flush();

            $this->exportLogger->info('AI export {export}: {rows} rows in {ms} ms', [
                'export' => $name->value,
                'rows' => $rows,
                'ms' => intdiv(hrtime(true) - $started, 1_000_000),
            ]);
        });

        $response->headers->set('Content-Type', self::CONTENT_TYPE);
        $response->headers->set('Cache-Control', 'no-store');
        // No proxy buffering of a long stream (nginx-style proxies honour it; harmless elsewhere)
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }
}
