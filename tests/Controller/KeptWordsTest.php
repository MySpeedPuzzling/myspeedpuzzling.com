<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Where short words are written the field keeps them on the device until they are sent - each place under its own name,
 * for the player who is signed in (assets/kept_words.js, KeptWordsScriptTest).
 */
final class KeptWordsTest extends WebTestCase
{
    public function testCommentsAndMessagesKeepTheirWords(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $places = [
            '/en/result/' . PuzzleSolvingTimeFixture::TIME_18 => 'result-' . PuzzleSolvingTimeFixture::TIME_18,
            '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE => 'chat-' . ConversationFixture::CONVERSATION_MARKETPLACE,
            '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR => 'request-' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR,
        ];

        foreach ($places as $address => $place) {
            $field = $browser->request('GET', $address)->filter('textarea[data-controller="kept-words"]');

            self::assertCount(1, $field, $address);
            self::assertSame($place, $field->attr('data-kept-words-place-value'));
            self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $field->attr('data-kept-words-player-value'));
            self::assertNotNull($field->attr('maxlength'), $address . ': the field stays what it was');
        }
    }
}
