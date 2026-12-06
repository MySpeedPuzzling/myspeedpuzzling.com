<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * The include the "Your copy" sheet (S1) uses: `copy_photos/_section.html.twig` with `item_id`, `player_id`,
 * `is_modal` only - rendered inside another template, whose own variables (a `return_url`, a `section`) must not
 * leak into it. Renders the owner's photos for the owner, nothing for anybody else, and nothing - without a statement -
 * with the flag off.
 */
final class CopyPhotosSectionTemplateTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ITEM = CollectionItemFixture::ITEM_01;
    private const string SHEET = '/en/my-data/puzzle/' . self::ITEM;

    // A sheet that has variables of the same names as the section's own
    private const string INCLUDING_SHEET = <<<'TWIG'
{% set return_url = '/en/my-data?tab=puzzles' %}
{% set section = 'the sheet' %}
<form action="/sheet">…</form>
{{ include('copy_photos/_section.html.twig', {item_id: item_id, player_id: player_id, is_modal: true}) }}
TWIG;

    protected function tearDown(): void
    {
        TestingViewer::signOut(self::getContainer());
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheOwnerGetsTheSectionAndTheSheetsVariablesDoNotLeakIntoIt(): void
    {
        self::bootKernel();
        $this->addPhoto();
        TestingViewer::signIn(self::getContainer(), self::OWNER);

        $crawler = new Crawler($this->renderSheet());

        $section = $crawler->filter('#copy-photos-' . self::ITEM);
        self::assertCount(1, $section);
        self::assertCount(1, $section->filter('[data-testid="copy-photo"]'));
        self::assertCount(1, $crawler->filter('[data-controller="copy-photos"] dialog'));

        // Without JavaScript every form comes back to the sheet's own address - not to where the sheet's Cancel goes
        $returns = array_unique($section->filter('input[name="return"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertSame([self::SHEET], array_values($returns));
    }

    public function testAnybodyElseGetsNothing(): void
    {
        self::bootKernel();
        $this->addPhoto();

        // A guest
        self::assertSame('', $this->sectionPart($this->renderSheet()));

        // Another player - even one passing the owner's id as player_id
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        self::assertSame('', $this->sectionPart($this->renderSheet()));
    }

    public function testWithTheFlagOffNothingIsRenderedAndNothingIsRead(): void
    {
        $this->overrideFeatureFlagEnv('COPY_PHOTOS', false);
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), self::OWNER);

        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $debug = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $debug);
        $debug->reset();

        self::assertSame('', $this->sectionPart($this->renderSheet()));

        foreach ($debug->getData() as $queries) {
            foreach ($queries as $query) {
                self::assertStringNotContainsString('copy_photo', (string) $query['sql']);
            }
        }
    }

    private function renderSheet(): string
    {
        $container = self::getContainer();
        $request = Request::create(self::SHEET);
        $request->setLocale('en');
        $container->get(RequestStack::class)->push($request);

        $twig = $container->get(Environment::class);

        return $twig->createTemplate(self::INCLUDING_SHEET)->render(['item_id' => self::ITEM, 'player_id' => self::OWNER]);
    }

    /**
     * What the include added after the sheet's own form
     */
    private function sectionPart(string $html): string
    {
        return trim(substr($html, (int) strpos($html, '</form>') + strlen('</form>')));
    }

    private function addPhoto(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, self::ITEM);
        self::assertNotNull($item);
        $name = CopyPhotoLimits::directoryOf(self::OWNER) . bin2hex(random_bytes(16));
        $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $name . '.jpg', $name . '-thumb.jpg', 0, null, null, TestClock::now()));
        $entityManager->flush();
        $entityManager->clear();
    }
}
