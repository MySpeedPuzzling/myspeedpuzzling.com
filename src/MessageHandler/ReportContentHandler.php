<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ContentReport;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Exceptions\ReportedContentNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\EventCollectionEntryRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\EventCollection\ReportableEventPuzzle;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Report" on a profile, a result (or one of its photos), a marketplace listing, a gallery or an event photo
 * (docs/features/content-reports.md): stores the report with a
 * copy of what was reported and e-mails the moderation address, so somebody looks at it soon (Apple 1.2: the developer
 * acts on reports). A second report of the same thing by the same player while the first waits changes nothing.
 */
#[AsMessageHandler]
readonly final class ReportContentHandler
{
    // More than this in a day from one player is not somebody reporting what they saw
    public const int MAX_REPORTS_PER_DAY = 20;

    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultPhotoRepository $resultPhotoRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private ContentReportRepository $contentReportRepository,
        private ClockInterface $clock,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
        private GetGallery $getGallery,
        private GalleryReportProof $galleryReportProof,
        private GetEventPhotos $getEventPhotos,
        private GetResultComments $getResultComments,
        private GetReactableResult $getReactableResult,
        private ResultCommentRepository $resultCommentRepository,
        private GetPuzzleQa $getPuzzleQa,
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private ReportableEventPuzzle $reportableEventPuzzle,
        private EventCollectionEntryRepository $eventCollectionEntryRepository,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws ReportedContentNotFound
     */
    public function __invoke(ReportContent $message): void
    {
        $reporter = $this->playerRepository->get($message->reporterId);
        [$reportedPlayer, $snapshot, $photoPath] = $this->subject($message->subjectType, $message->subjectId, $reporter, $message->photoPosition, $message->galleryProof);

        if ($this->contentReportRepository->hasPendingFrom($message->reporterId, $message->subjectType, $message->subjectId)) {
            return;
        }

        $now = $this->clock->now();

        if ($this->contentReportRepository->countFromSince($message->reporterId, $now->modify('-1 day')) >= self::MAX_REPORTS_PER_DAY) {
            $this->logger->info('Content report over the daily limit ignored', [
                'reporter_id' => $message->reporterId,
                'subject_type' => $message->subjectType->value,
                'subject_id' => $message->subjectId,
            ]);

            return;
        }

        $details = $message->details !== null ? trim($message->details) : null;

        $report = new ContentReport(
            id: Uuid::uuid7(),
            subjectType: $message->subjectType,
            subjectId: $message->subjectId,
            reportedPlayer: $reportedPlayer,
            reporter: $reporter,
            reason: $message->reason,
            details: $details !== '' ? $details : null,
            contentSnapshot: $snapshot,
            status: ReportStatus::Pending,
            reportedAt: $now,
            photoPath: $photoPath,
        );

        $this->contentReportRepository->save($report);

        $email = (new TemplatedEmail())
            ->to(SupportContact::EMAIL)
            ->subject(sprintf('MySpeedPuzzling report: %s (%s)', $message->subjectType->value, $message->reason->value))
            ->htmlTemplate('emails/content_report.html.twig')
            ->context([
                'type' => $message->subjectType->value,
                'reason' => $message->reason->value,
                'details' => $report->details,
                'snapshot' => $snapshot,
                'reporterName' => $reporter->name,
                'reporterCode' => $reporter->code,
                'reportedName' => $reportedPlayer !== null ? PlayerDisplayName::of($reportedPlayer->name, $reportedPlayer->code) : null,
                'adminUrl' => $this->urlGenerator->generate('admin_moderation_dashboard', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }

    /**
     * @return array{null|Player, string, null|string} the reported player, the copy of what was reported, the reported photo
     * @throws ReportedContentNotFound
     */
    private function subject(ReportedContentType $type, string $subjectId, Player $reporter, null|int $photoPosition, null|string $galleryProof): array
    {
        try {
            return match ($type) {
                ReportedContentType::Player => [...$this->player($subjectId, $reporter), null],
                ReportedContentType::Result => $this->result($subjectId, $reporter, $photoPosition),
                ReportedContentType::Listing => [...$this->listing($subjectId, $reporter), null],
                ReportedContentType::Gallery => [...$this->gallery($subjectId, $reporter, $galleryProof), null],
                ReportedContentType::EventPhoto => $this->eventPhoto($subjectId, $reporter),
                ReportedContentType::ResultComment => [...$this->resultComment($subjectId, $reporter), null],
                ReportedContentType::PuzzleQaEntry => [...$this->puzzleQaEntry($subjectId, $reporter), null],
                ReportedContentType::EventPuzzle => [...$this->eventPuzzle($subjectId, $reporter), null],
                // Reported on the compete page only (ReportOnlineMessageHandler)
                ReportedContentType::OnlineMessage => throw new ReportedContentNotFound(),
            };
        } catch (PlayerNotFound | PuzzleSolvingTimeNotFound | SellSwapListItemNotFound) {
            throw new ReportedContentNotFound();
        }
    }

    /**
     * @return array{Player, string}
     * @throws PlayerNotFound
     */
    private function player(string $playerId, Player $reporter): array
    {
        $player = $this->playerRepository->get($playerId);

        if ($player->id->equals($reporter->id)) {
            throw new ReportedContentNotFound();
        }

        return [$player, self::lines([
            'Player' => self::playerLabel($player),
            'Country / city' => trim(($player->country ?? '') . ' ' . ($player->city ?? '')),
            'Bio' => $player->bio,
            'Avatar' => $player->avatar,
            'Facebook' => $player->facebook,
            'Instagram' => $player->instagram,
            'Twitch' => $player->twitch,
        ])];
    }

    /**
     * A result's photo is named by its place among the result's photos as the reporter saw them (the cover first) and
     * kept as its stored path: the moderators see which one even after the player rearranged them
     * (docs/features/result-photos.md §5). A place no photo holds any more reports the result.
     *
     * @return array{null|Player, string, null|string}
     * @throws PuzzleSolvingTimeNotFound
     */
    private function result(string $timeId, Player $reporter, null|int $photoPosition): array
    {
        $time = $this->puzzleSolvingTimeRepository->get($timeId);

        if ($time->canBeModifiedBy($reporter) || $time->player?->id->equals($reporter->id) === true) {
            throw new ReportedContentNotFound();
        }

        $photos = [];

        if ($time->finishedPuzzlePhoto !== null) {
            $photos[] = $time->finishedPuzzlePhoto;

            foreach ($this->resultPhotoRepository->ofSolvingTime($time) as $photo) {
                $photos[] = $photo->path;
            }
        }

        $photoPath = $photoPosition !== null ? ($photos[$photoPosition - 1] ?? null) : null;

        return [$time->player, self::lines([
            'Result of' => $time->player !== null ? self::playerLabel($time->player) : '(imported event result)',
            'Puzzle' => sprintf('%s (%d pieces)', $time->puzzle->name, $time->puzzle->piecesCount),
            'Time (seconds)' => $time->secondsToSolve !== null ? (string) $time->secondsToSolve : null,
            'Comment' => $time->comment,
            'Reported photo' => $photoPosition === null ? null : ($photoPath !== null
                ? sprintf('#%d of %d: %s', $photoPosition, count($photos), $photoPath)
                : sprintf('#%d (no longer on the result)', $photoPosition)),
            'Photos' => $photos !== [] ? implode(', ', $photos) : null,
        ]), $photoPath];
    }

    /**
     * @return array{Player, string}
     * @throws SellSwapListItemNotFound
     */
    private function listing(string $itemId, Player $reporter): array
    {
        $item = $this->sellSwapListItemRepository->get($itemId);

        if ($item->player->id->equals($reporter->id)) {
            throw new ReportedContentNotFound();
        }

        return [$item->player, self::lines([
            'Seller' => self::playerLabel($item->player),
            'Box' => $item->boxName,
            'Puzzle' => $item->boxName !== null ? null : sprintf('%s (%d pieces)', $item->puzzle->name, $item->puzzle->piecesCount),
            'Listing' => sprintf('%s, %s, price %s', $item->listingType->value, $item->condition->value, $item->price ?? '-'),
            'Comment' => $item->comment,
        ])];
    }

    /**
     * A gallery's words (docs/features/galleries.md §4.3): the reporter must be able to see it (GalleryAccess::mayReport()
     * - a link only with the proof of its current token, chosen / profile by the matrix, never blocked either way, never
     * hidden, never their own), else it is not found - the same answer as an unknown id. The copy holds its words and
     * owner, never its token.
     *
     * @return array{Player, string}
     * @throws PlayerNotFound
     */
    private function gallery(string $galleryId, Player $reporter, null|string $proof): array
    {
        $gallery = $this->getGallery->byIdFor($galleryId, $reporter->id->toString());

        if ($gallery === null) {
            throw new ReportedContentNotFound();
        }

        $proofValid = $proof !== null && $this->galleryReportProof->isValid($proof, $gallery->galleryId, $gallery->shareToken);

        if (GalleryAccess::mayReport($gallery, $proofValid) === false) {
            throw new ReportedContentNotFound();
        }

        $owner = $this->playerRepository->get($gallery->ownerId);

        return [$owner, self::lines([
            'Gallery of' => self::playerLabel($owner),
            'Gallery' => sprintf('%s (%s, %s)', $gallery->galleryId, $gallery->source->value, $gallery->visibility->value),
            'Title' => $gallery->title,
            'Description' => $gallery->description,
        ])];
    }

    /**
     * A photo uploaded to an event (docs/features/galleries.md §4.3): the reporter must see it as the event's Photos page
     * shows it to them (GetEventPhotos::seenBy() - a publicly visible event, not hidden, not held for a reveal, not their
     * own, no block either way with its uploader), else it is not found. The copy names the event and the kind; the
     * reported player is the Community uploader (nobody for an Official photo - it is the event's). The path is kept,
     * so the moderators see the photo even after its uploader deleted it (the row stays while the report waits).
     *
     * @return array{null|Player, string, string}
     * @throws PlayerNotFound
     */
    private function eventPhoto(string $photoId, Player $reporter): array
    {
        $photo = $this->getEventPhotos->seenBy($photoId, $reporter->id->toString());

        if ($photo === null) {
            throw new ReportedContentNotFound();
        }

        $uploader = $photo->uploaderId !== null ? $this->playerRepository->get($photo->uploaderId) : null;

        return [$uploader, self::lines([
            'Event photo' => sprintf('%s (%s)', $photo->photoId, $photo->kind->value),
            'Event' => sprintf('%s (%s)', $photo->competitionName, $photo->competitionId),
            'Uploaded by' => $uploader !== null ? self::playerLabel($uploader) : '(Official - the event\'s team)',
            'Photo' => $photo->path,
        ]), $photo->path];
    }

    /**
     * A comment on a result (docs/features/home-feed/phase-4-comments.md): only one the reporter is shown on a result
     * they can open, never their own - else not found. The copy keeps the text (and the parent's for a reply), the
     * result and the puzzle; the reported player is the author, found by the comment id.
     *
     * @return array{Player, string}
     * @throws PlayerNotFound
     */
    private function resultComment(string $commentId, Player $reporter): array
    {
        $shown = $this->getResultComments->shownTo($commentId, $reporter->id->toString());

        if (
            $shown === null
            || strtolower($shown['author_id']) === $reporter->id->toString()
            || $this->getReactableResult->forViewer([$shown['time_id']], $reporter->id->toString()) === []
        ) {
            throw new ReportedContentNotFound();
        }

        $comment = $this->resultCommentRepository->get($shown['id']);

        return [$comment->player, self::lines([
            'Comment by' => self::playerLabel($comment->player),
            'Comment' => $comment->content,
            'In reply to' => $comment->parent?->content,
            'On the result of' => $comment->solvingTime->player !== null ? self::playerLabel($comment->solvingTime->player) : null,
            'Result' => $comment->solvingTime->id->toString(),
            'Puzzle' => sprintf('%s (%d pieces)', $comment->solvingTime->puzzle->name, $comment->solvingTime->puzzle->piecesCount),
        ])];
    }

    /**
     * A question, answer or tip (docs/features/home-feed/phase-5-puzzle-qa.md): only one the reporter is shown, never
     * their own. The copy keeps its kind, text, the question's text for an answer and the puzzle; the reported player is
     * the author, found by the entry id (null for a deleted account's tombstone).
     *
     * @return array{null|Player, string}
     */
    private function puzzleQaEntry(string $entryId, Player $reporter): array
    {
        if ($this->getPuzzleQa->isReportableBy($entryId, $reporter->id->toString()) === false) {
            throw new ReportedContentNotFound();
        }

        $entry = $this->puzzleQaEntryRepository->get($entryId);

        return [$entry->player, self::lines([
            ucfirst($entry->kind->value) . ' by' => $entry->player !== null ? self::playerLabel($entry->player) : null,
            ucfirst($entry->kind->value) => $entry->content,
            'Question' => $entry->question?->content,
            'Entry' => $entry->id->toString(),
            'Puzzle' => sprintf('%s (%d pieces, %s)', $entry->puzzle->name, $entry->puzzle->piecesCount, $entry->puzzle->id->toString()),
        ])];
    }

    /**
     * A puzzle somebody added to an event's collection (docs/features/collections/event-collections.md): only one the
     * reporter is shown, never their own. The reported player is who added it, also when the reporter saw them masked.
     *
     * @return array{Player, string}
     */
    private function eventPuzzle(string $entryId, Player $reporter): array
    {
        if ($this->reportableEventPuzzle->isReportableBy($entryId, $reporter->id->toString()) === false) {
            throw new ReportedContentNotFound();
        }

        $entry = $this->eventCollectionEntryRepository->get($entryId);
        $collection = $entry->collection;

        return [$entry->player, self::lines([
            'Added by' => self::playerLabel($entry->player),
            'Puzzle' => sprintf('%s (%d pieces, %s)', $entry->puzzle->name, $entry->puzzle->piecesCount, $entry->puzzle->id->toString()),
            'Event' => $collection->competition !== null ? sprintf('%s (%s)', $collection->competition->name, $collection->competition->id->toString()) : null,
            'Series' => $collection->series !== null ? sprintf('%s (%s)', $collection->series->name, $collection->series->id->toString()) : null,
            'List' => $this->urlGenerator->generate('event_collection', ['collectionId' => $collection->id->toString()], UrlGeneratorInterface::ABSOLUTE_URL),
        ])];
    }

    private static function playerLabel(Player $player): string
    {
        return sprintf('%s (#%s, %s)', $player->name ?? '-', $player->code, $player->id->toString());
    }

    /**
     * @param array<string, null|string> $lines
     */
    private static function lines(array $lines): string
    {
        $text = [];

        foreach ($lines as $label => $value) {
            if ($value !== null && trim($value) !== '') {
                $text[] = $label . ': ' . $value;
            }
        }

        return implode("\n", $text);
    }
}
