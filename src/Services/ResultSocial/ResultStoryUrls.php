<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The tracker's own signed story card URL and the share page (docs/features/home-feed/phase-3-reactions-share.md "The
 * story share card"). The caller decides who may share (ReactableResult::canBeSharedBy()) - only the tracker gets one.
 */
readonly final class ResultStoryUrls
{
    public function __construct(
        private ResultStorySignature $signature,
        private UrlGeneratorInterface $urlGenerator,
        private RequestStack $requestStack,
    ) {
    }

    public function cardUrl(string $timeId, null|string $locale = null): string
    {
        $locale ??= $this->locale();

        return $this->urlGenerator->generate('result_social_story_card', [
            'timeId' => strtolower($timeId),
            'signature' => $this->signature->sign($timeId, $locale),
            '_locale' => $locale,
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function sharePageUrl(string $timeId): string
    {
        return $this->urlGenerator->generate('result_social_share', ['timeId' => strtolower($timeId)]);
    }

    private function locale(): string
    {
        return $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';
    }
}
