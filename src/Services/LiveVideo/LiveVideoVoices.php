<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Value\LiveVideoScope;

/**
 * Who may be heard in a live video room now (docs/features/online-competitions/venue.md §2.2) - what a page subscribes
 * to and plays, nothing else (assets/online/realtimekit_session.js):
 * - the hall: every host (`h:*`) and whoever a host let speak (LiveVideoVoice);
 * - a studio: everybody in it (`*`) - only hosts, guests on air (keys only for a joined invitation, the participant
 *   deleted when the host thanks them) and hidden viewers who cannot publish are there.
 */
final readonly class LiveVideoVoices
{
    public const string EVERYBODY = '*';
    public const string EVERY_HOST = 'h:*';

    public function __construct(
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
    ) {
    }

    /**
     * @return list<string>
     */
    public function of(LiveVideoScope $scope): array
    {
        if ($scope->kind === LiveVideoScope::STUDIO) {
            return [self::EVERYBODY];
        }

        return [self::EVERY_HOST, ...$this->liveVideoVoiceRepository->voicesOf($scope->value)];
    }
}
