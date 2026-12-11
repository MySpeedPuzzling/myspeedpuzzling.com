<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ChangeArtistOtherNames;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A moderator sets an artist's other names (docs/features/artists/other-names.md). A name another artist has - main
 * or other - is refused: the same person twice is a merge. Records an artist_other_names_changed decision.
 */
#[AsMessageHandler]
readonly final class ChangeArtistOtherNamesHandler
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private PlayerRepository $playerRepository,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistNotFound
     * @throws PlayerNotFound
     * @throws InvalidArtistChange
     */
    public function __invoke(ChangeArtistOtherNames $message): void
    {
        $artist = $this->artistRepository->get($message->artistId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        $typed = array_values(array_filter(
            array_map(ArtistName::clean(...), $message->otherNames),
            static fn (string $name): bool => ArtistName::key($name) !== '',
        ));

        foreach ($typed as $name) {
            if (mb_strlen($name) > Artist::MAX_NAME_LENGTH) {
                throw new InvalidArtistChange(sprintf('An artist\'s name can be at most %d characters long.', Artist::MAX_NAME_LENGTH));
            }
        }

        // The main name typed again and the same name twice are dropped silently - only too many is refused
        $distinctKeys = array_diff(array_unique(array_map(ArtistName::key(...), $typed)), [$artist->nameKey]);

        if (count($distinctKeys) > Artist::MAX_OTHER_NAMES) {
            throw new InvalidArtistChange(sprintf('An artist can have at most %d other names.', Artist::MAX_OTHER_NAMES));
        }

        $otherNames = ArtistName::cleanOthers($typed, $artist->name);

        foreach ($otherNames as $name) {
            $other = $this->artistRepository->findOtherHavingAnyNameKey([ArtistName::key($name)], $artist);

            if ($other !== null) {
                throw new InvalidArtistChange(sprintf('"%s" is the artist %s already - merge the two instead.', $name, $other->name));
            }
        }

        if ($otherNames === $artist->otherNames) {
            return;
        }

        $previous = $artist->otherNames;
        $artist->changeOtherNames($otherNames, $this->clock->now());

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::ArtistOtherNamesChanged,
            decidedBy: $moderator,
            details: [
                'artistId' => $artist->id->toString(),
                'name' => $artist->name,
                'previousOtherNames' => $previous,
                'otherNames' => $artist->otherNames,
            ],
        );
    }
}
