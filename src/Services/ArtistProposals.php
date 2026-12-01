<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;

/**
 * The artists of a change proposal (docs/features/artists/README.md "Suggest a change") - the one rule the web form,
 * the internal API and SubmitPuzzleChangeRequestHandler share for "what is proposed", so all three agree whether the
 * artists changed: a typed name an artist already has is that artist (found, nothing created), a new name stays a
 * name. And the way back when approving: an artist deleted since is its name again (ArtistResolver creates it then).
 */
readonly final class ArtistProposals
{
    public function __construct(
        private ArtistResolver $artistResolver,
        private ArtistRepository $artistRepository,
    ) {
    }

    /**
     * Nothing is created.
     *
     * @throws InvalidPuzzleValues Too many artists, a name too long, an id of no artist (merged or deleted meanwhile)
     */
    public function normalize(ArtistChoices $choices): ChangeRequestArtists
    {
        $this->artistResolver->assertResolvable($choices);

        $artists = [];

        foreach ($choices->choices as $choice) {
            $artist = $choice->artistId !== null
                ? $this->artistRepository->get($choice->artistId)
                : $this->artistResolver->findExisting((string) $choice->name);

            if ($artist === null) {
                $artists['name:' . ArtistName::key((string) $choice->name)] ??= ['id' => null, 'name' => (string) $choice->name];

                continue;
            }

            // A name and the id of the same artist count once
            $artists['id:' . strtolower($artist->id->toString())] ??= ['id' => strtolower($artist->id->toString()), 'name' => $artist->name];
        }

        return new ChangeRequestArtists(array_values($artists));
    }

    /**
     * The proposal's artists as the approval applies them - an artist gone since (deleted unused; a merged one was
     * repointed by ArtistMerger) is its name again, so the proposal never breaks.
     */
    public function choicesToApply(ChangeRequestArtists $artists): ArtistChoices
    {
        $values = [];

        foreach ($artists->artists as $artist) {
            if ($artist['id'] !== null) {
                try {
                    $this->artistRepository->get($artist['id']);
                    $values[] = $artist['id'];

                    continue;
                } catch (ArtistNotFound) {
                    // Falls through to the name
                }
            }

            $values[] = ArtistChoices::NEW_PREFIX . $artist['name'];
        }

        return ArtistChoices::fromSubmitted($values);
    }
}
