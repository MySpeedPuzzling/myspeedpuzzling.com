<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Twig\Environment;

/**
 * The notice on a page (templates/_notice.html.twig, DESIGN.md "The One Notice Rule"): every kind has its look, only a tip can
 * be closed, and no page builds a coloured box of its own again.
 */
final class NoticeTest extends WebTestCase
{
    /**
     * Pages that still show Bootstrap's coloured box. The list only gets shorter: a page leaves it when its box becomes a
     * notice (a name that is no longer needed breaks nothing).
     */
    private const array STILL_ALERTS = [
        '_auth_check_email.html.twig',
        '_competition_registration_confirm.html.twig',
        '_copuzzler_picker.html.twig',
        '_email_undeliverable_banner.html.twig',
        '_email_unverified_banner.html.twig',
        '_event_attendance.html.twig',
        '_event_claim_card.html.twig',
        '_event_registration_card.html.twig',
        '_in_app_browser_notice.html.twig',
        '_login_failure_helper.html.twig',
        '_social_login_buttons.html.twig',
        '_solving_time_form.html.twig',
        '_unfinished_result_fields.html.twig',
        'account/_store_subscription_deletion_notice.html.twig',
        'account_deleted.html.twig',
        'account_deleted_other_account.html.twig',
        'account_deletion_confirm.html.twig',
        'account_deletion_dead_link.html.twig',
        'account_deletion_other_account.html.twig',
        'added_tracking_recap.html.twig',
        'admin/_escalation.html.twig',
        'admin/_moderation_presence.html.twig',
        'admin/_picture_proposal_card.html.twig',
        'admin/_puzzle_change_request_outcome.html.twig',
        'admin/api_usage.html.twig',
        'admin/apps.html.twig',
        'admin/box_text_mismatches.html.twig',
        'admin/competition_approvals.html.twig',
        'admin/escalations.html.twig',
        'admin/moderation/dashboard.html.twig',
        'admin/moderation/user_history.html.twig',
        'admin/puzzle_approval_detail.html.twig',
        'admin/puzzle_approvals.html.twig',
        'admin/puzzle_box_card.html.twig',
        'admin/puzzle_box_edit.html.twig',
        'admin/puzzle_boxes.html.twig',
        'admin/puzzle_change_request_detail.html.twig',
        'admin/puzzle_change_request_pictures.html.twig',
        'admin/puzzle_change_requests.html.twig',
        'admin/puzzle_edit.html.twig',
        'admin/puzzle_merge_request_detail.html.twig',
        'admin/puzzle_merge_requests.html.twig',
        'admin/referral_detail.html.twig',
        'admin/referrals.html.twig',
        'admin/store_subscriptions/detail.html.twig',
        'admin/suspicious_times/_case_card.html.twig',
        'admin/suspicious_times/_decision_log.html.twig',
        'admin/suspicious_times/queue.html.twig',
        'admin/unknown_barcodes.html.twig',
        'admin/vouchers.html.twig',
        'affiliate_dashboard.html.twig',
        'base.html.twig',
        'borrow_requests/ask_sheet_modal.html.twig',
        'borrow_requests/emails_unsubscribe.html.twig',
        'choose_registration_rounds.html.twig',
        'claim_voucher.html.twig',
        'collection_sharing/page.html.twig',
        'collections/add.html.twig',
        'collections/detail.html.twig',
        'collections/modal.html.twig',
        'collections/move.html.twig',
        'collections/move_modal.html.twig',
        'collections/selected_lend_modal.html.twig',
        'collections/selected_move_modal.html.twig',
        'collections/selected_remove_modal.html.twig',
        'comparison_entry/_added_flash.html.twig',
        'compete/_in_app_notice.html.twig',
        'competition/_participant_import_plan.html.twig',
        'competition/_start_time_hint.html.twig',
        'competition/participant_import_preview.html.twig',
        'competition_toolkit/_display_spotlight_picker.html.twig',
        'competition_toolkit/_stopwatch_reveal.html.twig',
        'competition_toolkit/display_control.html.twig',
        'competition_toolkit/display_editor.html.twig',
        'competitor_page/list.html.twig',
        'components/BorrowPuzzleForm.html.twig',
        'components/Comparison.html.twig',
        'components/LendPuzzleForm.html.twig',
        'components/MultiscanTray.html.twig',
        'components/PassLentPuzzleForm.html.twig',
        'components/PuzzleSearch.html.twig',
        'components/XpRevealInvite.html.twig',
        'copy_photos/_photos.html.twig',
        'data_import/_adding_live.html.twig',
        'data_import/_chooser.html.twig',
        'data_import/_person.html.twig',
        'data_import/_pile.html.twig',
        'data_import/_pile_choose.html.twig',
        'data_import/_pile_list.html.twig',
        'data_import/_pile_not_found.html.twig',
        'data_import/_pile_probably.html.twig',
        'data_import/_places_taken.html.twig',
        'data_import/_puzzles_answer.stream.html.twig',
        'data_import/_saved_notice.html.twig',
        'data_import/_to_fix.stream.html.twig',
        'data_import/_to_fix_all_no_time.html.twig',
        'data_import/_to_fix_count.html.twig',
        'data_import/_to_fix_group.html.twig',
        'data_import/_to_fix_left_out.html.twig',
        'data_import/add.html.twig',
        'data_import/add_times.html.twig',
        'data_import/detail.html.twig',
        'data_import/emails_unsubscribe.html.twig',
        'data_import/group_answer.html.twig',
        'data_import/layouts.html.twig',
        'data_import/new.html.twig',
        'data_import/not_added_times.html.twig',
        'data_import/people.html.twig',
        'data_import/puzzles.html.twig',
        'data_import/row.html.twig',
        'data_import/sheet.html.twig',
        'data_import/sheet_rows.html.twig',
        'digest_emails/unsubscribe.html.twig',
        'duplicate_check/_notice.html.twig',
        'edit-time.html.twig',
        'event_collection/selected_modal.html.twig',
        'event_parts/_round_results_inline.html.twig',
        'event_photos/page.html.twig',
        'event_result_claim/_error.html.twig',
        'fair-use-policy.html.twig',
        'feature_request/create.html.twig',
        'feature_request/detail.html.twig',
        'feature_request_emails/unsubscribe.html.twig',
        'first_try/_notice.html.twig',
        'for-developers.html.twig',
        'gallery/_form.html.twig',
        'gallery/manage.html.twig',
        'gallery/page.html.twig',
        'gallery_sharing/page.html.twig',
        'join_competition.html.twig',
        'karma/history.html.twig',
        'lend-borrow/borrow.html.twig',
        'lend-borrow/lend.html.twig',
        'listing_requests/ask_sheet_modal.html.twig',
        'listing_requests/emails_unsubscribe.html.twig',
        'live_results/live_results.html.twig',
        'login.html.twig',
        'manage_page_sections.html.twig',
        'marketplace/index.html.twig',
        'membership/_store_notices.html.twig',
        'membership/_subscription_plans.html.twig',
        'membership/native.html.twig',
        'membership/native_store.html.twig',
        'my_data/_puzzle_row_form.html.twig',
        'my_data/_result_row_form.html.twig',
        'my_data/_who_solved_modal.html.twig',
        'my_fields/_manage.html.twig',
        'my_fields/_panel_flashes.html.twig',
        'my_fields/_values_form.html.twig',
        'my_fields/set_on_selected_modal.html.twig',
        'native/welcome.html.twig',
        'newsletter/_signup_step_form.html.twig',
        'newsletter/check-inbox.html.twig',
        'newsletter/confirmed.html.twig',
        'newsletter/email-preferences.html.twig',
        'newsletter/invalid-token.html.twig',
        'newsletter/unsubscribed.html.twig',
        'oauth2/claim-credentials.html.twig',
        'official_results/_advance_dialog.html.twig',
        'online_advance/ask.html.twig',
        'online_advance/wait.html.twig',
        'online_join/_partners.html.twig',
        'online_join/page.html.twig',
        'online_rounds/control.html.twig',
        'online_rounds/review.html.twig',
        'online_rounds/studio.html.twig',
        'online_stage/page.html.twig',
        'online_timelapse/watch.html.twig',
        'online_venue/page.html.twig',
        'online_venue/send_time.html.twig',
        'online_venue/waiting.html.twig',
        'organization_collection/attach.html.twig',
        'organization_collection/lend_modal.html.twig',
        'organization_collection/manage.html.twig',
        'pairs_and_teams/guest_claim_preview.html.twig',
        'pairs_and_teams/guest_claims.html.twig',
        'pairs_and_teams/guest_link.html.twig',
        'pairs_and_teams/index.html.twig',
        'participant_claim/invitations_refuse.html.twig',
        'participant_claim/page.html.twig',
        'participants_sheet/_setup_checklist.html.twig',
        'participants_sheet/page.html.twig',
        'partner_finder/emails_unsubscribe.html.twig',
        'player_achievements_hidden.html.twig',
        'player_profile.html.twig',
        'private_profile/viewers.html.twig',
        'puzzle-report/_report_duplicate_form.html.twig',
        'puzzle-report/_same_box_form.html.twig',
        'puzzle_add.html.twig',
        'puzzle_detail.html.twig',
        'puzzle_picker/_filters_modal.html.twig',
        'puzzle_qa/_form_body.html.twig',
        'puzzle_selection/add_to_collection_modal.html.twig',
        'puzzle_selection/confirm_modal.html.twig',
        'puzzle_selection/mark_solved_modal.html.twig',
        'rating/player_ratings.html.twig',
        'rating/player_ratings_modal.html.twig',
        'request_password_reset.html.twig',
        'result_emails/unsubscribe.html.twig',
        'results_import/confirm.html.twig',
        'results_import/event.html.twig',
        'results_import/page.html.twig',
        'review_results/_suspicious_times.html.twig',
        'review_results/index.html.twig',
        'round_results.html.twig',
        'seating/_table_labels.html.twig',
        'secret_puzzle/_not_revealed_yet_frame.html.twig',
        'sell-swap/_borrow_asks.html.twig',
        'sell-swap/_edit_settings_modal.html.twig',
        'sell-swap/_mark_sold_form.html.twig',
        'sell-swap/add_item.html.twig',
        'sell-swap/detail.html.twig',
        'sell-swap/edit_settings.html.twig',
        'sell-swap/modal.html.twig',
        'sign_in_link.html.twig',
        'sign_in_link_sent.html.twig',
        'solved_puzzles/detail.html.twig',
        'stopwatch.html.twig',
        'suspicious_time/_form_notice.html.twig',
        'two_factor/manage.html.twig',
        'unsolved_puzzles/detail.html.twig',
        'verify_email.html.twig',
        'wishlist/_availability_banner.html.twig',
        'wishlist/detail.html.twig',
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function kinds(): iterable
    {
        yield 'problem' => ['problem', 'bi-exclamation-octagon'];
        yield 'waiting' => ['waiting', 'bi-exclamation-triangle'];
        yield 'info' => ['info', 'own-icon'];
        yield 'done' => ['done', 'bi-check-lg'];
        yield 'tip' => ['tip', 'own-icon'];
    }

    #[DataProvider('kinds')]
    public function testEveryKindHasItsLook(string $kind, string $icon): void
    {
        $notice = $this->notice(['kind' => $kind, 'title' => 'Tom & <b>Jerry</b>', 'text' => 'a <i>word</i>', 'hint' => 'feature_requests_intro']);

        self::assertStringContainsString('is-' . $kind, (string) $notice->attr('class'));
        self::assertCount(1, $notice->filter('.notice-icon[aria-hidden="true"] .' . $icon));
        self::assertSame('Tom & <b>Jerry</b>', $notice->filter('.notice-title')->text());
        self::assertSame('a <i>word</i>', $notice->filter('.notice-title + p')->text());
        self::assertCount(0, $notice->filter('.notice-actions'));
        self::assertCount(0, $notice->filter('.notice-close'), 'Nobody is signed in: closing it could not be remembered');
    }

    public function testOneButtonAndOneQuietLink(): void
    {
        $notice = $this->notice([
            'kind' => 'waiting',
            'text' => 'Something waits',
            'button' => ['url' => '/a?b=1&c=2', 'label' => 'Do <it>'],
            'link' => ['url' => '/later', 'label' => 'Later'],
            'inside' => true,
            'testid' => 'the-notice',
        ]);

        self::assertSame('the-notice', $notice->attr('data-testid'));
        self::assertStringContainsString('is-inside', (string) $notice->attr('class'));
        self::assertSame('/a?b=1&c=2', $notice->filter('.notice-actions > .notice-button')->attr('href'));
        self::assertSame('Do <it>', $notice->filter('.notice-button')->text());
        self::assertSame('/later', $notice->filter('.notice-button + .notice-link')->attr('href'));
        self::assertCount(0, $notice->filter('.is-link-only'));

        self::assertCount(1, $this->notice(['text' => 'x', 'link' => ['url' => '/', 'label' => 'y']])->filter('.is-link-only'));
    }

    public function testOnlyATipIsClosedAndStaysClosed(): void
    {
        $browser = self::createClient();
        $guest = $browser->request('GET', '/en/feature-requests')->filter('.notice.is-tip');
        self::assertCount(1, $guest);
        self::assertCount(0, $guest->filter('.notice-close'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $tip = $browser->request('GET', '/en/feature-requests')->filter('.notice.is-tip');
        self::assertSame('Close', $tip->filter('button.notice-close')->attr('aria-label'));
        self::assertSame('dismiss-hint', $tip->attr('data-controller'));

        $browser->request('POST', (string) $tip->attr('data-dismiss-hint-url-value'), ['type' => $tip->attr('data-dismiss-hint-type-value')]);
        self::assertResponseStatusCodeSame(204);
        self::assertCount(0, $browser->request('GET', '/en/feature-requests')->filter('.notice.is-tip'));
    }

    /** A page's own `title` or `text` would end up in the notice. */
    public function testANoticeGetsOnlyWhatItIsGiven(): void
    {
        $uses = 0;

        foreach ($this->templates()->contains("'_notice.html.twig'") as $template) {
            preg_match_all('~(?:include\(|\{% embed )\'_notice\.html\.twig\'.*?(?:\}\}\n|%\})~s', $template->getContents(), $calls);

            foreach ($calls[0] as $call) {
                $uses++;
                self::assertMatchesRegularExpression('~with_context = false\) \}\}|\} only %\}~', $call, $template->getRelativePathname());
            }
        }

        self::assertGreaterThan(3, $uses);
    }

    public function testNoPageBuildsAColouredBoxOfItsOwn(): void
    {
        $scanned = 0;
        $alerts = [];

        foreach ($this->templates() as $template) {
            $scanned++;

            if (preg_match('~class="[^"]*(?<![\w-])alert(?![\w-])~', $template->getContents()) === 1) {
                $alerts[] = $template->getRelativePathname();
            }
        }

        self::assertGreaterThan(500, $scanned);
        self::assertSame([], array_values(array_diff($alerts, self::STILL_ALERTS)), 'Use templates/_notice.html.twig instead of class="alert"');
    }

    private function templates(): Finder
    {
        return Finder::create()->files()->in(__DIR__ . '/../templates')->name('*.twig');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function notice(array $context): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render('_notice.html.twig', $context))->filter('.notice');
    }
}
