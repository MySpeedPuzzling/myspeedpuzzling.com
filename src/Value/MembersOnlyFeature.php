<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What stands behind a members-only lock ("a look through the glass", templates/members_only/_glass.html.twig,
 * docs/features/membership-page.md "How a lock looks"): its words and the made-up shape behind the blur. A page names the
 * feature and nothing else, so no value of a player can get into a lock.
 */
enum MembersOnlyFeature: string
{
    case Prediction = 'prediction';
    case PuzzleTimes = 'puzzle_times';
    case OwnTries = 'own_tries';
    case ResultTries = 'result_tries';
    case AverageTime = 'average_time';
    case EventTimes = 'event_times';
    case ComparisonCharts = 'comparison_charts';
    case PuzzleInsights = 'puzzle_insights';
    case StopwatchRank = 'stopwatch_rank';
    case ActivityStatistics = 'activity_statistics';
    case DifficultyRanking = 'difficulty_ranking';

    /** In place of a form: to lend or borrow a puzzle, to offer one */
    case Lending = 'lending';
    case SellSwap = 'sell_swap';

    /** In place of the scanner for many boxes */
    case Multiscan = 'multiscan';

    /** One's own achievements */
    case Achievements = 'achievements';

    /** In place of the field for a comment under a feature request */
    case RequestComment = 'request_comment';

    /** The page after a saved result: a solo time of the viewer, of somebody else, a pair's or team's with and without them. */
    case RecapSolo = 'recap_solo';
    case RecapSoloOther = 'recap_solo_other';
    case RecapGroup = 'recap_group';
    case RecapGroupOther = 'recap_group_other';

    public function titleKey(): string
    {
        return match ($this) {
            self::ActivityStatistics => 'activity_calendar.stats_locked_title',
            self::RecapSolo, self::RecapGroup => 'result_page.locked.title',
            self::Lending, self::SellSwap, self::Achievements => "membership.benefits.items.{$this->value}.title",
            self::Multiscan => 'multiscan.teaser.title',
            self::RequestComment => 'feature_requests.add_comment_button',
            self::RecapSoloOther, self::RecapGroupOther => 'result_page.locked.title_other',
            default => "members_only.{$this->value}.title",
        };
    }

    public function textKey(): string
    {
        return match ($this) {
            self::ActivityStatistics => 'activity_calendar.stats_locked_text',
            self::ComparisonCharts => 'comparison.charts_locked.inside',
            self::Lending, self::SellSwap, self::Achievements => "membership.benefits.items.{$this->value}.text",
            self::Multiscan => 'multiscan.teaser.text',
            self::RequestComment => 'feature_requests.comment_members_only',
            self::RecapSolo, self::RecapSoloOther => 'result_page.locked.solo',
            self::RecapGroup, self::RecapGroupOther => 'result_page.locked.group',
            default => "members_only.{$this->value}.text",
        };
    }

    public function preview(): MembersOnlyPreview
    {
        return match ($this) {
            self::Prediction, self::RecapSolo, self::RecapSoloOther, self::RecapGroup, self::RecapGroupOther => MembersOnlyPreview::Zones,
            self::PuzzleTimes, self::EventTimes => MembersOnlyPreview::Histogram,
            self::OwnTries, self::ResultTries, self::AverageTime, self::ComparisonCharts => MembersOnlyPreview::Line,
            self::PuzzleInsights => MembersOnlyPreview::Traits,
            self::StopwatchRank, self::DifficultyRanking, self::Achievements => MembersOnlyPreview::Rank,
            self::RequestComment => MembersOnlyPreview::Words,
            self::ActivityStatistics => MembersOnlyPreview::Heat,
            self::Lending, self::Multiscan => MembersOnlyPreview::Loans,
            self::SellSwap => MembersOnlyPreview::Offers,
        };
    }
}
