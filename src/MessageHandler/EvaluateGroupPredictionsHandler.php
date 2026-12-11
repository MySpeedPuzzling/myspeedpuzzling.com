<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\EvaluateGroupPredictions;
use SpeedPuzzling\Web\Query\GetGroupLivePredictions;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionEvaluator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSetLoader;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Read only: loads every pair/team result once, then per cut and variant fits the model before the cut and scores
 * everything after it (with --live also next to v1's stored live rows on the same results).
 */
#[AsMessageHandler]
readonly final class EvaluateGroupPredictionsHandler
{
    public function __construct(
        private GroupResultSetLoader $loader,
        private PredictionModelParametersProvider $parametersProvider,
        private GetGroupLivePredictions $getGroupLivePredictions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{splits: array<string, array<string, array{parameters: array<string, mixed>, groups: array<string, array<string, null|int|float>>, reliability: array<string, array<string, null|int|float>>, live: array<string, array<string, null|int|float>>}>>, seconds: array{load: float, fit_and_score: float}}
     */
    public function __invoke(EvaluateGroupPredictions $message): array
    {
        $startedAt = microtime(true);
        $set = $this->loader->load($this->clock->now());
        $live = $message->live ? $this->getGroupLivePredictions->byTime(1) : null;
        $loaded = microtime(true);
        $tau = $this->parametersProvider->current()->tau;
        $evaluator = new GroupPredictionEvaluator();
        $single = count($message->fitBefore) === 1 && count($message->variants) === 1;
        $splits = [];

        foreach ($message->fitBefore as $cut) {
            foreach ($message->variants as $spec) {
                $variant = GroupPredictionEvaluator::variant($spec, $message->off);
                $result = $evaluator->evaluate(
                    $set,
                    (float) $cut->getTimestamp(),
                    $message->until !== null ? (float) $message->until->getTimestamp() : null,
                    $tau,
                    $variant['off'],
                    $variant['version'],
                    $live,
                    reliability: $single,
                );
                $splits[$cut->format('Y-m-d')][$spec] = ['parameters' => $result['parameters']->toArray()] + $result;
                unset($result);
                gc_collect_cycles();
            }
        }

        return ['splits' => $splits, 'seconds' => ['load' => round($loaded - $startedAt, 1), 'fit_and_score' => round(microtime(true) - $loaded, 1)]];
    }
}
