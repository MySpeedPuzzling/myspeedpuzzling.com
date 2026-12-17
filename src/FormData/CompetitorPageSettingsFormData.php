<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\CompetitorPageSettings;
use SpeedPuzzling\Web\Value\QrTagMode;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The "Competitor pages & QR codes" card of the competition toolkit hub (docs/features/competitions-management/toolkit/
 * B-qr-competitor-page.md §2).
 */
final class CompetitorPageSettingsFormData
{
    public null|QrTagMode $qrTagMode = null;

    public bool $competitorPages = false;

    // Neither does anything without the competitor pages: refused at the field instead of saved as nothing (the page
    // switches the pages on by itself, needed_switch_controller.js)
    #[Assert\Expression('not value or this.competitorPages', message: 'competitor_page.needs_pages')]
    public bool $liveResultsBeforePublishing = false;

    #[Assert\Expression('not value or this.competitorPages', message: 'competitor_page.needs_pages')]
    public bool $timeProposals = false;

    public static function fromSettings(CompetitorPageSettings $settings): self
    {
        $data = new self();
        $data->qrTagMode = $settings->qrTagMode;
        $data->competitorPages = $settings->competitorPages;
        // Saved alone before the rule above: without the pages it shows nothing (LiveResultsBeforePublishing), so it is off
        $data->liveResultsBeforePublishing = $settings->competitorPages && $settings->liveResultsBeforePublishing;
        $data->timeProposals = $settings->timeProposals;

        return $data;
    }

    public function toSettings(): CompetitorPageSettings
    {
        return new CompetitorPageSettings(
            competitorPages: $this->competitorPages,
            liveResultsBeforePublishing: $this->liveResultsBeforePublishing,
            timeProposals: $this->timeProposals,
            qrTagMode: $this->qrTagMode,
        );
    }
}
