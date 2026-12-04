<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\InternalApi\LeagueRosterApi;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\RosterUpload;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Upload a league roster (docs/features/internal-api.md "Leagues", docs/features/leagues/roster-import.md - the roster
 * page's upload): multipart `files[]` - the ticketing exports as they are (1-3: the questionnaire plus a tickets or an
 * orders export, CSV or xlsx), joined on the order number, only the whitelisted columns kept. Nothing is imported yet:
 * 201 + the preview with its `token` and `fingerprint`; then PUT …/roster/{token}/choices and POST …/confirm. 422
 * `roster_not_usable` (+ `errors`) for files that are not recognised or do not join. Kept 24 h, credited to
 * INTERNAL_API_REVIEWER_PLAYER_ID (empty = 400).
 */
final class UploadLeagueRosterController extends AbstractController
{
    public function __construct(
        private readonly LeagueApiReader $reader,
        private readonly RosterUpload $rosterUpload,
        private readonly ParticipantImportStash $stash,
        private readonly LeagueRosterApi $rosterApi,
        private readonly TranslatorInterface $translator,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/roster',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();

        if ($this->reviewerPlayerId === '') {
            throw new BadRequestHttpException('INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to keep the upload for.');
        }

        $files = $request->files->all()['files'] ?? null;
        $files = $files instanceof UploadedFile ? [$files] : $files;

        if (!is_array($files) || $files === [] || array_filter($files, static fn (mixed $file): bool => !$file instanceof UploadedFile) !== []) {
            throw new BadRequestHttpException('Send the exports as multipart "files[]" (1-3 files).');
        }

        /** @var list<UploadedFile> $files */
        $files = array_values($files);
        $errors = [];

        foreach ($files as $file) {
            if (ParticipantFileFormat::fromFileName($file->getClientOriginalName()) === null) {
                $errors[] = new TranslatableMessage('league_roster.join.not_recognised', ['%file%' => mb_substr($file->getClientOriginalName(), 0, 100)]);
            }
        }

        $table = $errors === [] ? $this->rosterUpload->join($files) : null;
        $errors = $table !== null && $table->isUsable() === false ? $table->errors : $errors;

        if ($errors !== [] || $table === null) {
            return LeagueApiRefusal::refused(Response::HTTP_UNPROCESSABLE_ENTITY, 'roster_not_usable', 'The files cannot be imported as a roster.', [
                'errors' => array_map(fn (TranslatableMessage $error): string => $error->trans($this->translator, 'en'), $errors),
            ]);
        }

        $stashed = $this->stash->keepRoster($table, $table->toCsv(), ParticipantImportStash::leagueScope($leagueId), $this->reviewerPlayerId);

        if ($stashed === null) {
            throw new \RuntimeException('The roster upload could not be kept.');
        }

        $request->attributes->set(InternalApiAuditSubscriber::CREATED_ID_ATTRIBUTE, $stashed->token);
        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, ['teams' => count($table->teams)]);

        return new JsonResponse(
            $this->rosterApi->preview($leagueId, $stashed->token, $table, $this->rosterApi->plan($leagueId, $stashed->token, $table)),
            Response::HTTP_CREATED,
        );
    }
}
