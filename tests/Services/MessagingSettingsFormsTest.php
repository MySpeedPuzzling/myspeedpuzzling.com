<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\QuietNoticeAnswerRepository;
use SpeedPuzzling\Web\Services\MessagingSettingsForms;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\NotificationKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Each part of the messaging settings sends only its own fields (docs/features/notifications.md "Settings"): two parts
 * saved at the same moment start from the same stored row, and a part that sent "the rest as it was" would write back
 * what the other one just changed (a bell save switching the newsletter on again and pushing it to Listmonk).
 */
final class MessagingSettingsFormsTest extends KernelTestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private function forms(): MessagingSettingsForms
    {
        $container = self::getContainer();
        $bus = new class ($this->dispatched) implements MessageBusInterface {
            /** @param list<object> $dispatched */
            public function __construct(private array &$dispatched)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                return new Envelope($message);
            }
        };

        return new MessagingSettingsForms(
            $container->get(FormFactoryInterface::class),
            $bus,
            $container->get(FeedSettingsRepository::class),
            $container->get(QuietNoticeAnswerRepository::class),
        );
    }

    /**
     * @param list<string> $fields
     * @param null|list<string> $changed
     */
    private function saved(array $fields, null|array $changed = null): EditMessagingSettings
    {
        $forms = $this->forms();
        $player = self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_REGULAR);
        $form = $forms->create($player, $fields, 'topic');
        // Every switch of the part ticked (the parts tested here hold switches only); the token is not this test's subject
        $form->submit(array_fill_keys(array_keys($form->all()), '1'));
        $forms->save($player, $form, $changed);

        $message = end($this->dispatched);
        self::assertInstanceOf(EditMessagingSettings::class, $message);

        return $message;
    }

    public function testTheBellsPartSendsNoEmailOrMessagingField(): void
    {
        self::bootKernel();
        $message = $this->saved(NotificationKind::Faster->fields());

        self::assertNull($message->allowDirectMessages);
        self::assertNull($message->emailNotificationsEnabled);
        self::assertNull($message->emailNotificationFrequency);
        self::assertNull($message->newsletterEnabled);
        self::assertNull($message->resultEmailsEnabled);
        self::assertNull($message->partnerFinderEmails);
        self::assertNull($message->featureRequestEmails);
        self::assertNotNull($message->notifyFaster);
    }

    public function testEditProfilesPartSendsOnlyWhoMayMessageMe(): void
    {
        self::bootKernel();
        $message = $this->saved(['allowDirectMessages']);

        self::assertNotNull($message->allowDirectMessages);
        self::assertNull($message->emailNotificationsEnabled);
        self::assertNull($message->emailNotificationFrequency);
        self::assertNull($message->newsletterEnabled);
        self::assertNull($message->resultEmailsEnabled);
        self::assertNull($message->notifyFaster);
        self::assertNull($message->notifyReactions);
    }

    /**
     * The script sends the whole form and names what was flipped
     */
    public function testOnlyTheFlippedSwitchIsSent(): void
    {
        self::bootKernel();
        $message = $this->saved(NotificationKind::Marketplace->fields(), ['topic[listingRequestEmails]', 'topic[newsletterEnabled]', 'categories[marketplace]']);

        self::assertTrue($message->listingRequestEmails);
        self::assertNull($message->borrowRequestEmails);
        self::assertNull($message->newsletterEnabled, 'named, but not in the form');
    }

    public function testNothingOfItsOwnFlippedSendsNothing(): void
    {
        self::bootKernel();
        $forms = $this->forms();
        $player = self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_REGULAR);
        $form = $forms->create($player, NotificationKind::Marketplace->fields(), 'topic');
        $form->submit([]);
        $forms->save($player, $form, ['categories[marketplace]']);

        self::assertSame([], $this->dispatched);
    }
}
