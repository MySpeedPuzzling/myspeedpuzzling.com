<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Message\SetNewPuzzleArtists;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Value\ArtistChoices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The new puzzle's artists in the add-result form (docs/features/artists/README.md "P3"). The form is the most
 * important one of the app, so - like the player's own fields (AddFormCustomFields) - everything here is beside it and
 * nothing here can stop it:
 *
 * - the picker posts plain `puzzle_artists[]` values, never a child of the Symfony form: nothing typed into it can make
 *   the form invalid, and a picker left empty posts nothing at all;
 * - the picker loads its options remotely (`artist_autocomplete`) - the add page reads nothing for it;
 * - the artists are saved after the result (and the new puzzle) is saved, as a step of its own that never throws: what
 *   can not be stored is left out and the player is told, anything else is logged;
 * - the kill switch `ARTISTS_IN_ADD_FORM` (docs/features/feature_flags.md) turns both off.
 *
 * Whose puzzle: only the one this submit created (the controller hands in its id, null for an existing puzzle), and
 * SetNewPuzzleArtistsHandler applies them only while it waits for approval, is this player's and has no artists yet.
 */
readonly final class AddFormArtists
{
    public const string INPUT = 'puzzle_artists';

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetArtists $getArtists,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(param: 'artistsInAddForm')]
        private bool $enabled,
    ) {
    }

    /**
     * The picker's artists, [{value, text}] in order - empty on a new form (no statement), what a refused submit held
     * otherwise; null while the switch is off (the picker is not rendered).
     *
     * @return null|list<array{value: string, text: string}>
     */
    public function forForm(Request $request): null|array
    {
        if ($this->enabled === false) {
            return null;
        }

        if ($request->isMethod('POST') === false) {
            return [];
        }

        try {
            $values = array_slice(ArtistChoices::fromSubmitted(self::submitted($request))->toSubmitted(), 0, Puzzle::MAX_ARTISTS);

            if ($values === []) {
                return [];
            }

            $names = $this->getArtists->namesByIds(array_values(array_filter(
                $values,
                static fn (string $value): bool => str_starts_with($value, ArtistChoices::NEW_PREFIX) === false,
            )));

            $selected = [];

            foreach ($values as $value) {
                if (str_starts_with($value, ArtistChoices::NEW_PREFIX)) {
                    $selected[] = ['value' => $value, 'text' => substr($value, strlen(ArtistChoices::NEW_PREFIX))];
                } elseif (isset($names[$value])) {
                    $selected[] = ['value' => $value, 'text' => $names[$value]];
                }
            }

            return $selected;
        } catch (\Throwable $exception) {
            $this->logger->warning('Artists of a refused add form could not be shown again - the picker is empty', [
                'exception' => $exception,
            ]);

            return [];
        }
    }

    /**
     * After the signed-in player's result is saved - also when the form was sent again and answered with the saved
     * result. $newPuzzleId = the puzzle this submit created, null when the result is of an existing puzzle (then
     * nothing happens, whatever the hidden picker still held). Never throws: the caller builds its answer before this
     * and only returns it after.
     */
    public function saveSubmitted(Request $request, null|string $newPuzzleId): void
    {
        if ($this->enabled === false || $newPuzzleId === null) {
            return;
        }

        try {
            $choices = ArtistChoices::fromSubmitted(self::submitted($request));

            if ($choices->isEmpty()) {
                return;
            }

            $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

            if ($playerId === null) {
                return;
            }

            // What the picker never sends (it caps names and the count) is left out here and named - the rest is saved
            $kept = [];
            $leftOut = [];

            foreach ($choices->choices as $choice) {
                $tooLong = $choice->name !== null && mb_strlen($choice->name) > Artist::MAX_NAME_LENGTH;

                if ($tooLong || count($kept) >= Puzzle::MAX_ARTISTS) {
                    $leftOut[] = $choice->name !== null ? mb_strimwidth($choice->name, 0, 60, '…') : null;

                    continue;
                }

                $kept[] = $choice->toSubmitted();
            }

            if ($kept !== []) {
                try {
                    $this->messageBus->dispatch(new SetNewPuzzleArtists($newPuzzleId, $playerId, $kept));
                } catch (InvalidPuzzleValues $refusal) {
                    // An artist picked in the form was merged away or removed since - nothing of the list was saved.
                    // Arrives unwrapped (UnwrapHttpExceptionMiddleware: an HTTP exception); the player's data, no issue
                    $this->logger->info('Artists of a new puzzle were refused', ['exception' => $refusal]);
                    $this->flash($request, $this->translator->trans('artists.add_form.not_saved'));

                    return;
                }
            }

            $named = array_values(array_filter($leftOut, static fn (null|string $name): bool => $name !== null));

            if ($named !== [] && count($named) === count($leftOut)) {
                $this->flash($request, $this->translator->trans('artists.add_form.some_not_saved', [
                    '%artists%' => implode(', ', $named),
                ]));
            } elseif ($leftOut !== []) {
                $this->flash($request, $this->translator->trans('artists.add_form.not_saved'));
            }
        } catch (\Throwable $exception) {
            try {
                $this->logger->warning('Artists of a new puzzle from the add form could not be saved', [
                    'puzzleId' => $newPuzzleId,
                    'exception' => $exception,
                ]);

                $this->flash($request, $this->translator->trans('artists.add_form.not_saved'));
            } catch (\Throwable) {
                // The result is saved - nothing about the puzzle's artists may get in its way
            }
        }
    }

    /**
     * The `puzzle_artists[]` values - read so that nothing sent there can throw: anything but a list of texts is
     * left out.
     *
     * @return list<string>
     */
    private static function submitted(Request $request): array
    {
        $submitted = $request->request->all()[self::INPUT] ?? null;

        if (is_array($submitted) === false) {
            return [];
        }

        return array_values(array_filter($submitted, static fn (mixed $value): bool => is_string($value) && mb_check_encoding($value, 'UTF-8')));
    }

    private function flash(Request $request, string $message): void
    {
        if ($request->hasSession() === false) {
            return;
        }

        $session = $request->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $message);
        }
    }
}
