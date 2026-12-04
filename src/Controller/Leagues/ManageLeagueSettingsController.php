<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueCategoryLocked;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\FormData\LeagueRulesFormData;
use SpeedPuzzling\Web\FormData\LeagueSettingsFormData;
use SpeedPuzzling\Web\FormType\LeagueSettingsFormType;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Query\GetLeagueHomeChoices;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's settings (plan v2 ORG `league_settings`): name, address, description, who plays (fixed once it has
 * rounds), its home (MoveLeagueHome) and its rules - the generic rules form (LeagueRulesFormType, J20: every
 * registered strategy with the fields of its paramsSchema()). The stored rules' warnings (`unknown_rule`,
 * `rule_param_dropped`, `rules_newer_version` - LeagueRulesResolver) are shown above the rules. The danger zone deletes
 * the league (#40, ManageLeagueDeleteController). Saved = 303 back here; refused = 422 with the refusal on its field.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueSettingsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private readonly GetLeagueHomeChoices $getLeagueHomeChoices,
        private readonly LeagueRuleFamilies $leagueRuleFamilies,
        private readonly LeagueRulesResolver $leagueRulesResolver,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/nastaveni',
            'en' => '/en/manage-league/{leagueId}/settings',
            'es' => '/es/manage-league/{leagueId}/settings',
            'ja' => '/ja/manage-league/{leagueId}/settings',
            'fr' => '/fr/manage-league/{leagueId}/settings',
            'de' => '/de/manage-league/{leagueId}/settings',
        ],
        name: 'league_settings',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);

        $league = $this->leagueRepository->get($leagueId);
        $storedRules = $league->rules();
        $currentSeriesId = $league->series?->id->toString();
        $currentOrganizationId = $league->organization?->id->toString();
        $currentHome = $currentSeriesId !== null ? LeagueHomeChoice::SERIES . ':' . $currentSeriesId : LeagueHomeChoice::ORGANIZATION . ':' . $currentOrganizationId;
        $categoryLocked = $this->leagueWeekRoundRepository->ofLeague($league) !== [];

        $data = new LeagueSettingsFormData();
        $data->name = $league->name;
        $data->slug = $league->slug;
        $data->description = $league->description;
        $data->category = $league->category;
        $data->home = $currentHome;
        $data->rules = LeagueRulesFormData::fromRules($storedRules, $this->leagueRuleFamilies);

        $form = $this->createForm(LeagueSettingsFormType::class, $data, [
            'homes' => $this->getLeagueHomeChoices->forPlayer($playerId, $currentSeriesId, $currentOrganizationId),
            'slug' => true,
            'rules' => true,
            'category_locked' => $categoryLocked,
            'action' => $this->generateUrl('league_settings', ['leagueId' => $leagueId]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $home = LeagueHomeChoice::parse($data->home);
            assert($home !== null);
            /** @var array<mixed> $rulesData */
            $rulesData = $form->get('rules')->getData();

            try {
                $this->messageBus->dispatch(new EditLeague(
                    leagueId: $leagueId,
                    name: $data->name ?? '',
                    description: $data->description,
                    category: $categoryLocked ? $league->category : ($data->category ?? $league->category),
                    rules: LeagueRulesFormData::toRules($rulesData, $storedRules, $this->leagueRuleFamilies),
                    slug: trim((string) $data->slug) !== '' ? trim((string) $data->slug) : null,
                ));

                if ($data->home !== $currentHome) {
                    $this->messageBus->dispatch(new MoveLeagueHome(
                        leagueId: $leagueId,
                        seriesId: $home[0] === LeagueHomeChoice::SERIES ? $home[1] : null,
                        organizationId: $home[0] === LeagueHomeChoice::ORGANIZATION ? $home[1] : null,
                        actingPlayerId: $playerId,
                    ));
                }

                $this->leagueLiveUpdates->changed($leagueId);
                $this->addFlash('success', $this->translator->trans('league_manage.flash.saved'));

                return $this->redirectToRoute('league_settings', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueSlugTaken) {
                $form->get('slug')->addError(new FormError($this->translator->trans('league_manage.errors.slug_taken')));
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (LeagueCategoryLocked) {
                $form->get('category')->addError(new FormError($this->translator->trans('league_manage.form.category_locked')));
            } catch (InvalidLeagueRules $refused) {
                $this->markRulesError($form->get('rules'), $refused, $rulesData);
            } catch (LeagueAccessDenied | LeagueHomeInvalid) {
                // EditLeague is committed already - only the move was refused (off that home's team since the form was
                // opened): say the rest is saved, and tell the live page
                $this->leagueLiveUpdates->changed($leagueId);
                $form->get('home')->addError(new FormError($this->translator->trans('league_manage.form.home_move_refused')));
            }
        }

        $response = $this->render('league_manage/settings.html.twig', [
            'league' => $league,
            'form' => $form,
            'resolved' => $this->leagueRulesResolver->resolve($storedRules),
            'families' => $this->leagueRuleFamilies,
            'param_labels' => $this->leagueRuleFamilies->paramLabelKeys($storedRules),
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * A refusal of the rules on the field it names, with the param's bounds from its schema.
     *
     * @param FormInterface<mixed> $rulesForm
     * @param array<mixed> $rulesData
     */
    private function markRulesError(FormInterface $rulesForm, InvalidLeagueRules $refused, array $rulesData): void
    {
        $path = LeagueRulesFormData::fieldPath($refused->field, $rulesData, $this->leagueRuleFamilies);
        $param = LeagueRulesFormData::param($refused->field, $rulesData, $this->leagueRuleFamilies);
        $field = $rulesForm;

        foreach ($path ?? [] as $name) {
            if ($field->has($name) === false) {
                break;
            }

            $field = $field->get($name);
        }

        $message = match (true) {
            $refused->field === 'v' => $this->translator->trans('league_manage.rules.errors.newer_version'),
            $param === null => $this->translator->trans('league_manage.rules.errors.invalid'),
            $param->type === LeagueRuleParam::INT_LIST => $this->translator->trans('league_manage.rules.errors.int_list', ['%min%' => $param->min, '%max%' => $param->max, '%items%' => $param->maxItems]),
            $param->type === LeagueRuleParam::CHOICE, $param->type === LeagueRuleParam::BOOL => $this->translator->trans('league_manage.rules.errors.invalid'),
            $param->nullable => $this->translator->trans('league_manage.rules.errors.int_or_empty', ['%min%' => $param->min, '%max%' => $param->max]),
            default => $this->translator->trans('league_manage.rules.errors.int', ['%min%' => $param->min, '%max%' => $param->max]),
        };

        $field->addError(new FormError($message));
    }
}
