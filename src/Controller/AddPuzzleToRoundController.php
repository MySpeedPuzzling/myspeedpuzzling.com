<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\AutomaticRevealChangedMeanwhile;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Services\OrganizerMoment;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Ramsey\Uuid\Uuid;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Exceptions\PuzzleAlreadyInCompetitionRound;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PuzzleNameAlreadyPublic;
use SpeedPuzzling\Web\FormData\RoundPuzzleFormData;
use SpeedPuzzling\Web\FormType\RoundPuzzleFormType;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionRounds;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddPuzzleToRoundController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OrganizerMoment $organizerMoment,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private readonly GetCompetitionRounds $getCompetitionRounds,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pridat-puzzle-do-kola/{roundId}',
            'en' => '/en/add-puzzle-to-round/{roundId}',
            'es' => '/es/add-puzzle-to-round/{roundId}',
            'ja' => '/ja/add-puzzle-to-round/{roundId}',
            'fr' => '/fr/add-puzzle-to-round/{roundId}',
            'de' => '/de/add-puzzle-to-round/{roundId}',
        ],
        name: 'add_puzzle_to_round',
    )]
    public function __invoke(Request $request, string $roundId, #[CurrentUser] UserInterface $user): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $competition = $this->getCompetitionEvents->byId($competitionId);

        $formData = new RoundPuzzleFormData();
        // "Add and choose another": the next one starts as secret as the last one was
        $hideModeOfTheLast = PuzzleHideMode::tryFrom($request->query->getString('secret'));

        if ($hideModeOfTheLast !== null) {
            $formData->hideUntilRoundStarts = true;
            $formData->hideMode = $hideModeOfTheLast;
        }

        $form = $this->createForm(RoundPuzzleFormType::class, $formData, [
            'competition_id' => $competitionId,
        ]);
        // The box photo of a refused submit comes back (FormPhotoStash) - organisers have a player profile
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $restoredPhotos = $playerId !== null ? $this->formPhotoStash->restore($request, $form, $playerId) : [];
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        // The round's automatic reveal the page named under "Hide until the round starts" (a Unix timestamp) - the
        // handler adds a secret puzzle only while the round still has it. Missing or malformed (a page from before
        // this field): asked again on the page as it is now.
        $postedAutomaticRevealAt = (string) $request->request->get('automatic_reveal_at');
        $shownAutomaticRevealAt = preg_match('/^\d{1,12}\z/', $postedAutomaticRevealAt) === 1
            ? new DateTimeImmutable('@' . $postedAutomaticRevealAt)
            : null;

        // Said right away, whatever else the form refuses: a submit refused for another reason (a typo) re-renders the
        // page with the round's moment as it is now, and its next save must not quietly take a moment that moved behind
        // the organiser's back. The handler checks it again under its lock.
        if (
            $form->isSubmitted()
            && $form->get('hideUntilRoundStarts')->getData() === true
            && $shownAutomaticRevealAt?->getTimestamp() !== $round->automaticRevealAt()->getTimestamp()
        ) {
            $form->get('hideUntilRoundStarts')->addError(new FormError($this->translator->trans('competition.reveal.flash.automatic_changed', [
                '%time%' => $this->organizerMoment->format($round->automaticRevealAt(), $round->displayTimezone(), $round->isTimezoneAssumed()),
            ])));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            assert($data->puzzle !== null);
            assert($data->brand !== null);

            // Another organiser's secret puzzle is not theirs to use (the picker never offers it)
            if (Uuid::isValid($data->puzzle)) {
                $this->secretPuzzleAccess->assertVisible($data->puzzle, alsoWhileImageHidden: true);
            }

            try {
                $this->messageBus->dispatch(new AddPuzzleToCompetitionRound(
                    roundPuzzleId: Uuid::uuid7(),
                    roundId: $roundId,
                    userId: $user->getUserIdentifier(),
                    brand: $data->brand,
                    puzzle: $data->puzzle,
                    piecesCount: $data->piecesCount,
                    puzzlePhoto: $data->puzzlePhoto,
                    eans: EanList::fromInputs($data->puzzleEans),
                    brandCodes: BrandCodeList::fromInputs($data->puzzleBrandCodes),
                    hideUntilRoundStarts: $data->hideUntilRoundStarts,
                    hideMode: $data->hideMode,
                    shownAutomaticRevealAt: $shownAutomaticRevealAt,
                ));
            } catch (AutomaticRevealChangedMeanwhile) {
                // The handler cleared the entity manager (SecretPuzzleHides::lockForAddingTo()) - read the round again;
                // the page comes back with the moment the round has now (the message names the same one the page
                // sends along), everything typed and the photo kept
                $round = $this->competitionRoundRepository->get($roundId);
                $form->get('hideUntilRoundStarts')->addError(new FormError($this->translator->trans('competition.reveal.flash.automatic_changed', [
                    '%time%' => $this->organizerMoment->format($round->automaticRevealAt(), $round->displayTimezone(), $round->isTimezoneAssumed()),
                ])));

                return $this->page($form, $competition, $round, $restoredPhotos, $playerId);
            } catch (PuzzleHiddenByHand | PuzzleNameAlreadyPublic $refusal) {
                // The handler cleared the entity manager (SecretPuzzleHides::lock()) - read the round again
                $round = $this->competitionRoundRepository->get($roundId);
                // A placeholder hidden by MySpeedPuzzling itself is no round's to hide or reveal; a name already out
                // stays out
                $form->get($refusal instanceof PuzzleNameAlreadyPublic ? 'hideMode' : 'puzzle')->addError(new FormError($this->translator->trans(
                    $refusal instanceof PuzzleNameAlreadyPublic ? 'competition.reveal.flash.name_already_public' : 'competition.reveal.flash.puzzle_hidden_by_hand',
                )));

                return $this->page($form, $competition, $round, $restoredPhotos, $playerId);
            } catch (HandlerFailedException $e) {
                $nested = $e->getPrevious() ?? $e;

                if (!$nested instanceof PuzzleAlreadyInCompetitionRound) {
                    throw $e;
                }

                $round = $this->competitionRoundRepository->get($roundId);

                // A form error makes the form invalid, so render() answers 422 - Turbo Drive drops a 200
                $form->get('puzzle')->addError(new FormError($this->translator->trans(
                    'competition.round_puzzles.already_in_round',
                    ['%round%' => $nested->roundName],
                )));

                return $this->page($form, $competition, $round, $restoredPhotos, $playerId);
            }

            // After the commit: the event's displays read the round's visible puzzles again (competition toolkit D5)
            $this->displayLiveUpdates->puzzlesChanged($roundId);

            if ($playerId !== null) {
                $this->formPhotoStash->forget($restoredPhotos, $playerId);
            }

            $this->addFlash('success', $this->translator->trans('competition.flash.puzzle_added'));

            // Other rounds of the category may have the same puzzle (a challenge and an open round on one puzzle) - said
            // once, so the organiser knows how solving times find their round
            if (Uuid::isValid($data->puzzle)) {
                $sharedWith = $this->getCompetitionRounds->roundsSharingPuzzleInCategory($competitionId, [$data->puzzle], $round->category, $roundId);

                if ($sharedWith !== []) {
                    $this->addFlash('info', $this->translator->trans('competition.round_puzzles.shared_notice', [
                        '%rounds%' => implode(', ', $sharedWith),
                    ]));
                }
            }

            if ($request->request->getString('another') !== '') {
                return $this->redirectToRoute('add_puzzle_to_round', array_filter([
                    'roundId' => $roundId,
                    'secret' => $data->hideUntilRoundStarts ? $data->hideMode->value : null,
                    'return' => ReturnUrl::tryFrom($request->query->getString('return'))?->path,
                    'return_title' => $request->query->getString('return_title'),
                ], static fn (null|string $value): bool => $value !== null && $value !== ''));
            }

            // Opened from a page that wants the organiser back (the series page's quick "Add puzzle", W3)
            $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));
            if ($returnUrl !== null) {
                return $this->redirect((string) $returnUrl);
            }

            return $this->redirectToRoute('manage_round_puzzles', ['roundId' => $roundId]);
        }

        return $this->page($form, $competition, $round, $restoredPhotos, $playerId);
    }

    /**
     * The add form - a submitted form with an error is answered 422 by render(), with the photo kept (FormPhotoStash).
     * The page names the round's automatic reveal as read in this request and sends it along (automatic_reveal_at).
     *
     * @param FormInterface<RoundPuzzleFormData> $form
     * @param array<string, null|string> $restoredPhotos
     */
    private function page(FormInterface $form, CompetitionEvent $competition, CompetitionRound $round, array $restoredPhotos, null|string $playerId): Response
    {
        return $this->render('add_puzzle_to_round.html.twig', [
            'form' => $form,
            'competition' => $competition,
            'round' => $round,
            // The round's automatic reveal (start + its reveal delay) is over: a secret puzzle added now with it is
            // revealed at once - the form says so
            'revealed_right_away' => $round->automaticRevealAt() <= $this->clock->now(),
            'kept_photos' => $playerId !== null ? $this->formPhotoStash->keep($form, $restoredPhotos, $playerId) : [],
        ]);
    }
}
