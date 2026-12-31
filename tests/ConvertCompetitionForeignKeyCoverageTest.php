<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * `ConvertCompetitionToSeries` with `keepAsEdition: false` deletes the competition row (docs/features/events-page/
 * high-frequency-series.md "The conversion tool", P13). A table it forgets either fails every such conversion of an
 * event with rows in it (no cascade) or loses those rows silently (cascade). So every foreign key to `competition` is
 * listed here with what the conversion does with its rows, and a new one fails until somebody decides.
 */
final class ConvertCompetitionForeignKeyCoverageTest extends KernelTestCase
{
    private const string MOVED = 'moved to the series';
    private const string REFUSED = 'refused - CompetitionNotConvertible names it, nothing changes';
    private const string DELETED = 'deleted by the handler';
    private const string REPOINTED = 'repointed to the series';
    private const string CASCADES = 'cascades with the competition';
    private const string DETACHED = 'set null - the row stays and knows its event is gone';

    private const array WHAT_THE_CONVERSION_DOES = [
        // Its maintainers become the series' maintainers first; the links go with the competition
        'competition_maintainer.competition_id' => self::CASCADES,
        // Advancement steps (competition toolkit A8) connect the event's rounds - an event with rounds is refused
        // (SeriesConversionBlocker::Rounds), and a step without rounds is never kept, so none is ever there to go
        'competition_advancement_step.competition_id' => self::CASCADES,
        // Timer screens and stream overlays (competition toolkit) - SeriesConversionBlocker::Displays (their designs,
        // pictures and links would cascade away)
        'competition_display.competition_id' => self::REFUSED,
        // The live control's message of the displays (competition toolkit v2 L1) - live state of the event's displays,
        // nothing worth keeping: goes with the event (an event with displays is refused anyway)
        'competition_display_control.competition_id' => self::CASCADES,
        // SeriesConversionBlocker::PageSections
        'competition_page_section.competition_id' => self::REFUSED,
        // Divisions (shared-puzzles-and-divisions.md D1) are the event's list for its rounds - an event with rounds is
        // refused (SeriesConversionBlocker::Rounds), so only a list nobody uses goes with it
        'competition_division.competition_id' => self::CASCADES,
        // SeriesConversionBlocker::Participants unless dropParticipants - then deleted (removed ones always)
        'competition_participant.competition_id' => self::DELETED,
        // The organiser's own questions of its registration (competitions-management/registration.md "Own questions"): an event
        // with participants converts only with dropParticipants, so the questions belong to a registration that goes, and the
        // answers cascade with the participants. Kept as an edition (the web button) the event keeps all of it
        'competition_registration_question.competition_id' => self::CASCADES,
        // "This is not me" of somebody named there (registration.md "Named as a teammate"): about the answers, and goes with them. Kept as
        // an edition the event keeps it
        'competition_registration_name_declined.competition_id' => self::CASCADES,
        // Which organiser last looked for changed answers, and when: worth nothing without the answers. Kept as an edition the event
        // keeps it, and with it what counts as new for them
        'competition_registration_look.competition_id' => self::CASCADES,
        // SeriesConversionBlocker::Referees
        'competition_referee.competition_id' => self::REFUSED,
        // SeriesConversionBlocker::Rounds (and with them OfficialResults)
        'competition_round.competition_id' => self::REFUSED,
        // Standings (competition toolkit A6) sum the event's rounds - an event with rounds is refused
        // (SeriesConversionBlocker::Rounds), so only an empty standing of a round-less event goes with it
        'competition_standing.competition_id' => self::CASCADES,
        // What each participant was last told of the time, the place and their table (docs/features/event-changed.md): an event with
        // participants converts only with dropParticipants - nobody is left to tell
        'event_as_told.competition_id' => self::CASCADES,
        // The puzzles people bring (docs/features/collections/event-collections.md): the series takes the collection over,
        // its puzzles, people and answers with it
        'event_collection.competition_id' => self::MOVED,
        // Photos uploaded to the event (docs/features/galleries.md §4.6) and the finishes its team hid from Community:
        // they belong to the event. With keepAsEdition the row stays (an edition now), so they stay with it; without
        // it they would go with the row - SeriesConversionBlocker::EventPhotos (either of them)
        'event_photo.competition_id' => self::REFUSED,
        'event_hidden_result.competition_id' => self::REFUSED,
        // An organizer's results sheet tab (docs/features/event-results-import): its event has a round, so the conversion
        // refuses it (SeriesConversionBlocker::Rounds); were it gone, the tab is "detached" and never imports it again
        'event_results_sheet_tab.competition_id' => self::DETACHED,
        // Old addresses that led to the event lead to the series (+ a new row for the event's own address)
        'event_url_redirect.competition_id' => self::REPOINTED,
        // The followers follow the series
        'followed_competition.competition_id' => self::MOVED,
        // Registrations without an account (competitions-management/registration.md "Without an account"): a confirmed one is a
        // participant - an event with participants converts only with dropParticipants, and it cascades with them. A request
        // nobody confirmed yet holds nothing and goes with the event; its link then says that it is not valid
        'guest_registration.competition_id' => self::CASCADES,
        // The live video of an online event (venue.md §2.3): rooms, hosts' ids, bans and voices belong to the event - an event
        // that is converted is an umbrella without online rounds; its rows go with it
        'live_video_ban.competition_id' => self::CASCADES,
        'live_video_host.competition_id' => self::CASCADES,
        'live_video_room.competition_id' => self::CASCADES,
        'live_video_voice.competition_id' => self::CASCADES,
        // An organiser's "new community photos at …" (docs/features/galleries.md §4.8): an event with Community uploads is
        // refused (SeriesConversionBlocker::EventPhotos), so only a notification whose photos are gone goes with it
        'notification.target_competition_id' => self::CASCADES,
        // The online venue's check-ins (docs/features/online-competitions/venue.md §3) are about the event's participants -
        // an event with participants converts only with dropParticipants; its check-ins go with the event
        'online_check_in_request.competition_id' => self::CASCADES,
        // Giveaways of an online event (venue-parts.md §6) draw from the event's participants - an event with participants
        // converts only with dropParticipants, which cascades the winners; a giveaway left goes with the event
        'online_giveaway.competition_id' => self::CASCADES,
        // The stage of an online event (venue-parts.md §3): its days' stages and its slides belong to the event; a converted
        // event is an umbrella without online rounds - they go with it (the slides' files are swept as unreferenced)
        'online_slide.competition_id' => self::CASCADES,
        'online_stage.competition_id' => self::CASCADES,
        'online_stage_settings.competition_id' => self::CASCADES,
        'online_broadcast_seat.competition_id' => self::CASCADES,
        // The lounge of an online event day (venue-parts.md §4): its switches, raised hands and moderation log belong to the
        // event's online rounds, and an event with rounds is refused (SeriesConversionBlocker::Rounds); a row still there
        // goes with the event
        'online_lounge.competition_id' => self::CASCADES,
        'online_lounge_camera.competition_id' => self::CASCADES,
        'online_moderation_action.competition_id' => self::CASCADES,
        'online_raised_hand.competition_id' => self::CASCADES,
        // The lounge's tables of the event's days (F3, venue-parts.md §4 "Tables") and their seats
        'online_table.competition_id' => self::CASCADES,
        // Messages of an online round (venue-parts.md §2) belong to its round, and an event with rounds is refused
        // (SeriesConversionBlocker::Rounds); a row still there goes with the event
        'online_message.competition_id' => self::CASCADES,
        // Participant link requests (participant-linking.md §3.3) are about the event's participants - an event with
        // participants converts only with dropParticipants, and its requests cascade with them (and with the event)
        'participant_link_request.competition_id' => self::CASCADES,
        // The participant sheet's change trail goes with its participants
        'participant_sheet_change_receipt.competition_id' => self::DELETED,
        // Partner finder listings (and their requests) are going-intent like the participants the conversion drops
        'partner_listing.competition_id' => self::CASCADES,
        // Every time becomes a series-level pick of the series (one bulk UPDATE)
        'puzzle_solving_time.competition_id' => self::MOVED,
        // Unofficial results (venue-parts.md §5) belong to an online round, and an event with rounds is refused
        // (SeriesConversionBlocker::Rounds); a row still there goes with the event
        'round_unofficial_result.competition_id' => self::CASCADES,
        // SeriesConversionBlocker::MarketplaceMarks
        'sell_swap_list_item_event.competition_id' => self::REFUSED,
        // "Link my results" waiting for an event to be approved (creation-wizard.md "Backfill") - the conversion is for
        // public events, whose links never wait (applied by the cron once public); a row still there goes with the event
        // and its time stays unlinked
        'waiting_event_link.competition_id' => self::CASCADES,
    ];

    public function testEveryForeignKeyToCompetitionSaysWhatTheConversionDoesWithIt(): void
    {
        self::bootKernel();

        $foreignKeys = self::getContainer()->get(Connection::class)->fetchFirstColumn(<<<SQL
SELECT c.conrelid::regclass::text || '.' || a.attname::text
FROM pg_constraint c
JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
WHERE c.confrelid = 'competition'::regclass AND c.contype = 'f'
ORDER BY 1
SQL);

        $listed = array_keys(self::WHAT_THE_CONVERSION_DOES);
        sort($listed);

        self::assertSame(
            $listed,
            $foreignKeys,
            'A foreign key to competition appeared or went away - decide what ConvertCompetitionToSeriesHandler (keepAsEdition: false) does with its rows and list it here',
        );
    }
}
