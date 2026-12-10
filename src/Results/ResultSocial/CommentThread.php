<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * The thread of one result for one viewer (GetResultComments::thread()): top-level comments oldest first, each with
 * its replies oldest first (one level). `earlier` = top-level comments before this window ("Show earlier comments").
 */
readonly final class CommentThread
{
    /**
     * @param list<ResultCommentView> $comments
     */
    public function __construct(
        public string $timeId,
        public array $comments,
        public int $earlier,
        // Every comment the viewer is shown (live ones, top level and replies) - the same number as the counts
        public int $count,
    ) {
    }

    public function firstId(): null|string
    {
        return $this->comments[0]->id ?? null;
    }
}
