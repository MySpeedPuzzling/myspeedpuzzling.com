<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\ParticipantImportNotApplicable;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ApplyParticipantImport;
use SpeedPuzzling\Web\Query\GetParticipantLinkSuggestions;
use SpeedPuzzling\Web\Results\ParticipantImportResult;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPreviewBuilder;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Confirm" on the import preview: the form carries the previewed state (sheet, encoding, separator, mapping, mode)
 * and the plan's fingerprint. The plan is made again from the stashed file; anything that changed since the preview
 * sends the organiser back to it (docs/features/competitions-management/participant-import-preview.md D7, D8, D19).
 * Every answer is a 303.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ConfirmParticipantImportController extends AbstractController
{
    /** The flash with the number of people with a link suggestion after an import - the sheet's page renders it */
    public const string SUGGESTIONS_FLASH = 'participant_link_suggestions';

    public function __construct(
        private readonly ParticipantImportStash $stash,
        private readonly ParticipantImportPreviewBuilder $previewBuilder,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly GetParticipantLinkSuggestions $getParticipantLinkSuggestions,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/import-ucastniku-udalosti/{competitionId}/{token}/potvrdit',
            'en' => '/en/import-event-participants/{competitionId}/{token}/confirm',
            'es' => '/es/import-event-participants/{competitionId}/{token}/confirm',
            'ja' => '/ja/import-event-participants/{competitionId}/{token}/confirm',
            'fr' => '/fr/import-event-participants/{competitionId}/{token}/confirm',
            'de' => '/de/import-event-participants/{competitionId}/{token}/confirm',
        ],
        name: 'participant_import_confirm',
        requirements: ['token' => ParticipantImportPreviewController::TOKEN_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $token): Response
    {
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $toParticipants = $this->redirectToRoute('participants_sheet', [
            'competitionId' => $competitionId,
        ], Response::HTTP_SEE_OTHER);

        $input = $request->request->all();

        if (!$this->isCsrfTokenValid(ParticipantImportPreviewController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->flash('danger', 'competition.participants.import.confirm.expired');

            return $this->backToPreview($competitionId, $token, self::stateOf($input));
        }

        $stashed = $this->stash->describe($token, $competitionId);

        if ($stashed === null) {
            $this->flash('danger', 'competition.participants.import.confirm.gone');

            return $toParticipants;
        }

        if ($stashed->isApplied()) {
            $this->flash('info', 'competition.participants.import.confirm.already_imported');

            return $toParticipants;
        }

        $preview = $this->previewBuilder->build($stashed, $competitionId, $input);
        $plan = $preview->plan;
        $back = $this->backToPreview($competitionId, $token, $preview->query());

        // The mapping must be the one made for exactly these columns, and the plan the one the organiser saw
        if ($plan === null || $preview->rows === null || $preview->mappingFromInput === false || $plan->fingerprint !== $request->request->getString('fingerprint')) {
            $this->flash('warning', 'competition.participants.import.confirm.stale');

            return $back;
        }

        if ($plan->canBeApplied() === false) {
            $this->flash('danger', 'competition.participants.import.confirm.cannot_apply');

            return $back;
        }

        if ($plan->removesAnything()) {
            if ($request->request->getBoolean('confirm_removal') === false) {
                $this->flash('danger', 'competition.participants.import.confirm.removal_not_confirmed');

                return $back;
            }

            if ($plan->isLargeRemoval() && trim($request->request->getString('removed_count')) !== (string) $preview->removedPeople()) {
                $this->flash('danger', 'competition.participants.import.confirm.removed_count_wrong');

                return $back;
            }
        }

        $typedCount = trim($request->request->getString('removed_count'));

        try {
            $envelope = $this->messageBus->dispatch(new ApplyParticipantImport(
                $competitionId,
                $preview->rows,
                $plan->mode->value,
                $plan->fingerprint,
                confirmedRemovedCount: ctype_digit($typedCount) ? (int) $typedCount : null,
            ));
        } catch (ParticipantImportPreviewStale) {
            $this->flash('warning', 'competition.participants.import.confirm.stale');

            return $back;
        } catch (ParticipantImportNotApplicable) {
            $this->flash('danger', 'competition.participants.import.confirm.cannot_apply');

            return $back;
        }

        $this->stash->markApplied($token, $competitionId);
        $this->stash->discard($token, $competitionId);

        $result = $envelope->last(HandledStamp::class)?->getResult();
        assert($result instanceof ParticipantImportResult);

        $summary = $this->translator->trans('competition.participants.import.confirm.summary', [
            '%added%' => $result->added,
            '%updated%' => $result->updated - $result->restored,
            '%restored%' => $result->restored,
            '%unchanged%' => $result->unchanged,
            '%removed%' => $result->softDeleted + $result->removed,
        ]);

        // Full sync also takes people out of rounds and deletes the pairs/teams it empties
        if ($result->roundEntriesRemoved > 0 || $result->teamsRemoved > 0) {
            $summary .= ' ' . $this->translator->trans('competition.participants.import.confirm.summary_sync', [
                '%entries%' => $result->roundEntriesRemoved,
                '%teams%' => $result->teamsRemoved,
            ]);
        }

        $this->addFlash('success', $summary);

        // "N people may already have a profile - Review suggestions" (participant-linking.md §7.2): the sheet's page
        // renders it with the link to the People tab's filter
        $suggested = $this->getParticipantLinkSuggestions->peopleWithSuggestions($competitionId);

        if ($suggested > 0) {
            $this->addFlash(self::SUGGESTIONS_FLASH, (string) $suggested);
        }

        return $toParticipants;
    }

    /**
     * The previewed state from the posted hidden fields - for the way back when nothing else could be read.
     *
     * @param array<mixed> $input
     * @return array<string, mixed>
     */
    private static function stateOf(array $input): array
    {
        return array_intersect_key($input, array_flip(['sheet', 'encoding', 'separator', 'headers', 'map', 'tickets', 'ticketDivisions', 'roundNames', 'mode']));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function backToPreview(string $competitionId, string $token, array $query): RedirectResponse
    {
        return $this->redirectToRoute('participant_import_preview', [
            'competitionId' => $competitionId,
            'token' => $token,
            ...$query,
        ], Response::HTTP_SEE_OTHER);
    }

    private function flash(string $type, string $key): void
    {
        $this->addFlash($type, $this->translator->trans($key));
    }
}
