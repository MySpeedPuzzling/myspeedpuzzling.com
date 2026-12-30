<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\FormData\RegistrationFormData;
use SpeedPuzzling\Web\FormType\RegistrationFormType;
use SpeedPuzzling\Web\Message\RegisterUser;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Security\LoginFormAuthenticator;
use SpeedPuzzling\Web\Security\UserAccountProvider;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Registration (issue #147). The account and the player are created by one handler in one transaction; this
 * controller only logs the new user in and asks for the verification email.
 */
final class RegisterController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly Security $security,
        private readonly UserAccountProvider $userAccountProvider,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $registrationIpLimiter,
    ) {
    }

    #[Route(
        path: '/register',
        name: 'register',
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('my_profile');
        }

        $data = new RegistrationFormData();
        $form = $this->createForm(RegistrationFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $rateLimit = $this->registrationIpLimiter
                ->create($request->getClientIp() ?? 'unknown')
                ->consume();

            if ($rateLimit->isAccepted() === false) {
                $this->addFlash('warning', $this->translator->trans('auth.register.too_many_attempts'));

                return $this->redirectToRoute('register', ['method' => 'email', ...$this->whereTo($request)]);
            }

            try {
                $envelope = $this->messageBus->dispatch(
                    new RegisterUser(
                        email: $data->email,
                        plainPassword: $data->plainPassword,
                        locale: $request->getLocale(),
                        name: $data->name,
                        newsletter: $data->newsletter,
                        termsAccepted: $data->termsAccepted,
                        timezone: $data->timezone,
                        device: ClientDevice::fromRequest($request),
                    ),
                );
            } catch (HandlerFailedException $exception) {
                // The handler's checks are advisory - two registrations racing on the
                // same address get past both and one loses at the unique index. Same
                // situation for the user, so it deserves the same message rather than
                // a "something went wrong" and a Sentry alert for a benign race.
                $reason = $exception->getPrevious();

                if ($reason instanceof EmailAlreadyRegistered || $reason instanceof UniqueConstraintViolationException) {
                    // D8: the unique-email error is an accepted enumeration tradeoff.
                    // The copy points at signing in rather than only saying "taken" -
                    // the collision is usually the user's own older account, and a
                    // second one would leave their profile and times behind.
                    $form->get('email')->addError(
                        new FormError($this->translator->trans('auth.register.email_already_registered')),
                    );

                    return $this->render('register.html.twig', [
                        'form' => $form,
                        // The template swaps the plain error text for one with the
                        // "sign in" / "get a sign-in link" links
                        'email_taken' => true,
                    ]);
                }

                $this->logger->error('Native registration failed', [
                    'exception' => $exception,
                ]);

                $this->addFlash('danger', $this->translator->trans('auth.register.failed'));

                return $this->redirectToRoute('register', ['method' => 'email', ...$this->whereTo($request)]);
            }

            /** @var HandledStamp $handledStamp */
            $handledStamp = $envelope->last(HandledStamp::class);
            $userId = $handledStamp->getResult();
            assert(is_string($userId));

            // Straight into the session: the account was just created with a password
            // the visitor chose. The welcome screen asks for the code of the e-mail and
            // can be skipped; only an address that proves wrong has to be corrected
            // (docs/features/email-confirmation.md).
            //
            // The authenticator must be named: the `main` firewall carries several
            // (the login form, the social ones, the login link, remember-me), and
            // Security::login() refuses to guess between them.
            $this->security->login(
                $this->userAccountProvider->loadUserByIdentifier($userId),
                authenticatorName: LoginFormAuthenticator::class,
                firewallName: 'main',
                // Without the badge Security::login() skips the always-on remember-me
                // (the listener only acts on passports/badges it is given), so a fresh
                // sign-up was signed out as soon as the browser session ended
                badges: [new RememberMeBadge()],
            );

            $this->messageBus->dispatch(
                new SendEmailVerificationLink(
                    userId: $userId,
                    fallbackLocale: $request->getLocale(),
                ),
            );

            // The welcome screen offers it as a button and stays the landing
            return $this->redirectToRoute('registration_welcome', $this->whereTo($request));
        }

        return $this->render('register.html.twig', [
            'form' => $form,
            'email_taken' => false,
        ]);
    }

    /**
     * Where the visitor was heading when they signed up (docs/features/return-url.md): carried on whatever comes next -
     * the welcome screen, or this form again. Checked here and again there.
     *
     * @return array{return?: string}
     */
    private function whereTo(Request $request): array
    {
        $return = ReturnUrl::tryFrom($request->request->getString('return'));

        return $return !== null ? ['return' => $return->path] : [];
    }
}
