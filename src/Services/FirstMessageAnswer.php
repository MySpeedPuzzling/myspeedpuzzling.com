<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Results\MessageRecipient;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\RefusedFirstMessage;
use SpeedPuzzling\Web\Services\Messaging\OffersInChats;
use SpeedPuzzling\Web\Value\ChatOffer;
use SpeedPuzzling\Web\Value\FirstMessageRefusal;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * "New message" as a window and as a page: the form, also with the words that can be sent again, or the reason why not
 * without it, above the words as a text to take along. It is always in the answer itself - a flash is not drawn in the window and would come up later, on
 * another page.
 */
readonly final class FirstMessageAnswer
{
    public function __construct(
        private Environment $twig,
        private OffersInChats $offersInChats,
    ) {
    }

    public function form(
        Request $request,
        MessageRecipient $recipient,
        null|RefusedFirstMessage $refused = null,
        null|SellSwapListItem $offer = null,
        null|PuzzleOverview $puzzle = null,
        null|string $prefill = null,
    ): Response {
        $inWindow = $this->isWindow($request);

        $template = match (true) {
            $refused !== null && $refused->reason->canBeSentAgain() === false => $inWindow ? 'first_message_refused_modal' : 'first_message_refused',
            $inWindow === false => 'start_conversation',
            $offer !== null => 'start_marketplace_conversation_modal',
            default => 'start_conversation_modal',
        };

        return $this->render($template, $request, [
            'recipient' => $recipient,
            'sell_swap_list_item' => $offer,
            'puzzle' => $puzzle,
            'offered_box' => $offer === null ? null : $this->offersInChats->boxesAmong([new ChatOffer($offer->id->toString(), null, $offer->boxName)])[0] ?? null,
            'prefill_message' => $prefill,
            'refused' => $refused,
        ]);
    }

    /**
     * Nobody is left to write to. Neither who nor what it was about: an offer hidden now answers as one that never was
     */
    public function gone(Request $request, FirstMessageRefusal $reason): Response
    {
        return $this->render($this->isWindow($request) ? 'first_message_refused_modal' : 'first_message_refused', $request, [
            'refused' => new RefusedFirstMessage($reason),
        ]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function render(string $template, Request $request, array $parameters): Response
    {
        return new Response(
            $this->twig->render('messaging/' . $template . '.html.twig', $parameters),
            // A page that answers a form with 200 is thrown away by Turbo, the window's frame is not
            $request->isMethod('POST') && $this->isWindow($request) === false ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
        );
    }

    private function isWindow(Request $request): bool
    {
        return $request->headers->get('Turbo-Frame') === 'modal-frame';
    }
}
