<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\ParticipantClaim\ParticipantClaimController;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistrationAnswers;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\RenameGuestRegistration;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetGuestRegistration;
use SpeedPuzzling\Web\Query\GetOwnWholeTeams;
use SpeedPuzzling\Web\Query\GetPersonsTeams;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Results\GuestRegistrationView;
use SpeedPuzzling\Web\Results\OwnRegistrationAnswers;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RegistrationQuestionForm;
use SpeedPuzzling\Web\Results\WholeTeamForm;
use SpeedPuzzling\Web\Results\RoundChoice;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\GuestRegistrationLinks;
use SpeedPuzzling\Web\Services\GuestRegistrationMemo;
use SpeedPuzzling\Web\Services\OrganisersContactUrl;
use SpeedPuzzling\Web\Services\ParticipantLinking\ClaimPageLimit;
use SpeedPuzzling\Web\Services\ParticipantLinking\ClaimTokenMemo;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\WholeTeamPages;
use SpeedPuzzling\Web\Services\WholeTeamsGivenBack;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GuestRegistrationForm;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The personal link of a registration without an account (docs/features/competitions-management/registration.md "Without
 * an account"): confirm it, later see it, change it, cancel it, connect it to an account. Who holds the link holds the
 * registration, so it is private like a claim link - its headers, its limits, nothing named for a link that is not valid.
 * Opening it changes nothing: mail scanners open links.
 */
final class GuestRegistrationLinkController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly GetGuestRegistration $getGuestRegistration,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetEventAttendance $getEventAttendance,
        private readonly GetRoundRegistrations $getRoundRegistrations,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly OrganisersContactUrl $organisersContactUrl,
        private readonly ClaimPageLimit $pageLimit,
        private readonly ClaimTokenMemo $tokenMemo,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly GuestRegistrationMemo $memo,
        private readonly GetRegistrationQuestions $getRegistrationQuestions,
        private readonly GetPersonsTeams $getPersonsTeams,
        private readonly GetOwnWholeTeams $getOwnWholeTeams,
        private readonly WholeTeamPages $wholeTeamPages,
        private readonly WholeTeamsGivenBack $wholeTeamsGivenBack,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/registrace/{token}',
            'en' => '/en/registration/{token}',
            'es' => '/es/registration/{token}',
            'ja' => '/ja/registration/{token}',
            'fr' => '/fr/registration/{token}',
            'de' => '/de/registration/{token}',
        ],
        name: 'guest_registration_link',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $token, Request $request): Response
    {
        return ParticipantClaimController::withPrivateHeaders($this->handle($token, $request));
    }

    private function handle(string $token, Request $request): Response
    {
        if ($this->pageLimit->accepts($request, null) === false) {
            return $this->unnamed('too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        if ($this->tokenMemo->isUnknown($token)) {
            return $this->unnamed('not_valid', Response::HTTP_NOT_FOUND);
        }

        $view = $this->getGuestRegistration->byToken($token);

        if ($view === null) {
            $this->tokenMemo->rememberUnknown($token);

            return $this->unnamed('not_valid', Response::HTTP_NOT_FOUND);
        }

        if ($this->isCompetitionPubliclyVisible->check($view->competitionId) === false) {
            return $this->unnamed('not_valid', Response::HTTP_NOT_FOUND);
        }

        $refusal = null;
        $missing = [];

        if ($request->isMethod('POST')) {
            $action = $request->request->getString('action');
            $refusal = $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))
                ? $this->act($action, $view, $request, $missing)
                : 'guest_registration.form.expired';

            if ($refusal === null && $action === 'again') {
                return $this->redirectToRoute('guest_registration', ['competitionId' => $view->competitionId], Response::HTTP_SEE_OTHER);
            }

            if ($refusal === null) {
                // Whoever asked in this browser does not wait for an e-mail any more
                $this->memo->startAnew($request, $view->competitionId);
                $this->sheetLiveUpdates->changedAfterResponse($view->competitionId);

                if ($this->getGuestRegistration->byToken($token) === null) {
                    return $this->redirect($this->competitionDetailUrl->of($view->competitionId), Response::HTTP_SEE_OTHER);
                }

                if ($action === 'cancel') {
                    // A round of theirs began: that one stays, and so does the registration
                    $this->addFlash('success', $this->translator->trans('round_registration.flash.began_stays'));
                }

                return $this->redirectToRoute('guest_registration_link', ['token' => $token], Response::HTTP_SEE_OTHER);
            }
        }

        $competition = $this->getCompetitionEvents->byId($view->competitionId);
        $registration = $this->getEventAttendance->forEvent($competition, null, true)->registration;
        $choice = $registration?->choice === null || $view->participantId === null
            ? $registration?->choice
            : new RoundChoice($registration->choice->rounds, $this->getRoundRegistrations->ofParticipant($view->competitionId, $view->participantId));

        $action = $request->isMethod('POST') ? $request->request->getString('action') : null;
        $own = $view->participantId !== null && $view->state($this->clock->now()) === 'registered'
            ? $this->getRegistrationQuestions->forParticipant($competition, $view->participantId, new PersonsRounds($choice->mine ?? []))
            : null;

        // From the e-mail to somebody who asked for more rounds: ticked, and only that - never one they cannot add here
        $asked = $request->isMethod('POST') || $registration?->isOpen() !== true || $view->participantId === null
            ? []
            : ($choice?->offeredOf(explode('.', strtolower($request->query->getString(GuestRegistrationLinks::TICKED)))) ?? []);

        $ticked = $refusal !== null && $action === 'rounds' ? self::ids($request, 'rounds') : [...$choice?->tickedFirst() ?? [], ...$asked];

        return $this->render('guest_registration/link.html.twig', [
            'state' => $view->state($this->clock->now()),
            'view' => $view,
            'token' => $token,
            'competition' => $competition,
            'competition_url' => $this->competitionDetailUrl->of($view->competitionId),
            // Null = the event does not manage its registration any more
            'registration' => $registration,
            'choice' => $choice,
            // Whom they play with - not yet at the online events that stay as they are (RegistrationPageIsLinked)
            'teams' => $registration?->isPageLinked === true && $view->participantId !== null ? $this->getPersonsTeams->ofParticipant($view->competitionId, $view->participantId) : [],
            'whole_teams' => $choice?->hasWholeTeams() === true && $view->participantId !== null ? $this->getOwnWholeTeams->ofParticipant($view->competitionId, $view->participantId) : [],
            'whole_team_page' => $this->wholeTeamPages->ofLink($view, $token),
            'refusal' => $refusal,
            'refused_action' => $refusal !== null ? $action : null,
            'missing' => $missing,
            // What comes with a round they add
            'own_questions' => $choice !== null && $registration->isOpen() ? RegistrationQuestionForm::ofRegistration(
                $own,
                $action === 'rounds' ? RegistrationOwnAnswers::fromRequest($request) : new RegistrationOwnAnswers(),
                $action === 'rounds' ? $missing : [],
                $choice->listedIds(),
                $ticked,
                choosesRounds: true,
            ) : null,
            'own_teams' => $registration?->isOpen() === true ? WholeTeamForm::of($choice, $action === 'rounds' ? RegistrationOwnAnswers::fromRequest($request, RegistrationAnswers::TEAMS_FIELD) : new RegistrationOwnAnswers(), $action === 'rounds' ? $missing : [], $ticked) : null,
            'contact_url' => $own !== null ? $this->organisersContactUrl->of($competition) : null,
            'known_contact_url' => $own !== null ? $this->organisersContactUrl->known($competition) : null,
            'answers' => $registration !== null && $own !== null ? OwnRegistrationAnswers::of(
                $competition,
                $registration,
                $refusal !== null && $action === 'answers' ? RegistrationOwnAnswers::fromRequest($request) : null,
                $refusal !== null && $action === 'answers' ? RegistrationOwnAnswers::fromRequest($request, MyRegistrationController::SHOWN_FIELD) : null,
                $action === 'answers' ? $missing : [],
                $own,
            ) : null,
            // As they were sent - none ticked is an answer too
            'ticked' => $ticked,
            'asks_for_more' => $asked !== [],
            'person' => $refusal !== null && $request->request->getString('action') === 'person'
                ? [
                    'name' => $request->request->getString('name'),
                    'country' => $request->request->getString('country'),
                    'had_name' => $request->request->getString('had_name'),
                    'had_country' => $request->request->getString('had_country'),
                    'phone' => $request->request->getString('phone'),
                    'had_phone' => $request->request->getString('had_phone'),
                ]
                : ['name' => $view->name, 'country' => $view->country, 'had_name' => $view->name, 'had_country' => $view->country, 'phone' => $view->phone, 'had_phone' => $view->phone],
            'has_phone' => $view->phone !== null || $competition->registrationQuestions->asksForPhone(),
            'division_id' => $request->request->getString('division'),
            'countries' => CountryCode::choices($request->getLocale()),
            'csrf_id' => self::CSRF_TOKEN_ID,
        ], $refusal !== null ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
    }

    /**
     * @param array<string, string> $missing
     * @param-out array<string, string> $missing field => translation key: the same reason, at each field it is about
     *
     * @return null|string the translation key of why nothing changed, null when it did
     */
    private function act(string $action, GuestRegistrationView $view, Request $request, array &$missing): null|string
    {
        if ($action === 'again') {
            if ($view->participantId !== null) {
                return 'guest_registration.form.expired';
            }

            // The form once more, beginning with what they had asked for - this request stays until its time is over
            $this->memo->startAnew($request, $view->competitionId, new GuestRegistrationForm($view->name, '', $view->country ?? '', $view->roundIds, ownAnswers: $view->ownAnswers, teams: $view->teams));

            return null;
        }

        // A yes is to the payments the page told of - one noted since then is asked about first
        $payments = self::ids($request, 'paid');
        $ticked = self::ids($request, 'rounds');

        $page = $this->wholeTeamPages->ofLink($view, $request->attributes->getString('token'));

        try {
            $endings = $this->wholeTeamsGivenBack->read($request, $page, $action === 'rounds' ? array_values(array_diff(self::ids($request, 'had'), $ticked)) : []);
        } catch (WholeTeamRefused $refused) {
            return $refused->refusal->message();
        }

        $message = match ($action) {
            'confirm' => new ConfirmGuestRegistration($view->competitionId, $view->id),
            'rounds' => new ChangeGuestRegistration(
                competitionId: $view->competitionId,
                registrationId: $view->id,
                addRoundIds: $ticked,
                cancelRoundIds: $endings->cancelRoundIds,
                divisionId: $request->request->getString('division'),
                releasedPayments: $request->request->getBoolean('release_paid') ? $payments : [],
                mayEnd: $request->request->getBoolean('ends'),
                ownAnswers: RegistrationOwnAnswers::fromRequest($request),
                teams: RegistrationOwnAnswers::fromRequest($request, RegistrationAnswers::TEAMS_FIELD),
            ),
            'answers' => new ChangeGuestRegistrationAnswers(
                $view->competitionId,
                $view->id,
                RegistrationOwnAnswers::fromRequest($request),
                RegistrationOwnAnswers::fromRequest($request, MyRegistrationController::SHOWN_FIELD),
            ),
            'person' => new RenameGuestRegistration(
                competitionId: $view->competitionId,
                registrationId: $view->id,
                name: $request->request->getString('name'),
                country: $request->request->getString('country'),
                shownName: $request->request->getString('had_name'),
                shownCountry: $request->request->getString('had_country'),
                phone: $request->request->getString('phone'),
                shownPhone: $request->request->getString('had_phone'),
            ),
            'cancel', 'forget' => new CancelGuestRegistration($view->competitionId, $view->id, $payments),
            default => null,
        };

        if ($message === null || ($action === 'forget' && $view->participantId !== null)) {
            return 'guest_registration.form.expired';
        }

        try {
            $result = $this->messageBus->dispatch($message)->last(HandledStamp::class)?->getResult();
            $isHandedOver = $this->wholeTeamsGivenBack->handOver($page, $endings);
        } catch (WholeTeamRefused $refused) {
            return $refused->refusal->message();
        } catch (RoundRegistrationRefused $refused) {
            return 'round_registration.refusal.' . $refused->refusal->value;
        } catch (GuestRegistrationRefused $refused) {
            return 'guest_registration.refusal.' . $refused->refusal->value;
        } catch (RegistrationAnswersMissing $e) {
            $missing = $e->messages();

            return array_first($missing);
        } catch (RegistrationAnswersClosed) {
            return 'registration_answers.closed_meanwhile';
        } catch (GuestRegistrationNotFound) {
            // Cancelled in another tab meanwhile
            return $action === 'cancel' || $action === 'forget' ? null : throw new GuestRegistrationNotFound();
        } catch (HandlerFailedException $e) {
            $notOpen = $e->getPrevious();

            return $notOpen instanceof RegistrationNotOpen
                ? 'competition_registration.flash.not_open.' . $notOpen->availability->value
                : throw $e;
        }

        $cancelled = $action === 'cancel' || ($result instanceof RoundChoicePlan && $result->leavesNothing());

        // Confirming needs no message over the page - the page itself says what they have now
        if ($isHandedOver === false) {
            $this->addFlash('warning', $this->translator->trans('whole_team.end.stayed'));
        } elseif ($action !== 'confirm') {
            $this->addFlash('success', $this->translator->trans(match (true) {
                $action === 'forget' => 'guest_registration.flash.forgotten',
                $cancelled => 'guest_registration.flash.cancelled',
                default => 'guest_registration.flash.saved',
            }));
        }

        return null;
    }

    private function unnamed(string $state, int $status): Response
    {
        return $this->render('guest_registration/link.html.twig', ['state' => $state, 'view' => null], new Response(status: $status));
    }

    /**
     * @return list<string>
     */
    private static function ids(Request $request, string $field): array
    {
        return array_values(array_map(strtolower(...), array_filter($request->request->all($field), is_string(...))));
    }
}
