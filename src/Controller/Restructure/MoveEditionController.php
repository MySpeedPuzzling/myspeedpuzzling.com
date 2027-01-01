<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Restructure;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugTaken;
use SpeedPuzzling\Web\Exceptions\EditionAlreadyInSeries;
use SpeedPuzzling\Web\Exceptions\EditionNotMovableIntoDraft;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionSlug;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\RejectedEventNotMovable;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\FormData\MoveEditionFormData;
use SpeedPuzzling\Web\FormType\MoveEditionFormType;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Query\GetRestructureChoices;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\RestructureChoice;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\CompetitionSlugGenerator;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Services\CompetitionUrlField;
use SpeedPuzzling\Web\Services\Restructuring\MoveRefusalText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Move to a series" of a one-time event and "Move to another series" of an edition (docs/features/organizations/
 * README.md "Restructuring tools") → MoveEventToSeries. The select offers the series the viewer may edit besides the
 * edition's own (admins: every series not rejected), the ones not public yet marked. The
 * address field is needed only when the edition's address is taken in the target series - every refusal is an error on
 * the form (422), success goes to the edition's new page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MoveEditionController extends AbstractController
{
    public function __construct(
        readonly private CompetitionRepository $competitionRepository,
        readonly private GetRestructureChoices $getRestructureChoices,
        readonly private GetCompetitionPermissions $getCompetitionPermissions,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CompetitionSlugGenerator $slugGenerator,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private CompetitionSeriesRepository $competitionSeriesRepository,
        readonly private CompetitionUrlField $urlField,
        readonly private MoveRefusalText $moveRefusalText,
    ) {
    }

    #[Route(
        path: '/{_locale}/move-edition/{competitionId}',
        name: 'move_edition',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $edition = $this->competitionRepository->get($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $series = $edition->series;

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);
        $permissions = $this->getCompetitionPermissions->forPlayer($profile->playerId);
        $currentSeriesId = $series?->id->toString();

        $choices = array_values(array_filter(
            $this->getRestructureChoices->series(),
            static fn (RestructureChoice $choice): bool => $choice->id !== $currentSeriesId
                && ($profile->isAdmin || $permissions->canEditSeries($choice->id)),
        ));

        $form = $this->createForm(MoveEditionFormType::class, new MoveEditionFormData(), [
            'action' => $this->generateUrl('move_edition', ['competitionId' => $competitionId]),
            'series_choices' => self::choices($choices, $this->translator->trans('restructure.draft_mark'), $this->translator->trans('restructure.pending_mark')),
        ]);
        $form->handleRequest($request);
        // After a taken address: a free one in the chosen series, and the address it would live at
        $suggestedSlug = null;
        $slugPrefix = null;

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            assert($data->seriesId !== null);
            $slug = $data->slug !== null && trim($data->slug) !== '' ? $this->slugGenerator->normalize($data->slug) : null;

            if ($slug !== null && CompetitionSlugGenerator::isValid($slug) === false) {
                $form->get('slug')->addError(new FormError($this->translator->trans('restructure.slug_invalid')));
            } else {
                try {
                    $this->messageBus->dispatch(new MoveEventToSeries(
                        competitionId: $edition->id->toString(),
                        targetSeriesId: $data->seriesId,
                        actingPlayerId: $profile->playerId,
                        newSlug: $slug,
                    ));

                    $this->addFlash('success', $this->translator->trans($series === null ? 'restructure.move_event.flash.moved' : 'restructure.move_edition.flash.moved'));

                    // The same entity, moved by the handler
                    $moved = $this->competitionRepository->get($competitionId);
                    assert($moved->series !== null);

                    // A series (or an edition) without a slug has no page address - its manage page instead
                    if ($moved->series->slug === null || $moved->slug === null) {
                        return $this->redirectToRoute('manage_competition_series', ['seriesId' => $moved->series->id->toString()]);
                    }

                    return $this->redirectToRoute('edition_detail', [
                        'seriesSlug' => $moved->series->slug,
                        'editionSlug' => $moved->slug,
                    ]);
                } catch (CompetitionSlugTaken) {
                    $form->get('slug')->addError(new FormError($this->translator->trans('restructure.move_edition.slug_taken')));
                    $target = $this->competitionSeriesRepository->get($data->seriesId);
                    $suggestedSlug = $this->slugGenerator->numberedFree($slug ?? $edition->slug ?? $this->slugGenerator->normalize($edition->name), $target->id->toString(), $competitionId);
                    $slugPrefix = $target->slug !== null
                        ? $this->urlField->prefix('edition_detail', 'editionSlug', ['seriesSlug' => $target->slug])
                        : null;
                } catch (InvalidCompetitionSlug) {
                    $form->get('slug')->addError(new FormError($this->translator->trans('restructure.slug_invalid')));
                } catch (EditionAlreadyInSeries) {
                    $form->get('seriesId')->addError(new FormError($this->translator->trans('restructure.move_edition.same_series')));
                } catch (EditionNotMovableIntoDraft | OnlineTimingInUse | RejectedEventNotMovable | WholeTeamsRegistered $refusal) {
                    $form->get('seriesId')->addError(new FormError($this->moveRefusalText->of($refusal) ?? $refusal->getMessage()));
                }
            }
        }

        return $this->render('restructure/move_edition.html.twig', [
            'form' => $form,
            'edition' => $edition,
            'series' => $series,
            'has_choices' => $choices !== [],
            'suggested_slug' => $suggestedSlug,
            'slug_prefix' => $slugPrefix,
        ]);
    }

    /**
     * @param list<RestructureChoice> $choices
     * @return array<string, string> label => id
     */
    private static function choices(array $choices, string $draftMark, string $pendingMark): array
    {
        $options = [];

        foreach ($choices as $choice) {
            $mark = $choice->isDraft ? $draftMark : ($choice->isPending ? $pendingMark : null);
            $label = $choice->label() . ($mark !== null ? ' (' . $mark . ')' : '');
            // Two series of one name stay two options
            $options[isset($options[$label]) ? $label . ' #' . substr($choice->id, -4) : $label] = $choice->id;
        }

        return $options;
    }
}
