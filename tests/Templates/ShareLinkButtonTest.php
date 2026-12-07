<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Templates;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * templates/_share_link_button.html.twig (docs/features/galleries.md §6.7): the link and its title for
 * share_link_controller.js - never an image
 */
final class ShareLinkButtonTest extends KernelTestCase
{
    public function testItHandsTheLinkAndItsTitleToTheShareController(): void
    {
        $html = $this->render([
            'url' => 'https://myspeedpuzzling.com/g/2ConnectedTestCupToken',
            'title' => 'Summer <puzzles> & "more"',
            'label' => 'Share',
            'class' => 'btn btn-primary',
        ]);

        self::assertStringContainsString('data-controller="share-link"', $html);
        self::assertStringContainsString('data-action="share-link#share"', $html);
        self::assertStringContainsString('data-share-link-url-value="https://myspeedpuzzling.com/g/2ConnectedTestCupToken"', $html);
        self::assertStringContainsString('data-share-link-title-value="Summer &lt;puzzles&gt; &amp; &quot;more&quot;"', $html);
        self::assertStringContainsString('data-share-link-copied-label-value="Link copied"', $html);
        self::assertStringContainsString('class="btn btn-primary"', $html);
        self::assertStringContainsString('bi-box-arrow-up', $html);
        self::assertStringNotContainsString('image', strtolower($html));
    }

    public function testTheCopiedLabelAndIconMayBeGiven(): void
    {
        $html = $this->render([
            'url' => 'https://myspeedpuzzling.com/g/2ConnectedTestCupToken',
            'title' => 'Summer',
            'label' => 'Copy link',
            'class' => 'dropdown-item',
            'copied_label' => 'Copied!',
            'icon' => 'link-45deg',
        ]);

        self::assertStringContainsString('data-share-link-copied-label-value="Copied!"', $html);
        self::assertStringContainsString('bi-link-45deg', $html);
    }

    /**
     * @param array<string, string> $variables
     */
    private function render(array $variables): string
    {
        self::bootKernel();
        $request = Request::create('/en');
        $request->setLocale('en');
        self::getContainer()->get(RequestStack::class)->push($request);

        return self::getContainer()->get(Environment::class)->render('_share_link_button.html.twig', $variables);
    }
}
