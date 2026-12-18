<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\FormData\LeagueSettingsFormData;
use SpeedPuzzling\Web\FormType\LeagueSettingsFormType;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Query\GetLeagueHomeChoices;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A new league (plan v2 ORG `league_new`): its name, who plays, its home (a series or an organization the organiser may
 * edit - `?series=` / `?organization=` preselect one) and a description; the rules start at their defaults and are set
 * on the settings page. Saved = the league's page (303); refused = the form again (422).
 *
 * `?competition=` = "Add these nights to my league" from an event without a league yet: the event's series or
 * organization is preselected, and after the save the organiser continues with the event's nights. An event in neither
 * (#30) first needs a home - the page says so and links the event's settings (its organization select) and a new
 * organization instead of the form.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueNewController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetLeagueHomeChoices $getLeagueHomeChoices,
        private readonly CompetitionRepository $competitionRepository,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nova-liga',
            'en' => '/en/new-league',
            'es' => '/es/new-league',
            'ja' => '/ja/new-league',
            'fr' => '/fr/new-league',
            'de' => '/de/new-league',
        ],
        name: 'league_new',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            throw $this->createAccessDeniedException();
        }

        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $seriesId = self::uuidOrNull($request->query->getString('series'));
        $organizationId = self::uuidOrNull($request->query->getString('organization'));
        $competitionId = self::uuidOrNull($request->query->getString('competition'));
        $competition = null;

        if ($competitionId !== null) {
            $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

            try {
                $competition = $this->competitionRepository->get($competitionId);
            } catch (CompetitionNotFound) {
                throw $this->createNotFoundException();
            }

            $seriesId = $competition->series?->id->toString();
            $organizationId = $seriesId === null ? $competition->organization?->id->toString() : null;

            // #30: an event without a series or an organization gets a home first
            if ($seriesId === null && $organizationId === null) {
                $response = $this->render('league_manage/new_event_without_home.html.twig', [
                    'competition' => $competition,
                ]);
                $response->setPrivate();
                $response->headers->addCacheControlDirective('no-store');

                return $response;
            }
        }

        // An admin may start a league in any home a link names; anybody else only in their own
        $homes = $this->getLeagueHomeChoices->forPlayer($profile->playerId, $isAdmin ? $seriesId : null, $isAdmin ? $organizationId : null);
        $data = new LeagueSettingsFormData();
        $wanted = $seriesId !== null ? LeagueHomeChoice::SERIES . ':' . $seriesId : ($organizationId !== null ? LeagueHomeChoice::ORGANIZATION . ':' . $organizationId : null);

        foreach ($homes as $home) {
            // The only home is picked by itself - unless a link (an event's home) wanted another one
            if ($home->value() === $wanted || ($wanted === null && count($homes) === 1)) {
                $data->home = $home->value();
            }
        }

        $data->kind = $competition === null ? LeagueKind::tryFrom($request->query->getString('kind')) ?? LeagueKind::Season : LeagueKind::Season;
        $form = $this->createForm(LeagueSettingsFormType::class, $data, [
            'homes' => $homes,
            // The nights of an event only fill a season
            'kind' => $competition === null,
            'action' => $request->getRequestUri(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $home = LeagueHomeChoice::parse($data->home);
            $isRanking = $data->kind === LeagueKind::Rolling;
            assert($home !== null && ($isRanking || $data->category !== null));
            $leagueId = Uuid::uuid7();

            try {
                $this->messageBus->dispatch(new CreateLeague(
                    leagueId: $leagueId,
                    name: $data->name ?? '',
                    // A ranking is of people, one by one
                    category: $isRanking ? RoundCategory::Solo : $data->category ?? RoundCategory::Solo,
                    seriesId: $home[0] === LeagueHomeChoice::SERIES ? $home[1] : null,
                    organizationId: $home[0] === LeagueHomeChoice::ORGANIZATION ? $home[1] : null,
                    actingPlayerId: $profile->playerId,
                    description: $data->description,
                    rankingRules: $isRanking ? new RankingRules() : null,
                ));

                $this->leagueLiveUpdates->changed($leagueId->toString());
                $this->addFlash('success', $this->translator->trans($isRanking ? 'league_ranking.flash.created' : 'league_manage.flash.created'));

                if ($competition !== null) {
                    return $this->redirectToRoute('league_add_rounds', ['leagueId' => $leagueId->toString(), 'competition' => $competition->id->toString()], Response::HTTP_SEE_OTHER);
                }

                return $this->redirectToRoute($isRanking ? 'ranking_settings' : 'league_manage', ['leagueId' => $leagueId->toString()], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (LeagueAccessDenied | LeagueHomeInvalid) {
                // Off the home's team since the form was opened
                $form->get('home')->addError(new FormError($this->translator->trans('league_manage.form.home_not_managed')));
            }
        }

        $response = $this->render('league_manage/new.html.twig', [
            'form' => $form,
            'competition' => $competition,
            'has_homes' => $homes !== [],
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private static function uuidOrNull(string $value): null|string
    {
        return preg_match('/^' . FirstTryConflictsController::ID_REQUIREMENT . '$/', $value) === 1 ? strtolower($value) : null;
    }
}
