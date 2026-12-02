<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\NonUniquePlayerCode;
use SpeedPuzzling\Web\Message\CreateReviewAccount;
use SpeedPuzzling\Web\Value\LifetimeMembership;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Creates one App Store / Google Play review demo account from JSON on stdin - the password arrives as a hash only, so
 * nobody types it into a form and it never lands in shell history (docs/features/mobile-apps/releasing.md "Store
 * review demo accounts"). Works on production and on the sandbox. Never prints the hash.
 *
 * {"email": "...", "name": "...", "code": "...", "passwordHash": "$argon2id$...", "locale": "en", "country": null,
 *  "membershipEndsAt": "lifetime" | "2199-12-31" | "2025-01-31" (ended) | null (never a member)}
 */
#[AsCommand(
    name: 'myspeedpuzzling:review-account:create',
    description: 'Create a store review demo account (private, verified) from JSON on stdin.',
)]
final class CreateReviewAccountConsoleCommand extends Command
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            /** @var mixed $data */
            $data = json_decode(trim((string) file_get_contents('php://stdin')), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $io->error('stdin is not JSON.');

            return self::FAILURE;
        }

        if (!is_array($data)) {
            $io->error('stdin is not a JSON object.');

            return self::FAILURE;
        }

        foreach (['email', 'name', 'code', 'passwordHash'] as $field) {
            if (!is_string($data[$field] ?? null) || $data[$field] === '') {
                $io->error(sprintf('"%s" is missing.', $field));

                return self::FAILURE;
            }
        }

        /** @var array{email: string, name: string, code: string, passwordHash: string, locale?: mixed, country?: mixed, membershipEndsAt?: mixed} $data */
        $locale = $data['locale'] ?? 'en';
        $country = $data['country'] ?? null;

        if (!is_string($locale) || ($country !== null && !is_string($country))) {
            $io->error('"locale" must be a string, "country" a string or null.');

            return self::FAILURE;
        }

        $membershipEndsAt = $this->membershipEndsAt($data['membershipEndsAt'] ?? null);

        if ($membershipEndsAt === false) {
            $io->error('"membershipEndsAt" must be null, "lifetime" or a date YYYY-MM-DD.');

            return self::FAILURE;
        }

        try {
            $envelope = $this->messageBus->dispatch(new CreateReviewAccount(
                email: $data['email'],
                passwordHash: $data['passwordHash'],
                name: $data['name'],
                code: $data['code'],
                locale: $locale,
                country: $country !== '' ? $country : null,
                membershipEndsAt: $membershipEndsAt,
            ));
        } catch (HandlerFailedException $e) {
            $cause = $e->getPrevious() ?? $e;
            $io->error(match (true) {
                $cause instanceof EmailAlreadyRegistered => sprintf('%s is registered already - nothing created.', $data['email']),
                $cause instanceof NonUniquePlayerCode => sprintf('The code "%s" is taken - nothing created.', $data['code']),
                $cause instanceof \InvalidArgumentException => $cause->getMessage() . ' Nothing created.',
                default => throw $e,
            });

            return self::FAILURE;
        }

        $playerId = $envelope->last(HandledStamp::class)?->getResult();
        assert(is_string($playerId));

        $io->success(sprintf(
            '%s created: player %s, code #%s, membership: %s.',
            $data['email'],
            $playerId,
            strtolower(trim($data['code'])),
            match (true) {
                $membershipEndsAt === null => 'none (never a member)',
                LifetimeMembership::isLifetime($membershipEndsAt) => 'lifetime',
                default => 'until ' . $membershipEndsAt->format('Y-m-d'),
            },
        ));

        return self::SUCCESS;
    }

    /**
     * @return null|false|DateTimeImmutable false = not understood
     */
    private function membershipEndsAt(mixed $value): null|false|DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value === 'lifetime') {
            return LifetimeMembership::grantedUntil();
        }

        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        return DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    }
}
