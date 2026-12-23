<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class FaqControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/faq');

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/faq');

        $this->assertResponseIsSuccessful();
    }

    public function testSolveTimePlaceholdersAreSubstituted(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/faq');

        $this->assertResponseIsSuccessful();

        $content = (string) $browser->getResponse()->getContent();

        // The 1000-piece answer is fed live from the solve time distribution.
        // A leaked placeholder would be published to users and, worse, into the
        // schema.org FAQPage markup below.
        self::assertStringNotContainsString('%median_1000%', $content);
        self::assertStringNotContainsString('%fast_1000%', $content);
    }

    public function testSignInQuestionsHaveStableAnchors(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/faq');

        $this->assertResponseIsSuccessful();

        // Other pages and old mails link straight to a question (faq#duplicate-accounts): an anchor is never renamed
        self::assertSame([
            'what-is-speed-puzzling', 'how-long-1000-pieces', 'how-competitions-work', 'physical-puzzles', 'fair-play', 'qr',
            'add-time-for-missing-puzzle', 'edit-or-delete-time', 'import-spreadsheet', 'button-start-solving',
            'button-add-my-time', 'duplicate-accounts', 'instagram-sign-in', 'shared-computer', 'helping',
        ], $crawler->filter('[data-controller="fold"] > details')->each(static fn (Crawler $fold): string => (string) $fold->attr('id')));
        self::assertDoesNotMatchRegularExpression('/%[a-z_]+_link%/', (string) $browser->getResponse()->getContent());
    }

    /**
     * What search engines read is what people read: every question and answer of the FAQPage data stands on the page, the
     * same words in the same order, each behind a fold of the shared kind - closed, one title, nothing to tap in it.
     */
    #[DataProvider('pagesOfQuestions')]
    public function testTheStructuredDataSaysTheQuestionsOfThePage(string $url, string $folds, int $open): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        $shown = $crawler->filter($folds)->each(static function (Crawler $fold): array {
            self::assertSame('summary', $fold->children()->first()->nodeName());
            self::assertCount(1, $fold->filter('summary'));
            self::assertCount(0, $fold->filter('summary a, summary button'));

            return [self::words($fold->filter('summary')->text()), self::words($fold->filter('.fold-body')->text())];
        });
        self::assertNotEmpty($shown);
        self::assertCount($open, $crawler->filter($folds . '[open]'));

        self::assertSame($shown, self::structuredQuestions($crawler));
    }

    /**
     * @return iterable<string, array{string, string, int}> address, its folds, how many stand open
     */
    public static function pagesOfQuestions(): iterable
    {
        yield 'questions' => ['/en/faq', '.fold-list > details', 0];
        yield 'questions, German' => ['/de/haeufige-fragen', '.fold-list > details', 0];
        yield 'import guide' => ['/en/import-your-spreadsheet', '#questions .fold-list > details', 11];
    }

    /**
     * @return list<array{string, string}>
     */
    private static function structuredQuestions(Crawler $crawler): array
    {
        foreach ($crawler->filter('script[type="application/ld+json"]') as $block) {
            $data = json_decode((string) $block->textContent, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($data) && ($data['@type'] ?? null) === 'FAQPage') {
                self::assertIsArray($data['mainEntity']);
                $questions = [];

                foreach ($data['mainEntity'] as $question) {
                    self::assertIsArray($question);
                    self::assertIsArray($question['acceptedAnswer']);
                    self::assertIsString($question['name']);
                    self::assertIsString($question['acceptedAnswer']['text']);
                    $questions[] = [self::words($question['name']), self::words($question['acceptedAnswer']['text'])];
                }

                return $questions;
            }
        }

        self::fail('The page must expose FAQPage structured data');
    }

    /** The words without the spaces: the page has a new line where a paragraph ends, the data does not */
    private static function words(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', $text);
    }
}
