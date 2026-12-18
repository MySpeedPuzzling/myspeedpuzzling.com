<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The venue's time-lapse (docs/features/online-competitions/venue.md §5, docs/features/feature_flags.md
 * "ONLINE_TIMELAPSE"): `ONLINE_TIMELAPSE`, off by default until its videos are rendered (part G, pull request 2) and the
 * venue's own bucket is configured. The one place that decides it: on = the switch on **and** the own bucket configured
 * in full (OnlineMediaStores::hasDedicated()) - chunks never go to the site's bucket. Off: the state offers no switch and takes no pictures
 * (`participant.timelapseOffered` / `participant.timelapse` false), the page has no "Make my time-lapse" panel or texts,
 * the switch's API is a 404 and every `timelapse_chunk` is refused (`timelapse_off`). A consent saved while it was on
 * stays on the row and counts again only when it is on.
 */
final readonly class OnlineTimelapseSettings
{
    public function __construct(
        #[Autowire(env: 'bool:ONLINE_TIMELAPSE')]
        private bool $switchedOn,
        private OnlineMediaStores $onlineMediaStores,
    ) {
    }

    public function isOn(): bool
    {
        return $this->switchedOn && $this->onlineMediaStores->hasDedicated();
    }
}
