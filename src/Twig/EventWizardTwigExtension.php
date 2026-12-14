<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardResume;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The event creation wizard in templates (W2, docs/features/competitions-management/toolkit/W-creation-wizard-research.md):
 * - `event_wizard_resumable(isDraft, isEdition, roundsCount)` - "Continue setting up" from data the page has (no statement);
 * - `event_wizard_resumable_event(competitionId)` - the same by id (one statement, only for whoever edits it);
 * - `manages_series()` - whether the viewer may add dates to a series ("Move to a series" is offered only then).
 */
final class EventWizardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private EventWizardResume $resume,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('event_wizard_resumable', $this->resume->offered(...)),
            new TwigFunction('event_wizard_resumable_event', $this->resume->offeredFor(...)),
            new TwigFunction('event_wizard_resumable_series', $this->resume->seriesOffered(...)),
            new TwigFunction('event_wizard_resumable_series_id', $this->resume->seriesOfferedFor(...)),
            new TwigFunction('manages_series', $this->managesSeries(...)),
        ];
    }

    /**
     * An admin moves an event into any series
     */
    private function managesSeries(): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $profile !== null
            && ($profile->isAdmin || $this->getCompetitionPermissions->forPlayer($profile->playerId)->editableSeriesIds() !== []);
    }
}
