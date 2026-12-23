<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class ClaimVoucherFormData
{
    // Refuses an empty one too, with one sentence instead of two
    #[Assert\Length(min: 8, max: 32, minMessage: 'form_message.voucher_code')]
    public string $code = '';
}
