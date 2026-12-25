<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Repository\ChatMessageRepository;
use SpeedPuzzling\Web\Services\MercureNotifier;
use SpeedPuzzling\Web\Tests\DataFixtures\ChatMessageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Messages show a player with the site's shared picture (messaging/_avatar.html.twig): the photo with the flag on its
 * corner, else the whole flag, else the first letter - in the list, inside a conversation and in a message that arrives
 * live - and then no second flag beside the name. Somebody hidden: PrivateProfileCanaryTest.
 */
final class MessagePicturesTest extends WebTestCase
{
    public function testAPersonIsThePhotoElseTheFlagElseTheFirstLetterEverywhere(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $id = ConversationFixture::CONVERSATION_ACCEPTED;
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (
            [
                ['avatars/walk.jpg', 'is', 'img[src*="walk"]', 1],
                [null, 'is', '.lb-avatar-flag.fi-is', 1],
                [null, null, '.lb-avatar-initial.lb-tint-' . substr(PlayerFixture::PLAYER_ADMIN, -1), 0],
            ] as [$avatar, $country, $picture, $flags]
        ) {
            $connection->executeStatement(
                "UPDATE player SET avatar = :avatar, country = :country, name = 'Ída' WHERE id = :id",
                ['avatar' => $avatar, 'country' => $country, 'id' => PlayerFixture::PLAYER_ADMIN],
            );

            $page = $browser->request('GET', '/en/messages/' . $id);
            self::assertResponseIsSuccessful();
            $bubble = $page->filter('.chat-row[data-own="0"] .chat-avatar')->first();

            // The message of the page's first bubble, as it was sent to the open conversation
            $container->get(EntityManagerInterface::class)->clear();
            $container->get(MercureNotifier::class)->notifyNewMessage($container->get(ChatMessageRepository::class)->get(ChatMessageFixture::MESSAGE_02));
            $hub = $container->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
            assert($hub instanceof NullMercureHub);
            $update = array_last($hub->getPublishedUpdates());
            self::assertNotNull($update);
            $arrived = (new Crawler($update->getData()))->filter('.chat-avatar');
            self::assertSame($bubble->outerHtml(), $arrived->outerHtml(), 'A message that arrives live has the picture of the page');

            $row = $browser->request('GET', '/en/messages')->filter('#conversation-' . $id);

            foreach (['header' => $page->filter('.conversation-header h1'), 'message' => $bubble, 'list' => $row] as $where => $place) {
                self::assertCount(1, $place->filter($picture), $where . ': ' . $picture);
                self::assertCount($flags, $place->filter('.fi'), $where . ': the flag is in the picture only');
                self::assertCount(0, $place->filter('.bi-person'), $where);
            }

            if ($country === null) {
                self::assertSame('Í', trim($bubble->text()));
            }
        }
    }
}
