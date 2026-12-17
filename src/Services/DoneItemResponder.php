<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * The owner's page of a To do or Ordered list after a puzzle of it was finished: its card leaves the list, the count
 * and the "Done" section follow, one toast.
 */
readonly final class DoneItemResponder
{
    public function __construct(
        private GetCollectionItems $getCollectionItems,
        private Environment $twig,
    ) {
    }

    public function finished(Collection $list, string $puzzleId, string $message, null|string $openUrl = null): Response
    {
        return $this->answer($list, $puzzleId, $message, $openUrl, onlySection: false);
    }

    /**
     * A finished puzzle was taken off the list for good: only the section changes, and stays unfolded.
     */
    public function removedFromDone(Collection $list, string $puzzleId, string $message): Response
    {
        return $this->answer($list, $puzzleId, $message, openUrl: null, onlySection: true);
    }

    private function answer(Collection $list, string $puzzleId, string $message, null|string $openUrl, bool $onlySection): Response
    {
        return new Response($this->twig->render('collections/_done_stream.html.twig', [
            'collection_id' => $list->id->toString(),
            'type' => $list->type,
            'puzzle_id' => $puzzleId,
            'open_count' => $onlySection ? null : $this->getCollectionItems->countByCollectionAndPlayer($list->id->toString(), $list->player->id->toString()),
            'message' => $message,
            'open_url' => $openUrl,
            'only_section' => $onlySection,
        ]), headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE]);
    }
}
