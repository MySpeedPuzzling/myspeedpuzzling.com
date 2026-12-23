<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\Email\EmailDomainMailCheck;
use SpeedPuzzling\Web\Services\GuestRegistrationChecks;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\MistypedEmailDomain;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Register without an account" (docs/features/competitions-management/registration.md "Without an account"): the form that
 * mails the link. Signed in, the join page is theirs. What the page answers never depends on the address.
 */
final class GuestRegistrationController extends AbstractController
{
    /** Per event - a token of one event registers nowhere else */
    public const string CSRF_PREFIX = 'guest-registration-';

    private const string SENT_TO = 'guest_registration_sent_to';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetEventAttendance $getEventAttendance,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly GuestRegistrationChecks $checks,
        private readonly TurnstileVerifier $turnstile,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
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
        $sentTo = $request->hasPreviousSession() ? $request->getSession()->remove(self::SENT_TO) : null;

        if ($request->isMethod('GET') && is_string($sentTo)) {
            return $this->render('guest_registration/sent.html.twig', [
                'competition' => $competition,
                'competition_url' => $competitionUrl,
                'email' => $sentTo,
            ]);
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
        $email = trim($request->request->getString('email'));

        if ($request->isMethod('POST')) {
            // Bots fill every field they find - answered like everybody else, nothing sent
            $isBot = $request->request->getString(NewsletterSubscribeController::HONEYPOT_FIELD) !== '';
            $errors = match (true) {
                $isBot => [],
                $this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token')) === false => ['form' => 'guest_registration.form.expired'],
                default => $this->request($request, $competitionId, $email),
            };

            if ($isBot) {
                $this->logger->info('Guest registration refused: honeypot filled');
            }

            if ($errors === []) {
                $request->getSession()->set(self::SENT_TO, mb_substr($email, 0, 254));

                return $this->redirectToRoute('guest_registration', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('guest_registration/form.html.twig', [
            'competition' => $competition,
            'competition_url' => $competitionUrl,
            'registration' => $registration,
            'choice' => $registration->choice,
            'ticked' => $request->isMethod('POST') ? self::ids($request, 'rounds') : $registration->choice?->tickedFirst() ?? [],
            'division_id' => $request->request->getString('division'),
            'values' => [
                'name' => $request->request->getString('name'),
                'email' => $email,
                'country' => $request->request->getString('country'),
            ],
            'errors' => $errors,
            'error_parameters' => [
                '%suggestion%' => MistypedEmailDomain::suggestionFor($email) ?? '',
                '%domain%' => EmailDomainMailCheck::domainOf($email) ?? '',
            ],
            'countries' => CountryCode::choices($request->getLocale()),
            'turnstile_site_key' => $this->turnstile->isOn() ? $this->turnstile->siteKey() : null,
            'turnstile_action' => GuestRegistrationChecks::TURNSTILE_ACTION,
            'csrf_id' => self::CSRF_PREFIX . $competitionId,
        ], $errors !== [] ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
    }

    /**
     * @return array<string, string> field => translation key; empty = asked for
     */
    private function request(Request $request, string $competitionId, string $email): array
    {
        $name = $request->request->getString('name');
        $roundIds = self::ids($request, 'rounds');
        $problems = $this->checks->problems($request, $competitionId, $name, $email);

        if ($problems !== []) {
            return $problems;
        }

        try {
            $this->messageBus->dispatch(new RequestGuestRegistration(
                competitionId: $competitionId,
                name: $name,
                country: $request->request->getString('country'),
                email: $email,
                locale: $request->getLocale(),
                roundIds: $roundIds,
                divisionId: $request->request->getString('division'),
            ));
        } catch (RoundRegistrationRefused $refused) {
            return ['rounds' => 'round_registration.refusal.' . $refused->refusal->value];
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

    /**
     * @return list<string>
     */
    private static function ids(Request $request, string $field): array
    {
        return array_values(array_map(strtolower(...), array_filter($request->request->all($field), is_string(...))));
    }
}
