<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class EditMessagingSettingsHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private PlayerRepository $playerRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->playerRepository = $container->get(PlayerRepository::class);
    }

    public function testDisableDirectMessages(): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: false,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertFalse($player->allowDirectMessages);
        self::assertTrue($player->emailNotificationsEnabled);
    }

    public function testDisableEmailNotifications(): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: false,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertTrue($player->allowDirectMessages);
        self::assertFalse($player->emailNotificationsEnabled);
    }

    public function testDisableBothSettings(): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: false,
                emailNotificationsEnabled: false,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertFalse($player->allowDirectMessages);
        self::assertFalse($player->emailNotificationsEnabled);
    }

    public function testChangeEmailNotificationFrequency(): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::SixHours,
                newsletterEnabled: false,
                resultEmailsEnabled: true,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertTrue($player->allowDirectMessages);
        self::assertTrue($player->emailNotificationsEnabled);
        self::assertSame(EmailNotificationFrequency::SixHours, $player->emailNotificationFrequency);
        self::assertFalse($player->newsletterEnabled);
    }

    public function testSwitchingResultEmailsOffTouchesNothingElse(): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: false,
            ),
        );

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);

        self::assertFalse($player->resultEmailsEnabled);
        self::assertTrue($player->emailNotificationsEnabled);
        self::assertTrue($player->newsletterEnabled);
    }

    public function testFeatureRequestEmailsAreSavedAndNullKeepsThem(): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
                featureRequestEmails: FeatureRequestEmails::All,
            ),
        );

        self::assertSame(FeatureRequestEmails::All, $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->featureRequestEmails);

        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
            ),
        );

        self::assertSame(FeatureRequestEmails::All, $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->featureRequestEmails);
    }

    public function testPartnerFinderEmailsAreSavedAndNullKeepsThem(): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
                partnerFinderEmails: false,
            ),
        );

        self::assertFalse($this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->partnerFinderEmails);

        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
            ),
        );

        self::assertFalse($this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->partnerFinderEmails);
    }

    /**
     * "Reactions to my results" and "Someone was faster than me" (docs/features/home-feed/phase-3-reactions-share.md
     * "Settings"): the first is feed_settings.notify_reactions, the second the very switch Customize feed's
     * "Someone was faster than you" card stores (kinds.beat_your_time) - one switch for the card and the notification
     */
    public function testReactionAndFasterSwitchesAreStoredInFeedSettings(): void
    {
        $this->dispatchSocial(notifyReactions: false, notifyFaster: false);
        self::assertSame(['notify_reactions' => false, 'beat' => 'false'], $this->feedSettingsRow());

        $this->dispatchSocial(notifyReactions: true, notifyFaster: true);
        self::assertSame(['notify_reactions' => true, 'beat' => 'true'], $this->feedSettingsRow());
    }

    public function testFieldsNotOnTheFormLeaveTheStoredSwitchesAlone(): void
    {
        $this->dispatchSocial(notifyReactions: false, notifyFaster: false);
        $this->dispatchSocial(notifyReactions: null, notifyFaster: null);

        self::assertSame(['notify_reactions' => false, 'beat' => 'false'], $this->feedSettingsRow());
    }

    public function testWithoutTheFieldsNoFeedSettingsRowIsCreated(): void
    {
        $this->dispatchSocial(notifyReactions: null, notifyFaster: null);

        self::assertFalse(self::getContainer()->get(Connection::class)->fetchOne('SELECT 1 FROM feed_settings WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_REGULAR]));
    }

    /**
     * A section of Notification settings sends only its own fields (docs/features/notifications.md "Settings"): null =
     * keep, for every field - so a save of the bell's switches can never write back an e-mail switch another section
     * just changed. The values stored first differ from the defaults, or keeping and resetting would look the same
     */
    public function testNullKeepsEveryStoredValue(): void
    {
        $this->messageBus->dispatch(new EditMessagingSettings(
            playerId: PlayerFixture::PLAYER_REGULAR,
            allowDirectMessages: false,
            emailNotificationsEnabled: false,
            emailNotificationFrequency: EmailNotificationFrequency::OneWeek,
            newsletterEnabled: false,
            resultEmailsEnabled: false,
        ));

        $this->messageBus->dispatch(new EditMessagingSettings(
            playerId: PlayerFixture::PLAYER_REGULAR,
            allowDirectMessages: null,
            emailNotificationsEnabled: null,
            emailNotificationFrequency: null,
            newsletterEnabled: null,
            resultEmailsEnabled: null,
            notifyReactions: false,
        ));

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->allowDirectMessages);
        self::assertFalse($player->emailNotificationsEnabled);
        self::assertSame(EmailNotificationFrequency::OneWeek, $player->emailNotificationFrequency);
        self::assertFalse($player->newsletterEnabled);
        self::assertFalse($player->resultEmailsEnabled);
        self::assertFalse($this->feedSettingsRow()['notify_reactions']);
    }

    private function dispatchSocial(null|bool $notifyReactions, null|bool $notifyFaster): void
    {
        $this->messageBus->dispatch(
            new EditMessagingSettings(
                playerId: PlayerFixture::PLAYER_REGULAR,
                allowDirectMessages: true,
                emailNotificationsEnabled: true,
                emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
                newsletterEnabled: true,
                resultEmailsEnabled: true,
                notifyReactions: $notifyReactions,
                notifyFaster: $notifyFaster,
            ),
        );
    }

    /**
     * @return array{notify_reactions: bool, beat: null|string}
     */
    private function feedSettingsRow(): array
    {
        /** @var array{notify_reactions: bool, beat: null|string} $row */
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            "SELECT notify_reactions, kinds ->> 'beat_your_time' AS beat FROM feed_settings WHERE player_id = :p",
            ['p' => PlayerFixture::PLAYER_REGULAR],
        );

        return $row;
    }
}
