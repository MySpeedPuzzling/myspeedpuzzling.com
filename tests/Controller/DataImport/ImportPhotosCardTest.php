<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\DataImport;

use SpeedPuzzling\Web\Message\FetchImportPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\MessageHandler\DataImport\ImportAddingScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Your photos" on an import's pages (docs/features/data-import/photos.md): one button, one press, nothing before it.
 */
final class ImportPhotosCardTest extends WebTestCase
{
    use ImportAddingScenario;

    private const string LINK = 'https://firebasestorage.googleapis.com/v0/b/puzzletracker-96482.appspot.com/o/user%2FzqMadeUpPlayer01%2Fimage%2Fcard?alt=media&token=made-up-card';

    public function testTheCardOffersThePhotosAndOnePressQueuesThem(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $player = $this->seedPairingPlayer('card');
        $brand = $this->seedBrand('Zqcard');
        $this->seedCataloguePuzzle('Zq Card With', 500, $brand);
        $this->seedCataloguePuzzle('Zq Card Without', 500, $brand);
        [$import, $sheet] = $this->importOf($player);
        $this->resultRow($import, $sheet, 'Zq Card With', 500, 'Zqcard', '2024-01-01', 5000, ['pictureUrl' => self::LINK]);
        $this->resultRow($import, $sheet, 'Zq Card Without', 500, 'Zqcard', '2024-01-02', 5200);
        $this->pair($import);
        $page = '/en/import/' . $import->id->toString();
        TestingLogin::asPlayer($browser, $player->id->toString());

        // Not on the profile yet: there is no result a photo could go to
        self::assertCount(0, $browser->request('GET', $page)->filter('[data-testid="import-photos"]'));
        self::assertResponseIsSuccessful();

        $batch = $this->addAndWork($import, $player);

        foreach ([$page . '/batches/' . $batch->id, $page] as $url) {
            $card = $browser->request('GET', $url)->filter('[data-testid="import-photos"]');
            self::assertResponseIsSuccessful();
            self::assertSame(['1', '0', 'false'], [$card->attr('data-to-bring'), $card->attr('data-added'), $card->attr('data-working')], $url);
            self::assertStringContainsString('Your file links to 1 photo of a result that has none here yet.', $card->text());
            // The link is the key to the photo: it is on no page
            self::assertStringNotContainsString('made-up-card', (string) $browser->getResponse()->getContent());
        }

        $form = $browser->request('GET', $page)->filter('[data-testid="import-photos-button"]')->form();
        $imports = self::getContainer()->get('messenger.transport.imports');
        self::assertInstanceOf(InMemoryTransport::class, $imports);
        $imports->reset();
        $browser->submit($form);
        self::assertResponseRedirects($page . '#photos', 303);
        self::assertCount(1, array_filter($imports->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof FetchImportPhotos));

        $card = $browser->request('GET', $page)->filter('[data-testid="import-photos"]');
        self::assertSame('true', $card->attr('data-working'));
        self::assertCount(0, $card->filter('[data-testid="import-photos-button"]'));

        // Without the page's token, and somebody else's import
        $browser->request('POST', $page . '/photos');
        self::assertResponseStatusCodeSame(403);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('POST', $page . '/photos', ['_token' => $form->getPhpValues()['_token']]);
        self::assertResponseStatusCodeSame(404);
    }
}
