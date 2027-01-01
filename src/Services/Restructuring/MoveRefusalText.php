<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Restructuring;

use SpeedPuzzling\Web\Exceptions\EditionNotMovableIntoDraft;
use SpeedPuzzling\Web\Exceptions\EventRefusedBySeries;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\RejectedEventNotMovable;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Why an event cannot move into a series, in the organiser's words - the move page, "Add existing events" (which names
 * the event) and the creation wizard's Review say the same.
 */
readonly final class MoveRefusalText
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Null when the failure is no refusal of the move - the caller lets it bubble
     */
    public function of(Throwable $failure): null|string
    {
        $named = EventWizardRefusal::find($failure, EventRefusedBySeries::class);

        if ($named !== null) {
            return $this->translator->trans('restructure.add_events.refused', [
                '%event%' => $named->eventName,
                '%reason%' => $this->of($named->reason) ?? '',
            ]);
        }

        if (EventWizardRefusal::find($failure, EditionNotMovableIntoDraft::class) !== null) {
            return $this->translator->trans('restructure.move_edition.draft_target');
        }

        if (EventWizardRefusal::find($failure, RejectedEventNotMovable::class) !== null) {
            return $this->translator->trans('restructure.move_event.rejected');
        }

        $inUse = EventWizardRefusal::find($failure, OnlineTimingInUse::class) ?? EventWizardRefusal::find($failure, WholeTeamsRegistered::class);

        return $inUse !== null ? $this->translator->trans($inUse->translationKey(), $inUse->translationParameters()) : null;
    }
}
