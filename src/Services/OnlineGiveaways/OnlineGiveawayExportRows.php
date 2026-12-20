<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineGiveaways;

use DateTimeZone;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The "Giveaways" sheet of the results desk's XLSX (docs/features/online-competitions/venue-parts.md §6 "Steps" 5): one
 * row per draw of the event's giveaways, removed ones too (history), in draw order - giveaway, order, name, e-mail, prize,
 * how it was chosen, drawn at, of how many people, replaced. Hosts only (the export's own COMPETITION_EDIT). Header
 * first; an empty list when the event has no draw, so the export keeps its one sheet.
 */
readonly final class OnlineGiveawayExportRows
{
    public function __construct(
        private OnlineGiveawayRepository $repository,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return list<list<null|int|string>>
     */
    public function ofCompetition(string $competitionId, string $timezone): array
    {
        $zone = new DateTimeZone($timezone);
        $rows = [];

        foreach ($this->repository->ofCompetition($competitionId) as $giveaway) {
            foreach ($this->repository->winnersOf($giveaway) as $winner) {
                $rows[] = [
                    $giveaway->title . ($giveaway->isRemoved() ? ' (' . $this->translator->trans('online_giveaways.export.removed') . ')' : ''),
                    $winner->drawOrder,
                    $winner->participant->name,
                    $winner->participant->email,
                    $winner->prize?->label,
                    $winner->choice !== null ? $this->translator->trans('online_giveaways.export.choice.' . $winner->choice->value) : null,
                    $winner->drawnAt->setTimezone($zone)->format('Y-m-d H:i'),
                    $winner->poolSize,
                    $winner->replacedAt?->setTimezone($zone)->format('Y-m-d H:i'),
                ];
            }
        }

        if ($rows === []) {
            return [];
        }

        return [[
            $this->translator->trans('online_giveaways.export.giveaway'),
            $this->translator->trans('online_giveaways.export.order'),
            $this->translator->trans('online_giveaways.export.name'),
            $this->translator->trans('online_giveaways.export.email'),
            $this->translator->trans('online_giveaways.export.prize'),
            $this->translator->trans('online_giveaways.export.chosen'),
            $this->translator->trans('online_giveaways.export.drawn_at'),
            $this->translator->trans('online_giveaways.export.pool_size'),
            $this->translator->trans('online_giveaways.export.replaced_at'),
        ], ...$rows];
    }
}
