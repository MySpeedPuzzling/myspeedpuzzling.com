<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Validator\EmailDomainAcceptsMail;
use SpeedPuzzling\Web\Validator\NotMistypedEmailDomain;
use Symfony\Component\Validator\Constraints as Assert;

final class ChangeEmailFormData
{
    #[Assert\NotBlank(message: 'auth.email_required')]
    #[Assert\Email(message: 'auth.email_invalid')]
    #[Assert\Length(max: 180)]
    #[NotMistypedEmailDomain]
    #[EmailDomainAcceptsMail]
    public string $newEmail = '';

    /** Asked for only when the account has one */
    #[Assert\NotBlank(message: 'auth.current_password_required', groups: ['has_password'])]
    public string $currentPassword = '';
}
