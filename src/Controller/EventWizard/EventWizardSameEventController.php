<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\FormData\CompetitionFormData;
use SpeedPuzzling\Web\FormType\EventWizardBasicsFormType;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Query\GetSameEventCandidates;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\SameEventRule;
use SpeedPuzzling\Web\Value\EventWizard\TypedEvent;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Is it one of these?" under the day of a new event (docs/features/competitions-management/creation-wizard.md "The same event
 * twice"): a part of the Basics page, fetched by same_event_controller.js once the name, the day and the country (or online)
 * are there. Nothing found, or something still missing = 204. It only says it: nothing here is needed to go on.
 *
 * Nobody signed in: 404 like every wizard page (EventWizardAccess) - never a redirect, whose sign-in page the script would get.
 */
final class EventWizardSameEventController extends AbstractController
{
    private const int LONGEST_NAME = 255;

    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly GetCompetitionPermissions $getCompetitionPermissions,
        private readonly GetSameEventCandidates $getSameEventCandidates,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/same',
        name: 'event_wizard_same',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->access->player();
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $typed = $this->typed($request);

        if ($typed === null) {
            return new Response('', Response::HTTP_NO_CONTENT, $neverKept);
        }

        $permissions = $this->getCompetitionPermissions->forPlayer($player->playerId);
        $draftId = $request->query->getString('draft');

        $matches = SameEventRule::matching($typed, [
            ...$this->getSameEventCandidates->seriesWithoutDate($typed, $permissions->editableSeriesIds()),
            ...$this->getSameEventCandidates->events($typed, $permissions->editableCompetitionIds(), Uuid::isValid($draftId) ? strtolower($draftId) : null),
        ]);

        if ($matches === []) {
            return new Response('', Response::HTTP_NO_CONTENT, $neverKept);
        }

        $urls = [];

        foreach ($matches as $match) {
            $urls[$match->id] = $match->isSeries
                ? $this->generateUrl('competition_series_detail', ['slug' => $match->slug])
                : $this->competitionDetailUrl->of($match->id);
        }

        return $this->render('event_wizard/_same_event.html.twig', ['matches' => $matches, 'urls' => $urls], new Response(headers: $neverKept));
    }

    private function typed(Request $request): null|TypedEvent
    {
        $name = trim(mb_substr($request->query->getString('name'), 0, self::LONGEST_NAME));
        $typedDay = $request->query->getString('day');
        $day = DateTimeImmutable::createFromFormat('!d.m.Y', $typedDay);
        $isOnline = $request->query->getString('online') === '1';
        // The field's values are not the codes
        $countryCode = EventWizardBasicsFormType::sentCountry(
            $this->createForm(EventWizardBasicsFormType::class, new CompetitionFormData())->get('locationCountryCode'),
            $request->query->getString('country'),
        );

        if ($name === '' || $day === false || $day->format('d.m.Y') !== $typedDay || ($isOnline === false && $countryCode === null)) {
            return null;
        }

        return new TypedEvent(
            name: $name,
            day: $day,
            isOnline: $isOnline,
            countryCode: $countryCode !== null ? strtolower($countryCode) : null,
            location: mb_substr($request->query->getString('location'), 0, self::LONGEST_NAME),
        );
    }
}
