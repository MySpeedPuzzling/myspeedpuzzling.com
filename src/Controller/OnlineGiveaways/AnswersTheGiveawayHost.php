<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawaySignal;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The hosts' giveaway forms (docs/features/online-competitions/venue-parts.md §6): every POST answers 303 back to the
 * giveaways page at the giveaway it was about (a full-page form never answers 200), with a flash - a refusal says why
 * (`online_giveaways.refused.<reason>`), nothing was written. An expired form token changes nothing.
 * After a write the phones of the event are told (OnlineGiveawaySignal, data-free, after the commit). A giveaway or
 * winner of another event (a crafted form) is OnlineGiveawayNotFound, a NotFoundHttpException: it bubbles as the 404
 * (OnlineGiveawayPagesTest::testAnIdOfAnotherEventIsA404AndAccessIsCheckedBeforeAnyLookup).
 */
trait AnswersTheGiveawayHost
{
    private function giveawayFormIsFresh(Request $request, TranslatorInterface $translator): bool
    {
        if ($this->isCsrfTokenValid(OnlineGiveawaysController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            return true;
        }

        $this->addFlash('danger', $translator->trans('online_giveaways.flash.expired'));

        return false;
    }

    /**
     * Dispatches the host's message: true when written (the phones are told), false when refused (the flash says why)
     */
    private function dispatchForHost(object $message, string $competitionId, MessageBusInterface $messageBus, OnlineGiveawaySignal $signal, TranslatorInterface $translator, string $done): bool
    {
        try {
            $messageBus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineGiveawayRefused) {
                $this->addFlash('warning', $translator->trans('online_giveaways.refused.' . $previous->reason));

                return false;
            }

            throw $failed;
        }

        $signal->changed($competitionId);
        $this->addFlash('success', $translator->trans($done));

        return true;
    }

    private function backToGiveaways(string $competitionId, null|string $giveawayId = null): RedirectResponse
    {
        $url = $this->generateUrl('online_giveaways', ['competitionId' => $competitionId]);

        return new RedirectResponse($url . ($giveawayId !== null ? '#giveaway-' . $giveawayId : ''), Response::HTTP_SEE_OTHER);
    }
}
