<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Who can see it?" of the main collection and the four lists: from narrow to wide, and the form sends the answer's name,
 * never its position - a page opened before the order changes would save another answer than the one its reader picked.
 */
final class WhoCanSeeItFormsTest extends WebTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;

    /** @param list<string> $answers */
    #[DataProvider('provideForms')]
    public function testEachAnswerIsSavedAsPicked(string $path, string $form, string $column, array $answers): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, self::PLAYER);
        $field = $form . '[visibility]';

        foreach ($answers as $answer) {
            $page = $browser->request('GET', $path . self::PLAYER);
            self::assertResponseIsSuccessful();
            self::assertSame($answers, $page->filter('input[name="' . $field . '"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
            $browser->submit($page->filter('form[name="' . $form . '"]')->form([$field => $answer]));
            self::assertResponseRedirects();
            self::assertSame($answer, $this->saved($column));

            // The next visit has it chosen
            $page = $browser->request('GET', $path . self::PLAYER);
            self::assertSame($answer, $page->filter('input[name="' . $field . '"][checked]')->attr('value'));
        }

        // A position, as an old open page sends it: nothing is saved
        $before = $this->saved($column);
        $values = $browser->getCrawler()->filter('form[name="' . $form . '"]')->form()->getPhpValues();
        self::assertIsArray($values[$form]);
        $values[$form]['visibility'] = '0';
        $browser->request('POST', $path . self::PLAYER, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->saved($column));
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function provideForms(): iterable
    {
        yield 'main collection' => ['/en/edit-puzzle-collection/', 'edit_system_collection_form', 'puzzle_collection_visibility', ['private', 'shared', 'public']];
        yield 'wish list' => ['/en/edit-wish-list/', 'edit_wish_list_form', 'wish_list_visibility', ['private', 'public']];
        yield 'solved' => ['/en/edit-solved-puzzles/', 'edit_solved_puzzles_form', 'solved_puzzles_visibility', ['private', 'public']];
        yield 'unsolved' => ['/en/edit-unsolved-puzzles/', 'edit_unsolved_puzzles_form', 'unsolved_puzzles_visibility', ['private', 'public']];
        yield 'lent and borrowed' => ['/en/edit-lend-borrow-settings/', 'edit_lend_borrow_list_settings_form', 'lend_borrow_list_visibility', ['private', 'public']];
    }

    private function saved(string $column): string
    {
        $value = self::getContainer()->get(Connection::class)->fetchOne('SELECT ' . $column . ' FROM player WHERE id = :id', ['id' => self::PLAYER]);
        self::assertIsString($value);

        return $value;
    }
}
