<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whether the organisers' button writes to somebody whose answers are missing (docs/features/competitions-management/registration.md
 * "Asking by e-mail")
 */
enum AnswerReminderState
{
    case Ask;
    case AskedRecently;
    // Asked often enough, no address of their own, or they want no such e-mail: the organisers never learn which
    case AskYourself;
}
