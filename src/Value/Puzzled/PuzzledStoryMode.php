<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Puzzled;

/**
 * Who watches a Puzzled story (PuzzledStoryPage): the owner their own year (share buttons, the public page switch), an
 * admin's read-only `?as=` preview (card + chips, nothing to share or switch), or a visitor of the owner's opt-in
 * public page (the owner's card only, "See your own Puzzled 2026" - never the owner's controls).
 */
enum PuzzledStoryMode
{
    case Own;
    case AdminPreview;
    case PublicPage;
}
