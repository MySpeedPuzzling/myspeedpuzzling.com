<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Settings;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * Settings → Features and Privacy (docs/features/settings.md): every switch is on = shown, saved as it is flipped, and the
 * forms of the old Edit profile page - where a tick meant the opposite - never change anything again.
 */
final class SettingsSwitchesTest extends WebTestCase
{
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE_PLAYER = PlayerFixture::PLAYER_REGULAR;

    /** Field of the form → column that stores the opposite */
    private const array FEATURES = [
        'streak' => 'streak_opted_out',
        'ranking' => 'ranking_opted_out',
        'experienceSystem' => 'experience_system_opted_out',
        'achievements' => 'achievements_opted_out',
        'karma' => 'karma_opted_out',
        'timePredictions' => 'time_predictions_opted_out',
        'reactions' => 'reactions_opted_out',
        'comments' => 'comments_opted_out',
    ];

    public function testEveryFeatureSwitchTurnsItsOwnFeatureOffAndOnAgain(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::FREE_PLAYER);
        self::assertSame([], $this->featuresOff($browser));

        foreach (array_keys(self::FEATURES) as $feature) {
            $this->flip($browser, '/en/settings/features', 'feature_switches_form', $feature, false);
            self::assertSame([$feature], $this->featuresOff($browser));

            // The page shows it off, so the next save of another switch keeps it
            $this->flip($browser, '/en/settings/features', 'feature_switches_form', $feature, true);
            self::assertSame([], $this->featuresOff($browser));
        }
    }

    public function testAPageOpenedEarlierChangesOnlyTheSwitchThatWasFlipped(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::FREE_PLAYER);
        // Open on the computer, then comments and the streak go off on the phone
        $form = $browser->request('GET', '/en/settings/features')->filter('form[name="feature_switches_form"]')->form();
        $this->flip($browser, '/en/settings/features', 'feature_switches_form', 'comments', false);
        $this->flip($browser, '/en/settings/features', 'feature_switches_form', 'streak', false);

        $this->set($form['feature_switches_form[karma]'], false);
        $browser->request('POST', $form->getUri(), [...$form->getPhpValues(), 'changed' => ['feature_switches_form[karma]']], server: $this->script());

        self::assertSame('{"saved":true}', $browser->getResponse()->getContent());
        self::assertSame(['streak', 'karma', 'comments'], $this->featuresOff($browser));
    }

    public function testTheListSaysHowManyFeaturesAreOff(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::FREE_PLAYER);
        $this->flip($browser, '/en/settings/features', 'feature_switches_form', 'streak', false);
        $this->flip($browser, '/en/settings/features', 'feature_switches_form', 'karma', false);

        $crawler = $browser->request('GET', '/en/settings');
        self::assertStringContainsString('2', $crawler->filter('[data-testid="settings-open-features"] .ns-row-help')->text());
    }

    public function testWithoutAScriptTheFormAnswersWithARedirect(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::FREE_PLAYER);

        $form = $browser->request('GET', '/en/settings/features')->filter('form[name="feature_switches_form"]')->form();
        $this->set($form['feature_switches_form[comments]'], false);
        $browser->submit($form);

        self::assertResponseRedirects('/en/settings/features', 303);
        self::assertSame(['comments'], $this->featuresOff($browser));
    }

    /**
     * A page opened before 2026-12-17 (the apps keep a page for the whole session) posts "Hide my …" to the old address
     *
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function oldForms(): iterable
    {
        yield 'hide my features' => ['features_options_form', ['streakOptedOut' => '1', 'karmaOptedOut' => '1'], '/en/settings/features'];
        yield 'private profile' => ['player_visibility_form', ['isPrivate' => '1'], '/en/settings/privacy'];
        yield 'messages' => ['messaging_settings_form', ['x' => '1'], '/en/settings/privacy'];
        yield 'player code' => ['player_code_form', ['code' => 'stolen'], '/en/edit-profile'];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('oldForms')]
    public function testAFormOfTheOldPageChangesNothingAndLeadsToTheNewPlace(string $form, array $values, string $target): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);
        // The first visit notes the player's language
        $browser->request('GET', '/en/settings');
        $before = $this->player($browser, self::MEMBER);

        $browser->request('POST', '/en/edit-profile', [$form => $values]);

        self::assertResponseRedirects($target, 303);
        self::assertSame($before, $this->player($browser, self::MEMBER));
    }

    public function testAMemberGoesPrivateAndPublicAgain(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $crawler = $browser->request('GET', '/en/settings/privacy');
        self::assertCount(1, $crawler->filter('.settings-ask'), 'Turning it on asks first');

        $this->flip($browser, '/en/settings/privacy', 'player_visibility_form', 'isPrivate', true);
        self::assertTrue($this->player($browser, self::MEMBER)['is_private']);

        $this->flip($browser, '/en/settings/privacy', 'player_visibility_form', 'isPrivate', false);
        self::assertFalse($this->player($browser, self::MEMBER)['is_private']);
    }

    public function testPrivateProfileIsForMembers(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::FREE_PLAYER);

        $crawler = $browser->request('GET', '/en/settings/privacy');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="player_visibility_form[isPrivate]"]:not([disabled])'));

        // A hand-made request is refused, with and without the script
        $values = ['player_visibility_form' => ['isPrivate' => '1', '_token' => 'csrf-token']];
        $browser->request('POST', '/en/settings/privacy', $values, server: $this->script());
        self::assertResponseStatusCodeSame(422);
        self::assertSame('{"saved":false}', $browser->getResponse()->getContent());

        $browser->request('POST', '/en/settings/privacy', $values, server: $this->sameOrigin());
        self::assertResponseRedirects('/en/membership', 303);
        self::assertFalse($this->player($browser, self::FREE_PLAYER)['is_private']);
    }

    public function testAfterTheMembershipEndedTheProfileCanAlwaysBeMadePublic(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertTrue($this->player($browser, PlayerFixture::PLAYER_PRIVATE)['is_private']);
        // Its page is for members and would send them straight back
        self::assertCount(0, $browser->request('GET', '/en/settings/privacy')->filter('[data-testid="settings-viewers"]'));

        $this->flip($browser, '/en/settings/privacy', 'player_visibility_form', 'isPrivate', false);

        self::assertFalse($this->player($browser, PlayerFixture::PLAYER_PRIVATE)['is_private']);
    }

    public function testMessagesFromOthersSwitchesOffAndOn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::FREE_PLAYER);

        foreach ([false, true] as $on) {
            $this->flip($browser, '/en/settings/privacy', 'messaging_settings_form', 'allowDirectMessages', $on);
            self::assertSame($on, $this->player($browser, self::FREE_PLAYER)['allow_direct_messages']);
        }
    }

    /**
     * What settings_autosave_controller.js does: the form as the page rendered it, one switch changed, the script's header
     */
    private function flip(KernelBrowser $browser, string $page, string $formName, string $field, bool $on): void
    {
        $crawler = $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="' . $formName . '"]')->form();
        $switch = $form["{$formName}[$field]"];
        self::assertInstanceOf(ChoiceFormField::class, $switch);
        self::assertSame(!$on, $switch->getValue() !== null, "$field starts the other way round");
        $this->set($switch, $on);
        $browser->submit($form, serverParameters: $this->script());

        self::assertResponseIsSuccessful();
        self::assertSame('{"saved":true}', $browser->getResponse()->getContent());
    }

    private function set(mixed $switch, bool $on): void
    {
        self::assertInstanceOf(ChoiceFormField::class, $switch);
        $on ? $switch->tick() : $switch->untick();
    }

    /**
     * @return array<string, string>
     */
    private function script(): array
    {
        return ['HTTP_' . strtoupper(str_replace('-', '_', SettingsAutosave::HEADER)) => '1', ...$this->sameOrigin()];
    }

    /**
     * @return array<string, string>
     */
    private function sameOrigin(): array
    {
        return ['HTTP_ORIGIN' => 'http://localhost'];
    }

    /**
     * @return list<string>
     */
    private function featuresOff(KernelBrowser $browser): array
    {
        $player = $this->player($browser, self::FREE_PLAYER);

        return array_keys(array_filter(self::FEATURES, static fn (string $column): bool => $player[$column] === true));
    }

    /**
     * @return array<string, mixed>
     */
    private function player(KernelBrowser $browser, string $playerId): array
    {
        $row = $browser->getContainer()->get(Connection::class)->fetchAssociative('SELECT * FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsArray($row);

        return $row;
    }
}
