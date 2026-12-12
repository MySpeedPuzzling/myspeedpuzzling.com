<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use SpeedPuzzling\Web\FormType\MessagingSettingsFormType;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Services\MessagingSettingsForms;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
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
            $container->get(XpFeatureGate::class),
            $container->get(ReactionsVisibility::class),
            $container->get(CommentsVisibility::class),
            $container->get(PuzzleQaFeature::class),
            $container->get(FeedSettingsRepository::class),
        );
    }

    /**
     * @param MessagingSettingsFormType::SECTION_* $section
     */
    private function saved(string $section, string $name): EditMessagingSettings
    {
        $forms = $this->forms();
        $player = self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_REGULAR);
        $form = $forms->create($player, $section, $name);
        // Every switch of the part ticked (both parts tested here hold switches only); the token is not this test's subject
        $form->submit(array_fill_keys(array_keys($form->all()), '1'));
        $forms->save($player, $form);

        $message = end($this->dispatched);
        self::assertInstanceOf(EditMessagingSettings::class, $message);

        return $message;
    }

    public function testTheBellsPartSendsNoEmailOrMessagingField(): void
    {
        self::bootKernel();
        $message = $this->saved(MessagingSettingsFormType::SECTION_IN_APP, 'in_app');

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
        $message = $this->saved(MessagingSettingsFormType::SECTION_MESSAGES, 'messages');

        self::assertNotNull($message->allowDirectMessages);
        self::assertNull($message->emailNotificationsEnabled);
        self::assertNull($message->emailNotificationFrequency);
        self::assertNull($message->newsletterEnabled);
        self::assertNull($message->resultEmailsEnabled);
        self::assertNull($message->notifyFaster);
        self::assertNull($message->notifyReactions);
    }
}
