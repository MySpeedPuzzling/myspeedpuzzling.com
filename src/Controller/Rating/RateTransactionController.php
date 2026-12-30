<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Rating;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\DuplicateTransactionRating;
use SpeedPuzzling\Web\Exceptions\TransactionRatingExpired;
use SpeedPuzzling\Web\Exceptions\TransactionRatingNotAllowed;
use SpeedPuzzling\Web\Message\RateTransaction;
use SpeedPuzzling\Web\Query\GetOfferedBoxes;
use SpeedPuzzling\Web\Query\GetTransactionRatings;
use SpeedPuzzling\Web\Repository\SoldSwappedItemRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class RateTransactionController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetTransactionRatings $getTransactionRatings,
        readonly private SoldSwappedItemRepository $soldSwappedItemRepository,
        readonly private TranslatorInterface $translator,
        readonly private ClockInterface $clock,
        readonly private GetOfferedBoxes $getOfferedBoxes,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/ohodnotit-transakci/{soldSwappedItemId}',
            'en' => '/en/rate-transaction/{soldSwappedItemId}',
            'es' => '/es/calificar-transaccion/{soldSwappedItemId}',
            'ja' => '/ja/rate-transaction/{soldSwappedItemId}',
            'fr' => '/fr/evaluer-transaction/{soldSwappedItemId}',
            'de' => '/de/transaktion-bewerten/{soldSwappedItemId}',
        ],
        name: 'rate_transaction',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $soldSwappedItemId): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $soldSwappedItem = $this->soldSwappedItemRepository->get($soldSwappedItemId);

        $isTurboFrameRequest = $request->headers->get('Turbo-Frame') === 'modal-frame';
        // Validated, not trusted: this value ends up in a Location header, and the
        // "cannot rate" branch below redirects on a plain GET - an unchecked value
        // would be a one-click open redirect for any signed-in visitor.
        $validatedReturn = ReturnUrl::tryFrom($request->query->getString('return'));
        $returnUrl = $validatedReturn === null ? '' : $validatedReturn->path;
        $fallbackRedirect = $this->redirectToRoute('sold_swapped_history', ['playerId' => $loggedPlayer->playerId]);

        if (!$this->getTransactionRatings->canRate($soldSwappedItemId, $loggedPlayer->playerId)) {
            // The window swallows a flash, and with the words sent they would be gone
            if ($isTurboFrameRequest || $request->isMethod('POST')) {
                return $this->refused($request, 'rating.cannot_rate');
            }

            $this->addFlash('warning', $this->translator->trans('rating.cannot_rate'));

            return $returnUrl !== '' ? $this->redirect($returnUrl) : $fallbackRedirect;
        }

        // Determine other party for display
        $isSeller = $soldSwappedItem->seller?->id->toString() === $loggedPlayer->playerId;
        $otherPlayer = $isSeller ? $soldSwappedItem->buyerPlayer : $soldSwappedItem->seller;

        $templateParams = [
            'sold_swapped_item' => $soldSwappedItem,
            'box' => $soldSwappedItem->boxName === null ? null : $this->getOfferedBoxes->ofSales([$soldSwappedItemId])[$soldSwappedItemId] ?? null,
            'puzzle_image_hidden' => $soldSwappedItem->puzzle->isImageHiddenAt($this->clock->now()),
            'other_player' => $otherPlayer,
            'is_seller' => $isSeller,
            'return_url' => $returnUrl,
        ];

        if ($request->isMethod('POST')) {
            $stars = $request->request->getInt('stars');
            $reviewText = trim($request->request->getString('review_text'));
            // The form round-trips the value, so it needs the same validation as
            // the query-string one - the POST body is no more trustworthy
            $postReturnUrl = ReturnUrl::tryFrom($request->request->getString('return'))?->path;

            if ($postReturnUrl !== null) {
                $returnUrl = $postReturnUrl;
            }

            if ($stars < 1 || $stars > 5) {
                $template = $isTurboFrameRequest
                    ? 'rating/_rate_transaction_modal.html.twig'
                    : 'rating/rate_transaction.html.twig';

                // 422: Turbo Drive discards a 200 answer to a full-page form submission
                return $this->render($template, ['stars_wrong' => true, 'review_text' => $reviewText, 'return_url' => $returnUrl] + $templateParams, new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            try {
                $this->messageBus->dispatch(new RateTransaction(
                    soldSwappedItemId: $soldSwappedItemId,
                    reviewerId: $loggedPlayer->playerId,
                    stars: $stars,
                    reviewText: $reviewText !== '' ? $reviewText : null,
                ));

                $this->addFlash('success', $this->translator->trans('rating.thank_you'));

                if ($isTurboFrameRequest) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    return $this->render('_refresh_in_place_stream.html.twig');
                }

                return $returnUrl !== '' ? $this->redirect($returnUrl) : $fallbackRedirect;
            } catch (HandlerFailedException $exception) {
                return $this->refused($request, match (true) {
                    $exception->getPrevious() instanceof DuplicateTransactionRating => 'rating.already_rated',
                    $exception->getPrevious() instanceof TransactionRatingExpired => 'rating.expired',
                    $exception->getPrevious() instanceof TransactionRatingNotAllowed => 'rating.not_allowed',
                    default => throw $exception,
                });
            }
        }

        // GET request
        if ($isTurboFrameRequest) {
            return $this->render('rating/_rate_transaction_modal.html.twig', $templateParams);
        }

        return $this->render('rating/rate_transaction.html.twig', $templateParams);
    }

    /**
     * Nothing is left to rate: why, in place of the form, and what was written as a text to take along
     */
    private function refused(Request $request, string $why): Response
    {
        return $this->render(
            $request->headers->get('Turbo-Frame') === 'modal-frame' ? 'rating/_rate_transaction_modal.html.twig' : 'rating/rate_transaction.html.twig',
            [
                'refused' => $why,
                'review_text' => trim($request->request->getString('review_text')),
            ],
            new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK),
        );
    }
}
