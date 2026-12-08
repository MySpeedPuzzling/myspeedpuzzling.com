<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum ContentReportReason: string
{
    case Offensive = 'offensive';
    case Harassment = 'harassment';
    case InappropriatePhoto = 'inappropriate_photo';
    case Spam = 'spam';
    case Impersonation = 'impersonation';
    // "Shows me without my consent" (docs/features/galleries.md §4.3) - somebody in a photo
    case Privacy = 'privacy';
    case Other = 'other';
}
