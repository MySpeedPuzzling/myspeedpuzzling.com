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
    case Other = 'other';
}
