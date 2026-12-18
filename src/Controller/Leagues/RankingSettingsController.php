<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\FormData\RankingSettingsFormData;
use SpeedPuzzling\Web\FormType\RankingSettingsFormType;
use SpeedPuzzling\Web\Message\EditRanking;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Query\GetLeagueHomeChoices;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use SpeedPuzzling\Web\Query\GetRankingToDo;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Results\League\Ranking\RankingRound;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingReader;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRuleBook;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRulesInWords;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingSettingsPreviewer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The settings of a ranking over time: what it is called and where it belongs, the rules, and which rounds count. "See the
 * table with these rules" answers with the same page and the table they would give - nothing is saved.
 */
final class RankingSettingsController extends RankingController
{
    public function __construct(
        private readonly GetLeagueHomeChoices $getLeagueHomeChoices,
        private readonly GetLeaguePublicHead $getLeaguePublicHead,
        private readonly GetRankingRounds $getRankingRounds,
        private readonly GetRankingToDo $getRankingToDo,
        private readonly RankingRuleBook $ruleBook,
        private readonly RankingRulesInWords $rulesInWords,
        private readonly RankingSettingsPreviewer $previewer,
        private readonly RankingReader $rankingReader,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/nastaveni',
            'en' => '/en/manage-ranking/{leagueId}/settings',
            'es' => '/es/manage-ranking/{leagueId}/settings',
            'ja' => '/ja/manage-ranking/{leagueId}/settings',
            'fr' => '/fr/manage-ranking/{leagueId}/settings',
            'de' => '/de/manage-ranking/{leagueId}/settings',
        ],
        name: 'ranking_settings',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $league = $this->editable($leagueId);
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);
        $seriesId = $league->series?->id->toString();
        $organizationId = $league->organization?->id->toString();
        $home = $seriesId !== null ? LeagueHomeChoice::SERIES . ':' . $seriesId : LeagueHomeChoice::ORGANIZATION . ':' . $organizationId;
        $stored = $league->rankingRules();
        $rounds = $this->getRankingRounds->ofLeague($league->id->toString());
        $data = RankingSettingsFormData::fromRules($stored, $this->ruleBook);
        $data->name = $league->name;
        $data->slug = $league->slug;
        $data->description = $league->description;
        $data->home = $home;
        $data->rounds = array_map(strval(...), array_keys(array_filter($rounds, static fn (RankingRound $round): bool => $round->leftOut === false)));
        $form = $this->createForm(RankingSettingsFormType::class, $data, [
            'homes' => $this->getLeagueHomeChoices->forPlayer($playerId, $seriesId, $organizationId),
            'rounds' => $rounds,
            'action' => $this->generateUrl('ranking_settings', ['leagueId' => $leagueId]),
        ]);
        $form->handleRequest($request);
        $preview = null;
        $todo = $this->getRankingToDo->of($league->id->toString());
        $words = $this->rulesInWords->of($stored, $todo->importedLines > 0, $todo->rounds > 0);

        if ($form->isSubmitted() && $form->isValid()) {
            $leftOut = $this->leftOut($league, $rounds, $data->rounds);

            try {
                $rules = $this->ruleBook->validate($data->rules());

                if ($request->request->has('preview')) {
                    $head = $this->getLeaguePublicHead->byId($league->id->toString());
                    assert($head->ranking !== null);
                    $preview = $this->previewer->of($league, $rules, $leftOut, $this->rankingReader->today($head->ranking));
                    $words = $this->rulesInWords->of($rules, $todo->importedLines > 0, $todo->rounds > 0);
                } else {
                    $slug = trim((string) $data->slug);
                    $this->change(new EditRanking($leagueId, $data->name ?? '', $data->description, $rules, $leftOut, $slug !== '' ? $slug : null), $leagueId, null);

                    if ($data->home !== $home) {
                        $to = LeagueHomeChoice::parse($data->home);
                        assert($to !== null);
                        $this->change(new MoveLeagueHome(
                            leagueId: $leagueId,
                            seriesId: $to[0] === LeagueHomeChoice::SERIES ? $to[1] : null,
                            organizationId: $to[0] === LeagueHomeChoice::ORGANIZATION ? $to[1] : null,
                            actingPlayerId: $playerId,
                        ), $leagueId, null);
                    }

                    $this->addFlash('success', $this->translator->trans('league_manage.flash.saved'));

                    return $this->to('ranking_settings', $leagueId);
                }
            } catch (LeagueSlugTaken) {
                $form->get('slug')->addError(new FormError($this->translator->trans('league_ranking.errors.slug_taken')));
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (InvalidLeagueRules $refused) {
                $this->fieldOf($form, $refused->field, $data)->addError(new FormError($this->whatWorks($refused->field, $data)));
            } catch (LeagueAccessDenied | LeagueHomeInvalid) {
                // The rest is saved already - only the move was refused
                $form->get('home')->addError(new FormError($this->translator->trans('league_ranking.form.home_move_refused')));
            }
        }

        return $this->page('settings.html.twig', $league, [
            'form' => $form->createView(),
            'refused' => $form->isSubmitted() && $form->isValid() === false,
            'rounds' => $rounds,
            'words' => $words,
            'preview' => $preview,
            'preview_words' => $this->ruleBook->resolve($preview !== null ? $data->rules() : $stored)->words(),
            'imports' => $this->rankings->imports($league),
        ], $form->isSubmitted() && ($preview !== null || $form->isValid() === false) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * Every round the organiser left out: the ones not ticked, and those left out that are not on the page now (taken
     * back, or of an event that is a draft again).
     *
     * @param array<string, RankingRound> $offered
     * @param list<string> $ticked
     *
     * @return list<string>
     */
    private function leftOut(League $league, array $offered, array $ticked): array
    {
        $leftOut = array_map(strval(...), array_keys(array_diff_key($offered, array_flip($ticked))));

        foreach ($this->rankings->leftOutRounds($league) as $round) {
            $roundId = $round->round->id->toString();

            if (!isset($offered[$roundId])) {
                $leftOut[] = $roundId;
            }
        }

        return $leftOut;
    }

    /**
     * "Choose a number from 1 to 120" - of the number that was refused, when it has such limits.
     */
    private function whatWorks(string $field, RankingSettingsFormData $data): string
    {
        [$family, $name] = [...explode('.', $field, 2), ''];
        $rule = match ($family) {
            RankingRules::SCORING => $this->ruleBook->scorings()[$data->scoring ?? ''] ?? null,
            RankingRules::PERIOD => $this->ruleBook->periods()[$data->period ?? ''] ?? null,
            default => null,
        };
        $param = array_find($rule?->paramsSchema() ?? [], static fn (LeagueRuleParam $param): bool => $param->name === $name);

        return $param !== null && $param->max > $param->min
            ? $this->translator->trans('league_ranking.errors.rule_range', ['%min%' => $param->min, '%max%' => $param->max])
            : $this->translator->trans('league_ranking.errors.rule');
    }

    /**
     * @param FormInterface<covariant mixed> $form
     *
     * @return FormInterface<covariant mixed>
     */
    private function fieldOf(FormInterface $form, string $field, RankingSettingsFormData $data): FormInterface
    {
        $parts = explode('.', $field, 2);
        $family = $parts[0];
        $param = $parts[1] ?? null;
        $key = $family === 'scoring' ? $data->scoring : ($family === 'period' ? $data->period : null);

        if ($key === null || $param === null || $form->has($family . 'Params') === false) {
            return match (true) {
                $param === 'n' => $form->get('best'),
                $param === 'minWeeks' => $form->get('needed'),
                $form->has($family) => $form->get($family),
                default => $form,
            };
        }

        $params = $form->get($family . 'Params')->get($key);

        return $params->has($param) ? $params->get($param) : $params;
    }
}
