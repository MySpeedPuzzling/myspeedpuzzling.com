<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Message\AttributeReferral;
use SpeedPuzzling\Web\Message\CreateAffiliatePayout;
use SpeedPuzzling\Web\Message\UpdateMembershipSubscription;
use SpeedPuzzling\Web\Repository\ReferralRepository;
use SpeedPuzzling\Web\Services\Referral\ReferralCookieToAccount;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReferralCookie;
use Stripe\StripeClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

#[NotInNativeApp]
final class StripeCheckoutSuccessController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private StripeClient $stripeClient,
        readonly private LoggerInterface $logger,
        readonly private ReferralCookieToAccount $referralCookieToAccount,
        readonly private ReferralRepository $referralRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/uspesny-nakup-clenstvi/{sessionId}',
            'en' => '/en/membership-checkout-success/{sessionId}',
            'es' => '/es/compra-membresia-exitosa/{sessionId}',
            'ja' => '/ja/メンバーシップ購入成功/{sessionId}',
            'fr' => '/fr/adhesion-paiement-reussi/{sessionId}',
            'de' => '/de/mitgliedschaft-kauf-erfolgreich/{sessionId}',
        ],
        name: 'stripe_checkout_success',
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $sessionId, Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $checkoutSession = $this->stripeClient->checkout->sessions->retrieve($sessionId);
        $subscriptionId = $checkoutSession->subscription;
        assert(is_string($subscriptionId));

        try {
            $this->messageBus->dispatch(
                new UpdateMembershipSubscription($subscriptionId),
            );

            $this->addFlash('success', $this->translator->trans('flashes.membership_subscribed_successfully'));
        } catch (HandlerFailedException $e) {
            $this->logger->error('Stripe membership update failed after retries', [
                'subscription_id' => $subscriptionId,
                'exception' => $e,
            ]);

            $this->addFlash('info', $this->translator->trans('flashes.membership_processing'));
        }

        // Whoever sent the player here (a typed code or a referral link, on the web or in the apps) gets their referral
        $this->referralCookieToAccount->copy($request, $player->playerId);
        $this->messageBus->dispatch(new AttributeReferral($player->playerId));

        if ($this->referralRepository->isSomebodysSupporter($player->playerId)) {
            // Create payout for the first payment — the webhook may have fired before
            // the referral was attributed, so we dispatch here too (handler is idempotent)
            /** @var null|string $invoiceId */
            $invoiceId = $checkoutSession->invoice;
            if (is_string($invoiceId)) {
                $this->messageBus->dispatch(
                    new CreateAffiliatePayout($subscriptionId, $invoiceId),
                );
            }
        }

        $response = new RedirectResponse($this->generateUrl('membership'));

        // Clear the tribute referral cookie
        if ($request->cookies->has(ReferralCookie::NAME)) {
            $response->headers->clearCookie(ReferralCookie::NAME, '/');
        }

        return $response;
    }
}
