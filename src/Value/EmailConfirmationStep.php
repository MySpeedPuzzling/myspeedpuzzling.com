<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where confirming the account's address stands (docs/features/email-confirmation.md "Steps")
 */
enum EmailConfirmationStep: string
{
    /** No code that still works is on its way: ask for one */
    case AskForCode = 'ask_for_code';
    case EnterCode = 'enter_code';
    /** The e-mail did not arrive, but nothing says the address is wrong (a full inbox, a server that said "not now") */
    case NotAccepted = 'not_accepted';
    /** The receiving side says the address is wrong */
    case WrongAddress = 'wrong_address';
    /** "This address is right, try again": the answer to the new e-mail has not come yet */
    case TryingAgain = 'trying_again';
}
