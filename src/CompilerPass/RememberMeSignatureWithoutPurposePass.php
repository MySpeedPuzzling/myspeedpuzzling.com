<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\CompilerPass;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Keeps the remember-me cookies signed exactly as before Symfony 8.2, so its deploy signs nobody out.
 *
 * Symfony 8.2 gives each firewall's remember-me signature hasher a purpose (`remember_me:<user provider>`), which
 * replaces the secret by an HMAC of the purpose - every cookie signed before the upgrade would no longer check out,
 * and with always-on remember-me that is everybody, in the browsers and in the apps. 8.2 keeps no fallback for the
 * old signatures (the new list of secrets rotates secrets, the purpose is applied to each of them).
 *
 * Without a purpose the hash is the one 8.1 computed. Nothing is lost: the purpose separates the remember-me
 * signatures from the login links' ones, and the login link hasher has its own purpose (`login_link`) - a link's
 * hash is no cookie and a cookie's hash is no link either way. Pinned by
 * RememberMeTest::testACookieSignedBeforeTheSignOutGenerationExistedStillSignsIn (a cookie signed by a hasher
 * without a purpose, as 8.1 did, still signs in).
 */
final class RememberMeSignatureWithoutPurposePass implements CompilerPassInterface
{
    private const string HASHER_PREFIX = 'security.authenticator.remember_me_signature_hasher.';

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, self::HASHER_PREFIX) && array_key_exists('$purpose', $definition->getArguments())) {
                $definition->setArgument('$purpose', '');
            }
        }
    }
}
