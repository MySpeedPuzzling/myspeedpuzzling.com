<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Query\GetHiddenUntilRounds;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\HiddenUntilCheck;
use SpeedPuzzling\Web\Results\HiddenUntilFormState;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\HiddenResultLimits;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Don't show this result yet" in the add form (docs/features/hidden-results.md §4). Like the other steps beside the
 * form, its inputs are plain `hidden_until[…]` fields next to the Symfony form, and nothing here touches the add
 * messages. Unlike them, it fails CLOSED: once the player asked to hide the result, anything wrong with the moment
 * (or a lookup that failed) refuses the submit (422, everything kept) - a result the player wanted hidden is never
 * shown by mistake.
 *
 * The kill switch `HIDDEN_RESULTS` (docs/features/feature_flags.md) removes the field: the form is exactly as before
 * and a posted `hidden_until` is not read (a page opened before the flip saves publicly).
 */
readonly final class AddFormHiddenUntil
{
    public function __construct(
        private GetHiddenUntilRounds $getHiddenUntilRounds,
        private HiddenResultRepository $hiddenResultRepository,
        private PuzzleRepository $puzzleRepository,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private HiddenUntilLabel $hiddenUntilLabel,
        private CompetitionRoundRepository $competitionRoundRepository,
        private RoundNames $roundNames,
        #[Autowire(param: 'hiddenResults')]
        private bool $enabled,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The player switched it on in the submitted form.
     */
    public function isRequested(Request $request): bool
    {
        return $this->enabled && $request->isMethod('POST') && ($this->submitted($request)['on'] ?? null) === '1';
    }

    /**
     * A page rendered before the kill switch went off asks to hide the result: refused (422, the form comes back
     * without the field), never saved publicly instead - the next submit is the player's informed public save.
     */
    public function isRequestedWhileSwitchedOff(Request $request): bool
    {
        return $this->enabled === false && $request->isMethod('POST') && ($this->submitted($request)['on'] ?? null) === '1';
    }

    /**
     * The field as it opens - null while switched off (the form renders without a byte of it).
     */
    public function forForm(Request $request, null|string $playerTimezone, null|string $error = null): null|HiddenUntilFormState
    {
        if ($this->enabled === false) {
            return null;
        }

        $submitted = $request->isMethod('POST') ? $this->submitted($request) : [];
        $mode = ($submitted['mode'] ?? null) === HiddenUntilFormState::MODE_ROUND ? HiddenUntilFormState::MODE_ROUND : HiddenUntilFormState::MODE_TIME;
        $typedZone = TimezoneIdentifier::normalize($submitted['timezone'] ?? null);
        $roundId = is_string($submitted['round'] ?? null) && $submitted['round'] !== '' ? $submitted['round'] : null;

        return new HiddenUntilFormState(
            on: ($submitted['on'] ?? null) === '1',
            mode: $mode,
            roundId: $roundId,
            at: is_string($submitted['at'] ?? null) ? $submitted['at'] : '',
            timezone: $typedZone ?? TimezoneIdentifier::normalize($playerTimezone) ?? '',
            error: $error,
            roundLabel: is_string($submitted['round_label'] ?? null) ? mb_substr($submitted['round_label'], 0, 200) : null,
        );
    }

    /**
     * Before anything is dispatched: the moment, the 20-row cap, a waiting first try of the same puzzle and the add's
     * own pace limit (a hidden result refused at its release for a typo would surprise its owner days later).
     *
     * @param null|string $puzzleId the chosen puzzle (null = a new puzzle of the form)
     * @param null|int $seconds the time typed (Speed puzzling)
     * @param null|int $newPuzzlePiecesCount the new puzzle's pieces
     */
    public function check(
        Request $request,
        string $playerId,
        null|string $puzzleId,
        bool $firstAttempt,
        null|int $seconds,
        null|int $newPuzzlePiecesCount,
        int $puzzlersCount,
    ): HiddenUntilCheck {
        $moment = $this->moment($request, $playerId);

        if ($moment->hiddenUntil === null) {
            return $moment;
        }

        try {
            $piecesCount = $puzzleId !== null ? $this->puzzleRepository->get($puzzleId)->piecesCount : $newPuzzlePiecesCount;
            $waiting = $this->hiddenResultRepository->trackedBy($playerId);

            if (count($waiting) >= HiddenResultLimits::MAX_PER_PLAYER) {
                return HiddenUntilCheck::refused(HiddenResultRefused::TOO_MANY);
            }

            if ($firstAttempt && $puzzleId !== null) {
                foreach ($waiting as $other) {
                    if ($other->puzzle->id->toString() === strtolower($puzzleId) && $other->readablePayload()?->firstAttempt === true) {
                        return HiddenUntilCheck::refused(HiddenResultRefused::FIRST_TRY_WAITING);
                    }
                }
            }

            if ($seconds !== null && $seconds > 0 && $piecesCount !== null) {
                $ppm = SolvingTime::fromHoursMinutesSeconds(0, 0, $seconds)->calculatePpm($piecesCount, $puzzlersCount);

                if ($ppm >= 100) {
                    return HiddenUntilCheck::refused('too_fast');
                }
            }

            return $moment;
        } catch (\Throwable $exception) {
            // Fails closed: the player asked to hide it - never shown by mistake
            $this->logger->warning('"Don\'t show this result yet" could not be checked - the submit is refused', [
                'exception' => $exception,
            ]);

            return HiddenUntilCheck::refused('could_not_check');
        }
    }

    /**
     * The moment the submitted `hidden_until[…]` names (also "Change time"): a round the player may pick now, or a set
     * time in a zone - inside the window. Never throws.
     */
    public function moment(Request $request, string $playerId): HiddenUntilCheck
    {
        try {
            $submitted = $this->submitted($request);
            $now = $this->clock->now();

            if (($submitted['mode'] ?? null) === HiddenUntilFormState::MODE_ROUND) {
                $roundId = $submitted['round'] ?? null;
                $round = is_string($roundId) && $roundId !== '' ? $this->getHiddenUntilRounds->pickable($playerId, $roundId, $now) : null;

                if ($round === null) {
                    return HiddenUntilCheck::refused(is_string($roundId) && $roundId !== '' ? InvalidHiddenUntil::ROUND_NOT_PICKABLE : InvalidHiddenUntil::NOTHING_CHOSEN);
                }

                return HiddenUntilCheck::ok(HiddenUntil::ofRound($round->roundId, $round->startsAt, $now));
            }

            $at = $submitted['at'] ?? null;

            if (!is_string($at) || trim($at) === '') {
                return HiddenUntilCheck::refused(InvalidHiddenUntil::NOTHING_CHOSEN);
            }

            $zone = $submitted['timezone'] ?? null;

            return HiddenUntilCheck::ok(HiddenUntil::fromLocal($at, is_string($zone) ? $zone : '', $now));
        } catch (InvalidHiddenUntil $refusal) {
            return HiddenUntilCheck::refused($refusal->reason);
        } catch (\Throwable $exception) {
            // Fails closed: the player asked to hide it - never shown by mistake
            $this->logger->warning('"Don\'t show this result yet" could not be checked - the submit is refused', [
                'exception' => $exception,
            ]);

            return HiddenUntilCheck::refused('could_not_check');
        }
    }

    /**
     * The words of the flash after a save: "Hidden until Sat 14 Dec, 10:00" in the zone it was chosen in, or "until
     * <event> – <round> starts" - the round's words read here, never taken from the request. A secret round puzzle
     * whose reveal comes later (or has no moment yet): "until the puzzle is revealed" (§8). Never throws.
     */
    public function savedMessage(HiddenUntil $hiddenUntil, null|PuzzleNotRevealedYet $pendingReveal = null): string
    {
        if ($pendingReveal !== null && HiddenUntil::waitsForReveal($hiddenUntil->releaseAt, $pendingReveal->revealsAt)) {
            return $pendingReveal->revealsAt === null
                ? $this->translator->trans('hidden_results.flash.saved_reveal_manual')
                : $this->translator->trans('hidden_results.flash.saved_reveal', [
                    '%moment%' => $this->hiddenUntilLabel->format($pendingReveal->revealsAt, $pendingReveal->timezone),
                ]);
        }

        if ($hiddenUntil->roundId !== null) {
            try {
                $round = $this->competitionRoundRepository->get($hiddenUntil->roundId);

                return $this->translator->trans('hidden_results.flash.saved_round', [
                    '%round%' => $round->competition->name . ' – ' . $this->roundNames->shown($round->name, $round->generatedName),
                ]);
            } catch (\Throwable $exception) {
                $this->logger->info('The round of a saved hidden result could not be named - the flash names the time', [
                    'exception' => $exception,
                ]);
            }
        }

        return $this->translator->trans('hidden_results.flash.saved', [
            '%moment%' => $this->hiddenUntilLabel->format($hiddenUntil->releaseAt, $hiddenUntil->timezone),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function submitted(Request $request): array
    {
        $value = $request->request->all()[HiddenUntilFormState::INPUT] ?? null;
        $submitted = [];

        foreach (is_array($value) ? $value : [] as $key => $item) {
            $submitted[(string) $key] = $item;
        }

        return $submitted;
    }
}
