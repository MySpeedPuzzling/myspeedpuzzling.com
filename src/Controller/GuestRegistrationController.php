<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\RegistrationQuestionForm;
use SpeedPuzzling\Web\Results\WholeTeamForm;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\Email\EmailDomainMailCheck;
use SpeedPuzzling\Web\Services\GuestRegistrationChecks;
use SpeedPuzzling\Web\Services\GuestRegistrationMemo;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GuestRegistrationForm;
use SpeedPuzzling\Web\Value\MistypedEmailDomain;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Register without an account" (docs/features/competitions-management/registration.md "Without an account"): the form that
 * mails the link, and "Check your e-mail" after it - until the person chooses otherwise (GuestRegistrationMemo). Signed in,
 * the join page is theirs. What the page answers never depends on the address.
 */
final class GuestRegistrationController extends AbstractController
{
    /** Per event - a token of one event registers nowhere else */
    public const string CSRF_PREFIX = 'guest-registration-';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetEventAttendance $getEventAttendance,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly GuestRegistrationChecks $checks,
        private readonly GuestRegistrationMemo $memo,
        private readonly TurnstileVerifier $turnstile,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly GetRegistrationQuestions $getRegistrationQuestions,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/registrace-bez-uctu/{competitionId}',
            'en' => '/en/register-without-account/{competitionId}',
            'es' => '/es/register-without-account/{competitionId}',
            'ja' => '/ja/register-without-account/{competitionId}',
            'fr' => '/fr/register-without-account/{competitionId}',
            'de' => '/de/register-without-account/{competitionId}',
        ],
        name: 'guest_registration',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
    )]
    public function __invoke(string $competitionId, Request $request): Response
    {
        if ($this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        if ($this->getUser() !== null) {
            return $this->redirectToRoute('join_competition', ['competitionId' => $competitionId]);
        }

        $competition = $this->getCompetitionEvents->byId($competitionId);
        $competitionUrl = $this->competitionDetailUrl->of($competitionId);
        $sent = $this->memo->sentForm($request, $competitionId);
        $action = $request->request->getString('action');

        if ($request->isMethod('POST') && ($action === 'other' || $action === 'again')) {
            if ($sent === null) {
                // Confirmed in another tab meanwhile, or a day later: nothing to send again and nothing typed to correct
                return $this->redirectToRoute('guest_registration', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
            }

            $refusal = $this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token'))
                ? null
                : 'guest_registration.form.expired';

            if ($refusal === null && $action === 'other') {
                $this->memo->startAnew($request, $competitionId, $sent->withoutEmail());
            } elseif ($refusal === null) {
                $refusal = $this->sendAgain($request, $competitionId, $sent);
            }

            return $refusal === null
                ? $this->redirectToRoute('guest_registration', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER)
                : $this->sentPage($competition, $competitionUrl, $sent, $refusal);
        }

        if ($request->isMethod('GET') && $sent !== null) {
            return $this->sentPage($competition, $competitionUrl, $sent);
        }

        $registration = $this->getEventAttendance->forEvent($competition, null, true)->registration;

        if (
            $registration === null
            || $registration->withoutAccount === false
            || $registration->isOpen() === false
            || $registration->choice?->offeredCount() === 0
        ) {
            // The card says why
            return $this->redirect($competitionUrl . '#registration', $request->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND);
        }

        $errors = [];
        $form = $request->isMethod('POST') ? GuestRegistrationForm::fromRequest($request) : $this->memo->takeStart($request, $competitionId);

        if ($request->isMethod('POST')) {
            // Bots fill every field they find - answered like everybody else, nothing sent
            $isBot = $request->request->getString(NewsletterSubscribeController::HONEYPOT_FIELD) !== '';
            $errors = match (true) {
                $isBot => [],
                $this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token')) === false => ['form' => 'guest_registration.form.expired'],
                default => $this->request($request, $competitionId, $form),
            };

            if ($isBot) {
                $this->logger->info('Guest registration refused: honeypot filled');
            }

            if ($errors === []) {
                $this->memo->rememberSent($request, $competitionId, $form, isAsked: $isBot === false);

                return $this->redirectToRoute('guest_registration', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
            }
        }

        $ticked = $form->roundIds ?? $registration->choice?->tickedFirst() ?? [];

        return self::keptNowhere($this->render('guest_registration/form.html.twig', [
            'competition' => $competition,
            'competition_url' => $competitionUrl,
            'registration' => $registration,
            'choice' => $registration->choice,
            'ticked' => $ticked,
            'own_questions' => RegistrationQuestionForm::ofRegistration(
                $this->getRegistrationQuestions->forSomebodyNew($competition),
                $form->ownAnswers ?? new RegistrationOwnAnswers(),
                $errors,
                $registration->choice?->listedIds() ?? [],
                $ticked,
                choosesRounds: $registration->choice !== null,
            ),
            'own_teams' => WholeTeamForm::of($registration->choice, $form->teams ?? new RegistrationOwnAnswers(), $errors, $ticked),
            'values' => $form ?? new GuestRegistrationForm(),
            'errors' => $errors,
            'error_parameters' => [
                '%suggestion%' => MistypedEmailDomain::suggestionFor($form->email ?? '') ?? '',
                '%domain%' => EmailDomainMailCheck::domainOf($form->email ?? '') ?? '',
            ],
            'countries' => CountryCode::choices($request->getLocale()),
            'turnstile_site_key' => $this->turnstile->isOn() ? $this->turnstile->siteKey() : null,
            'turnstile_action' => GuestRegistrationChecks::TURNSTILE_ACTION,
            'csrf_id' => self::CSRF_PREFIX . $competitionId,
        ], $errors !== [] ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null));
    }

    private function sentPage(CompetitionEvent $competition, string $competitionUrl, GuestRegistrationForm $sent, null|string $refusal = null): Response
    {
        return self::keptNowhere($this->render('guest_registration/sent.html.twig', [
            'competition' => $competition,
            'competition_url' => $competitionUrl,
            'email' => $sent->email,
            'refusal' => $refusal,
            'csrf_id' => self::CSRF_PREFIX . $competition->id,
        ], $refusal !== null ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null));
    }

    /** What somebody typed stays out of the service worker's pages, also on a shared computer */
    private static function keptNowhere(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * The same request once more, by the browser that sent it: it passed the bot check then, the limits count it again
     *
     * @return null|string translation key of why it was not asked for
     */
    private function sendAgain(Request $request, string $competitionId, GuestRegistrationForm $sent): null|string
    {
        if ($this->memo->isAsked($request, $competitionId)) {
            $refusal = $this->checks->refusal($request, $competitionId, botCheck: false)
                ?? array_first($this->dispatch($competitionId, $sent, $request->getLocale()));

            if ($refusal !== null) {
                return $refusal;
            }

            $this->memo->rememberSent($request, $competitionId, $sent, isAsked: true);
        }

        $this->addFlash('success', $this->translator->trans('guest_registration.flash.again'));

        return null;
    }

    /**
     * @return array<string, string> field => translation key; empty = asked for
     */
    private function request(Request $request, string $competitionId, GuestRegistrationForm $form): array
    {
        $mistakes = $this->checks->mistakes($competitionId, $form);

        if ($mistakes !== []) {
            return $mistakes;
        }

        $refusal = $this->checks->refusal($request, $competitionId);

        return $refusal !== null ? ['form' => $refusal] : $this->dispatch($competitionId, $form, $request->getLocale());
    }

    /**
     * @return array<string, string> field => translation key; empty = asked for
     */
    private function dispatch(string $competitionId, GuestRegistrationForm $form, string $locale): array
    {
        try {
            $this->messageBus->dispatch(new RequestGuestRegistration(
                competitionId: $competitionId,
                name: $form->name,
                country: $form->country,
                email: $form->email,
                locale: $locale,
                roundIds: $form->roundIds,
                divisionId: $form->divisionId,
                answers: $form->answers(),
            ));
        } catch (RoundRegistrationRefused $refused) {
            return [GuestRegistrationChecks::fieldOf($refused->refusal) => 'round_registration.refusal.' . $refused->refusal->value];
        } catch (RegistrationAnswersMissing $missing) {
            return $missing->messages();
        } catch (GuestRegistrationRefused $refused) {
            return ['form' => 'guest_registration.refusal.' . $refused->refusal->value];
        } catch (HandlerFailedException $e) {
            $notOpen = $e->getPrevious();

            return $notOpen instanceof RegistrationNotOpen
                ? ['form' => 'competition_registration.flash.not_open.' . $notOpen->availability->value]
                : throw $e;
        }

        return [];
    }
}
