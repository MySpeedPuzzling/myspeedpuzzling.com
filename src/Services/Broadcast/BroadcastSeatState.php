<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use SpeedPuzzling\Web\Results\BroadcastSeatContext;

/**
 * What a commentator seat's page reads (`online_broadcast_seat_state`, venue-parts.md §3 "As built: B" B3): the program
 * page's own public answer (ProgramState::of() - the same picture, wall and names a stream may carry, never the
 * director's forHosts()) and `me` = the seat: its video id, label, on air or not. `voices` leave out the seat's own id
 * (nobody hears themselves). Off air the program shows its calm frame and plays no voice - so does the seat.
 */
final readonly class BroadcastSeatState
{
    public function __construct(
        private ProgramState $programState,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function of(BroadcastSeatContext $context): array
    {
        $state = $this->programState->of($context->program);
        $video = $context->video();
        $voices = is_array($state['voices'] ?? null) ? $state['voices'] : [];
        $onAir = array_any(
            $this->programState->seatsOnAir($context->program),
            static fn ($seat): bool => $seat->id->equals($context->seat->id),
        );

        return [
            ...$state,
            'voices' => array_values(array_filter($voices, static fn (mixed $voice): bool => $voice !== $video)),
            'me' => [
                'video' => $video,
                'label' => $context->seat->label,
                'host' => $context->seat->host !== null,
                'onAir' => $onAir && ($state['live'] ?? false) === true,
            ],
        ];
    }

    /**
     * The voices a seat's key hears: the program's (the Stage's hosts on air, its guests standing, the seats on air) but
     * its own
     *
     * @return list<string>
     */
    public function voices(BroadcastSeatContext $context): array
    {
        $voices = $this->of($context)['voices'];

        return is_array($voices) ? array_values(array_filter($voices, 'is_string')) : [];
    }
}
