<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Query\GetMarketplaceEvents;
use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Ask to bring it" (`?event=`, docs/features/marketplace/11-events.md): "Could you bring … to … (date)?" in the buyer's
 * language, for the field of a new message or of the conversation about the offer - the buyer can still edit it.
 */
readonly final class AskToBringMessage
{
    public function __construct(
        private GetMarketplaceEvents $getMarketplaceEvents,
        private EventDateFormatter $eventDateFormatter,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Only when the event is a marketplace event the listing's seller is going to, otherwise nothing.
     */
    public function write(Request $request, PlayerProfile $buyer, SellSwapListItem $offer): null|string
    {
        $eventId = $this->eventId($request);
        $sellerId = $offer->player->id->toString();

        if ($eventId === null || $sellerId === $buyer->playerId) {
            return null;
        }

        foreach ($this->getMarketplaceEvents->forPlayer($sellerId) as $event) {
            if ($event->competitionId !== strtolower($eventId)) {
                continue;
            }

            $locale = $buyer->locale ?? $request->getLocale();

            return $this->translator->trans('marketplace_events.chat.prefill', [
                '%puzzle%' => $offer->boxName ?? $offer->puzzle->name,
                '%event%' => $event->reference->displayName(),
                '%date%' => $this->eventDateFormatter->format($event->dateFrom, $event->dateTo, $locale),
            ], locale: $locale);
        }

        return null;
    }

    public function eventId(Request $request): null|string
    {
        $eventId = $request->query->all()['event'] ?? null;

        return is_string($eventId) && $eventId !== '' ? $eventId : null;
    }
}
