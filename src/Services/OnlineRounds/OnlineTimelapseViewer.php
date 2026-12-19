<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineEntryMediaNotFound;
use SpeedPuzzling\Web\MessageHandler\PruneOnlineMediaHandler;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Results\OnlineTimelapseVideoView;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Who may watch a time-lapse video, and its short-lived links (docs/features/online-competitions/venue.md §5
 * "Watching"):
 * - the owner = the signed-in player of the entry's participant row, only when that row is proven theirs
 *   (CompetitionParticipant::isProvenToBeThePlayers() - a name merely picked is not), or whoever holds the personal link
 *   (the compete page, ApiTimelapseVideoController): watches, downloads, lets others watch it or not;
 * - anybody else: only what GetOnlineTimelapseVideos::watchableByOthers() returns - never a download.
 * Links are presigned per answer and live WATCH_LINK_SECONDS; every page or answer carrying one is `private, no-store`.
 * A watch link is a link to the file - whoever has it in that time can save it (said in the docs).
 */
readonly final class OnlineTimelapseViewer
{
    public const int WATCH_LINK_SECONDS = 900;

    public function __construct(
        private GetOnlineTimelapseVideos $getOnlineTimelapseVideos,
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private OnlineEntryMediaRepository $onlineEntryMediaRepository,
        private OnlineMediaStorage $onlineMediaStorage,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
    ) {
    }

    /**
     * The video when the viewer owns it (signed in, the participant row proven theirs) - else null
     */
    public function ownedBy(string $videoId, null|string $viewerPlayerId): null|OnlineTimelapseVideoView
    {
        if ($viewerPlayerId === null || $this->onlineTimelapseSettings->isOn() === false) {
            return null;
        }

        $video = $this->getOnlineTimelapseVideos->get($videoId);

        if ($video === null || $video->ownerPlayerId === null || strtolower($video->ownerPlayerId) !== strtolower($viewerPlayerId)) {
            return null;
        }

        try {
            $participant = $this->competitionParticipantRepository->get($video->participantId);
        } catch (CompetitionParticipantNotFound) {
            return null;
        }

        return $participant->isProvenToBeThePlayers() ? $video : null;
    }

    public function watchableByOthers(string $videoId, null|string $viewerPlayerId): null|OnlineTimelapseVideoView
    {
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return null;
        }

        return $this->getOnlineTimelapseVideos->watchableByOthers($videoId, $viewerPlayerId);
    }

    /**
     * A link that plays the video (null while it is not ready or its file is gone)
     */
    public function watchUrl(OnlineTimelapseVideoView $video): null|string
    {
        return $this->presign($video, null);
    }

    /**
     * The owner's download: the same file, answered as an attachment
     */
    public function downloadUrl(OnlineTimelapseVideoView $video): null|string
    {
        $name = (new AsciiSlugger())->slug($video->competitionName . ' ' . $video->roundName . ' time-lapse')->lower()->toString();

        return $this->presign($video, ($name === '' ? 'time-lapse' : $name) . '.mp4');
    }

    public static function retentionDays(): int
    {
        return PruneOnlineMediaHandler::TIMELAPSE_VIDEO_RETENTION_DAYS;
    }

    private function presign(OnlineTimelapseVideoView $video, null|string $downloadName): null|string
    {
        if ($video->isReady() === false) {
            return null;
        }

        try {
            $media = $this->onlineEntryMediaRepository->get($video->videoId);
        } catch (OnlineEntryMediaNotFound) {
            return null;
        }

        return $this->onlineMediaStorage->presignGet($media, self::WATCH_LINK_SECONDS, $downloadName);
    }
}
