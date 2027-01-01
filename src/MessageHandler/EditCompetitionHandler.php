<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Services\WholeTeamRounds;
use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugTaken;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionSlug;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Message\EditCompetition;
use SpeedPuzzling\Web\Query\GetRoundsUsingOnlineTiming;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CompetitionSlugGenerator;
use SpeedPuzzling\Web\Services\EventDateShift;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditCompetitionHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private ImageOptimizer $imageOptimizer,
        private CompetitionSlugGenerator $slugGenerator,
        private GetRoundsUsingOnlineTiming $getRoundsUsingOnlineTiming,
        private EventDateShift $eventDateShift,
        private WholeTeamRounds $wholeTeamRounds,
    ) {
    }

    /**
     * @throws CompetitionSlugTaken
     * @throws InvalidCompetitionSlug
     * @throws OnlineTimingInUse a one-time event with a round using online timing changed to in person
     * @throws WholeTeamsRegistered a one-time event with a pair or team registered as a whole changed to online
     */
    public function __invoke(EditCompetition $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);

        // Online timing works only at an online event (docs/features/online-competitions/): a one-time event with a
        // round using it stays online. An edition is online by its series (EventIsOnline) - its own flag changes nothing
        if ($competition->series === null && $competition->isOnline && $message->isOnline === false) {
            $roundsUsingOnlineTiming = $this->getRoundsUsingOnlineTiming->ofCompetition($competition->id->toString());

            if ($roundsUsingOnlineTiming !== []) {
                throw new OnlineTimingInUse(OnlineTimingInUse::EVENT_IN_PERSON, $roundsUsingOnlineTiming);
            }
        }

        // A rename keeps the slug - only an explicitly chosen one changes it. Checked before the logo is stored
        $slug = $competition->slug;

        if ($message->slug !== null) {
            if (CompetitionSlugGenerator::isValid($message->slug) === false) {
                throw new InvalidCompetitionSlug($message->slug);
            }

            if ($this->slugGenerator->isTaken($message->slug, $competition->series?->id->toString(), $message->competitionId)) {
                throw new CompetitionSlugTaken($message->slug);
            }

            $slug = $message->slug;
        }

        if ($competition->series === null && $competition->isOnline === false && $message->isOnline) {
            $this->wholeTeamRounds->endAt([$competition]);
        }

        // "Use the series' logo instead": only the column - the stored-files clean-up decides about the file
        $logoPath = $message->removeLogo ? null : $competition->logo;
        if ($message->logo !== null) {
            $extension = $message->logo->guessExtension();
            $timestamp = $this->clock->now()->getTimestamp();
            $logoPath = "competitions/{$message->competitionId}-{$timestamp}.{$extension}";

            $this->imageOptimizer->optimize($message->logo->getPathname());

            $stream = fopen($message->logo->getPathname(), 'rb');
            $this->filesystem->writeStream($logoPath, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        // "Move the rounds too" (docs/features/competitions-management/README.md "Moving an event's date"): measured from
        // the first day as it is now and done before the edit - a round without a saved zone is read in the zone of the
        // country it had. Never once a round has begun (the form does not offer it then either)
        if ($message->moveRoundsWithDate) {
            $shift = $this->eventDateShift->shiftTo($competition, $message->dateFrom);

            if ($shift->days !== 0 && $this->eventDateShift->roundsCanMove($competition)) {
                $this->eventDateShift->moveRoundsAndRegistration($competition, $shift);
            }
        }

        $competition->edit(
            name: $message->name,
            slug: $slug,
            shortcut: $message->shortcut,
            logo: $logoPath,
            description: $message->description,
            link: $message->link,
            registrationLink: $message->registrationLink,
            resultsLink: $message->resultsLink,
            location: $message->location,
            locationCountryCode: $message->locationCountryCode,
            dateFrom: $message->dateFrom,
            dateTo: $message->dateTo,
            isOnline: $message->isOnline,
        );
        $competition->changeEligibility($message->eligibility);
        $competition->changeEventTypes($message->eventTypes);

        // Sync maintainers
        $competition->maintainers->clear();
        foreach ($message->maintainerIds as $maintainerId) {
            $maintainer = $this->playerRepository->get($maintainerId);
            $competition->maintainers->add($maintainer);
        }
    }
}
