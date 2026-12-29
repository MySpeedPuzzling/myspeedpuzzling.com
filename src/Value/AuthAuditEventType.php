<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum AuthAuditEventType: string
{
    case LoginSuccess = 'login_success';
    case LoginFailure = 'login_failure';
    case Logout = 'logout';
    case SignInLinkRequested = 'sign_in_link_requested';
    case SignInLinkUsed = 'sign_in_link_used';
    // The 6-digit code from the same mail (auth UX redesign phase 2). A wrong
    // code is its own event (metadata.code = SignInCodeOutcome, never the code)
    case SignInCodeUsed = 'sign_in_code_used';
    case SignInCodeFailed = 'sign_in_code_failed';
    case PasswordResetRequested = 'password_reset_requested';
    case PasswordResetCompleted = 'password_reset_completed';
    case PasswordChanged = 'password_changed';
    case Registration = 'registration';
    case EmailChangeRequested = 'email_change_requested';
    case EmailChangeUndone = 'email_change_undone';
    case EmailVerified = 'email_verified';
    case OauthLogin = 'oauth_login';
    case OauthRegistration = 'oauth_registration';
    case OauthIdentityLinked = 'oauth_identity_linked';
    case OauthIdentityUnlinked = 'oauth_identity_unlinked';
    // Historical: recorded 2026-07-31 - 2026-09-18 by the retired /login/auth0
    // fallback (Auth0 migration, issue #147). Nothing writes it any more; the case
    // stays so the stored rows remain readable (the column is enum-mapped).
    case Auth0FallbackLogin = 'auth0_fallback_login';
    case AccountDeletionRequested = 'account_deletion_requested';
    // The second factor of the admin pages (admin-two-factor.md)
    case TwoFactorEnabled = 'admin_two_factor_enabled';
    case TwoFactorPassed = 'admin_two_factor_passed';
    case TwoFactorFailed = 'admin_two_factor_failed';
    case TwoFactorReset = 'admin_two_factor_reset';
}
