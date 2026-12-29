<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Validator\EmailDomainAcceptsMail;
use SpeedPuzzling\Web\Validator\NotMistypedEmailDomain;
use Symfony\Component\Validator\Constraints as Assert;

final class CorrectEmailAddressFormData
{
    #[Assert\NotBlank(message: 'auth.email_required')]
    #[Assert\Email(message: 'auth.email_invalid')]
    #[Assert\Length(max: 180)]
    #[NotMistypedEmailDomain]
    #[EmailDomainAcceptsMail]
    public string $email = '';
}
