<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Controller\Puzzled\PuzzledStoryController;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Value\Puzzled\PuzzledStoryMode;
use SpeedPuzzling\Web\Value\Puzzled\StoryPlan;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * The Puzzled 2026 story page of an owner's year (templates/puzzled/story.html.twig), one renderer for the three ways
 * to watch it (PuzzledStoryMode) - the controllers decide who may (PuzzledFeature, before anything is looked up), this
 * only tells it. The recap is made fresh first (EnsureYearRecap), then read for THIS request's viewer (GetYearRecap:
 * blocked players, private players and the rest follow the viewer; on the public page also the owner's blocks), and
 * told by the slides StoryPlan picks.
 *
 * Personal or opt-in: never indexed, never shared-cached (`private, no-store` - turning the public page off takes effect
 * with the next request).
 */
readonly final class PuzzledStoryPage
{
    public function __construct(
        private EnsureYearRecap $ensureYearRecap,
        private GetYearRecap $getYearRecap,
        private NameTagQrCode $qrCode,
        private PuzzledMosaic $puzzledMosaic,
        private UrlGeneratorInterface $urlGenerator,
        private Environment $twig,
    ) {
    }

    /**
     * @param null|string $ownStoryUrl the public page's "See your own Puzzled 2026" (null: the viewer has no story)
     */
    public function render(PlayerProfile $owner, PuzzledStoryMode $mode, null|string $ownStoryUrl = null): Response
    {
        $year = PuzzledStoryController::YEAR;
        $this->ensureYearRecap->ensure($owner->playerId, $year);
        $recap = $this->getYearRecap->forOwner($owner->playerId, $year, publicPage: $mode === PuzzledStoryMode::PublicPage);

        $publicUrl = $this->urlGenerator->generate('puzzled_public', ['code' => $owner->code], UrlGeneratorInterface::ABSOLUTE_URL);

        // "Continue on your phone" (desktop, the share slide): the own story's address, or the public page's own -
        // never an admin's preview
        $phoneQr = match ($mode) {
            PuzzledStoryMode::Own => $this->qrCode->svg($this->urlGenerator->generate('puzzled_story', [], UrlGeneratorInterface::ABSOLUTE_URL)),
            PuzzledStoryMode::PublicPage => $this->qrCode->svg($publicUrl),
            PuzzledStoryMode::AdminPreview => null,
        };

        $content = $this->twig->render('puzzled/story.html.twig', [
            'owner' => $owner,
            'isAdminPreview' => $mode === PuzzledStoryMode::AdminPreview,
            'isPublicPage' => $mode === PuzzledStoryMode::PublicPage,
            'recap' => $recap,
            'plan' => StoryPlan::of($recap),
            'year' => $year,
            'phoneQr' => $phoneQr,
            'publicUrl' => $publicUrl,
            'ownStoryUrl' => $ownStoryUrl,
            // The colour slide's picture (PuzzledMosaic) - its controller asks the same gate again
            'mosaicUrl' => $recap?->colours !== null && $recap->colours->tiles !== []
                ? $this->urlGenerator->generate('puzzled_mosaic', ['playerId' => $owner->playerId, 'version' => $this->puzzledMosaic->versionOf($owner->playerId, $recap->colours)])
                : null,
        ]);

        return self::personal($content);
    }

    /**
     * A guest's story (PuzzledFeature::isCommunityStoryFor()): the community's year (the community tier, nobody's facts)
     * and "sign in to see your own" - no owner, no share card, no phone QR (the story URL is the guest's own once
     * signed in). `private, no-store` like every story: the same URL is a player's own year once signed in.
     */
    public function renderCommunity(): Response
    {
        $year = PuzzledStoryController::YEAR;
        $this->ensureYearRecap->ensureCommunity($year);
        $recap = $this->getYearRecap->forCommunity($year);

        $content = $this->twig->render('puzzled/story.html.twig', [
            'owner' => null,
            'isAdminPreview' => false,
            'isPublicPage' => false,
            'recap' => $recap,
            'plan' => StoryPlan::of($recap),
            'year' => $year,
            'phoneQr' => null,
            'publicUrl' => null,
            'ownStoryUrl' => null,
            'mosaicUrl' => null,
        ]);

        return self::personal($content);
    }

    private static function personal(string $content): Response
    {
        $response = new Response($content);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
