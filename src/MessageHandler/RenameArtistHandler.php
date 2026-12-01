<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RenameArtist;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\ArtistSlugRedirectRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\GenerateArtistSlug;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A moderator corrects an artist's name (docs/features/artists/README.md "Moderator tools"). The key follows the name;
 * a name another artist has already is refused - that is a merge. The slug follows too: the old one becomes a redirect
 * (never handed out again), an old slug of the same artist comes back to it. Records an artist_renamed decision.
 */
#[AsMessageHandler]
readonly final class RenameArtistHandler
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private ArtistSlugRedirectRepository $artistSlugRedirectRepository,
        private PlayerRepository $playerRepository,
        private GenerateArtistSlug $generateArtistSlug,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistNotFound
     * @throws PlayerNotFound
     * @throws InvalidArtistChange
     */
    public function __invoke(RenameArtist $message): void
    {
        $artist = $this->artistRepository->get($message->artistId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        $name = ArtistName::clean($message->name);
        $key = ArtistName::key($name);

        if ($name === '' || $key === '') {
            throw new InvalidArtistChange('The artist needs a name.');
        }

        if (mb_strlen($name) > Artist::MAX_NAME_LENGTH) {
            throw new InvalidArtistChange(sprintf('An artist\'s name can be at most %d characters long.', Artist::MAX_NAME_LENGTH));
        }

        if ($name === $artist->name) {
            return;
        }

        $other = $this->artistRepository->findByNameKey($key);

        if ($other !== null && $other->id->equals($artist->id) === false) {
            throw new InvalidArtistChange(sprintf('"%s" is another artist already - merge into it instead.', $other->name));
        }

        $oldName = $artist->name;
        $oldSlug = $artist->slug;
        $slug = $this->generateArtistSlug->fromName($name, for: $artist);

        if ($slug !== $oldSlug) {
            // An old slug of this artist comes back - it is no redirect any more
            $returning = $this->artistSlugRedirectRepository->find($slug);

            if ($returning !== null) {
                $this->artistSlugRedirectRepository->delete($returning);
            }

            $this->artistSlugRedirectRepository->save(new ArtistSlugRedirect($oldSlug, $artist, $this->clock->now()));
        }

        $artist->rename($name, $key, $slug, $this->clock->now());

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::ArtistRenamed,
            decidedBy: $moderator,
            details: [
                'artistId' => $artist->id->toString(),
                'previousName' => $oldName,
                'name' => $name,
                'previousSlug' => $oldSlug,
                'slug' => $slug,
            ],
        );
    }
}
