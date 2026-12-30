<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Native;

use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/** A page of the apps has no Cancel, because Back is always at its top (docs/design-system/forms.md "The end of a form") */
final class CancelOnPagesTest extends KernelTestCase
{
    private const array CANCEL = ['main' => 'Save', 'cancel' => ['href' => '/back']];

    public function testOnlyTheAppsPagesGoWithoutIt(): void
    {
        self::assertSame(1, $this->cancels(self::CANCEL, NativeChromeTest::WEB), 'the website');
        self::assertSame(1, $this->cancels(self::CANCEL, null), 'no request at all');

        foreach ([NativeChromeTest::ios(), NativeChromeTest::android()] as $app) {
            self::assertSame(0, $this->cancels(self::CANCEL, $app), 'a page');
            self::assertSame(0, $this->cancels(self::CANCEL, $app, method: 'POST'), 'the same page after a refused form');
            self::assertSame(1, $this->cancels(self::CANCEL, $app, frame: 'modal-frame'), 'a window');
            self::assertSame(1, $this->cancels(self::CANCEL, $app, frame: 'result-fields'), 'a form opened in its place: Cancel closes it');
            self::assertSame(1, $this->cancels(['cancel' => ['attributes' => ['data-bs-dismiss' => 'modal']]], $app), 'a button that closes');
            self::assertSame(1, $this->cancels(['main' => 'Save', 'cancel' => ['href' => '/hub', 'words' => 'Later', 'stays' => true]], $app), 'an answer');

            foreach (['online_round_settings', 'edit_competition_display', 'league_roster_import', 'edit_registration_question', 'add_pair_or_team_questions'] as $asBefore) {
                self::assertSame(1, $this->cancels(self::CANCEL, $app, $asBefore), $asBefore);
            }
        }
    }

    public function testNothingLeftIsNoEmptyRow(): void
    {
        $onlyAWayOut = ['cancel' => ['href' => '/back']];

        self::assertStringContainsString('form-end', $this->rendered('form/_end.html.twig', $onlyAWayOut, NativeChromeTest::WEB));
        self::assertSame('', trim($this->rendered('form/_end.html.twig', $onlyAWayOut, NativeChromeTest::ios())));
    }

    public function testTheOrganisersBarFollowsIt(): void
    {
        $bar = ['label' => 'Add the round', 'cancel' => '/en/rounds'];

        self::assertStringContainsString('href="/en/rounds"', $this->rendered('organizer/_save_bar.html.twig', $bar, NativeChromeTest::WEB));
        self::assertStringNotContainsString('href=', $this->rendered('organizer/_save_bar.html.twig', $bar, NativeChromeTest::android()));
        self::assertStringContainsString('Add the round', $this->rendered('organizer/_save_bar.html.twig', $bar, NativeChromeTest::android()));
        self::assertStringContainsString('ms-auto', $this->rendered('organizer/_save_bar.html.twig', $bar, NativeChromeTest::android()), 'alone it stays at the right');
    }

    /**
     * @param array<string, mixed> $end
     */
    private function cancels(array $end, null|string $device, string $route = 'edit_collection', null|string $frame = null, string $method = 'GET'): int
    {
        return new Crawler($this->rendered('form/_end.html.twig', $end, $device, $route, $frame, $method))->filter('.form-end-cancel')->count();
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function rendered(string $template, array $variables, null|string $device, string $route = 'edit_collection', null|string $frame = null, string $method = 'GET'): string
    {
        $requests = self::getContainer()->get(RequestStack::class);

        if ($device !== null) {
            $request = Request::create('/en/somewhere', $method, server: ['HTTP_USER_AGENT' => $device, ...($frame === null ? [] : ['HTTP_TURBO_FRAME' => $frame])]);
            $request->attributes->set('_route', $route . '.en');
            $request->attributes->set('_canonical_route', $route);
            $requests->push($request);
        }

        try {
            return self::getContainer()->get(Environment::class)->render($template, $variables);
        } finally {
            $requests->pop();
        }
    }
}
