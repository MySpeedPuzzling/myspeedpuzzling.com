<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * An organiser may hide a participant's name from the public (docs/features/competitions-management/hidden-names.md). Every
 * file whose SQL reads a participant's name either asks who is hidden or says here why its readers may see the name. It looks at
 * whole files: a second statement in a file that asks already is not told apart, nor is a name read from the entity. What the
 * pages then show is ParticipantNamesCanaryTest's - a new public surface goes in there.
 */
final class HiddenNamesCoverageTest extends TestCase
{
    private const string ORGANISER = 'Organiser, judge or results desk tooling: they always see the real name.';
    private const string PRINTED = 'Name tags and table signs the organiser prints.';
    private const string OWN = 'The person\'s own page, or that of their own pair or team.';
    private const string PROOF = 'The personal link the organiser gave to that very person.';
    private const string NOT_SHOWN = 'The name only orders, matches or goes into a hash - it leaves the statement for nobody.';

    private const array SEES_THE_NAME = [
        'Query/GetChangedRegistrationAnswers.php' => self::ORGANISER,
        'Query/GetCompetitionLineupTags.php' => self::PRINTED,
        'Query/GetCompetitionNameTags.php' => self::PRINTED,
        'Query/GetGuestClaims.php' => 'The names the viewer themself is on events\' lists by, to find the results that may be theirs.',
        'Query/GetGuestRegistration.php' => self::OWN,
        'Query/GetLeagueLinkParticipants.php' => self::ORGANISER,
        'Query/GetLeagueParticipantNames.php' => self::ORGANISER,
        'Query/GetLeagueRoundEntries.php' => self::ORGANISER,
        'Query/GetLeagueTeamLinks.php' => self::ORGANISER,
        'Query/GetLiveResultsEntrant.php' => self::ORGANISER,
        'Query/GetLiveResultsEventPeople.php' => self::ORGANISER,
        'Query/GetOnlineGiveawayPool.php' => self::ORGANISER,
        'Query/GetOnlineHostMessages.php' => self::ORGANISER,
        'Query/GetOnlineLinks.php' => self::ORGANISER,
        'Query/GetOnlineLiveParticipants.php' => self::ORGANISER,
        'Query/GetOnlineReviewData.php' => self::ORGANISER,
        'Query/GetOnlineTeamMembers.php' => self::OWN,
        'Query/GetParticipantClaimInvitation.php' => self::PROOF,
        'Query/GetParticipantClaimLinks.php' => self::ORGANISER,
        'Query/GetParticipantClaimPage.php' => self::PROOF,
        'Query/GetParticipantImportStateVersion.php' => self::NOT_SHOWN,
        'Query/GetParticipantLinkSuggestions.php' => self::ORGANISER,
        'Query/GetParticipantNamesSettings.php' => self::ORGANISER,
        'Query/GetParticipantOnlineMedia.php' => 'The internal API and the deletion of somebody\'s online media: admins only.',
        'Query/GetParticipantsToConfirm.php' => self::ORGANISER,
        'Query/GetOwnWholeTeams.php' => self::OWN,
        'Query/GetPartnersAtEvent.php' => self::OWN,
        'Query/GetPlacesOfName.php' => 'Where a name is stored, for the admin who deletes it for good.',
        'Query/GetRankingEvidence.php' => self::ORGANISER,
        'Query/GetRoundEntryTags.php' => self::PRINTED,
        'Query/GetRoundRegistrations.php' => self::ORGANISER,
        'Query/GetRoundResultEntries.php' => self::ORGANISER,
        'Query/GetStudioInvites.php' => self::ORGANISER,
        'Query/GetTeamPlacesToTake.php' => self::PROOF,
        'Query/GetTimeProposals.php' => self::ORGANISER . ' And the competitor\'s own proposal.',
        'Query/GetVenueAttendance.php' => self::ORGANISER,
        'Query/GetVenueFormPlacements.php' => self::ORGANISER,
        'Query/GetVenueNameCandidates.php' => self::ORGANISER,
        'Query/GetVenueReplacement.php' => self::ORGANISER . ' And the substitute\'s own check-in.',
        'Query/OnlineTeamEntrants.php' => self::NOT_SHOWN,
        'Services/AnswerReminders.php' => 'The reminder mailed to that very person.',
        'Services/ParticipantLinking/ParticipantLinksOfDeletedAccount.php' => 'The log of links when an account is deleted - admins only.',
    ];

    public function testEveryStatementReadingAParticipantsNameKnowsWhoIsHidden(): void
    {
        $undecided = [];
        $stale = self::SEES_THE_NAME;
        $source = __DIR__ . '/../src/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            assert($file instanceof \SplFileInfo);

            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (self::readsAParticipantsName($code) === false) {
                continue;
            }

            $path = substr($file->getPathname(), strlen($source));
            $isDecided = isset(self::SEES_THE_NAME[$path]);
            unset($stale[$path]);

            if ($isDecided === false && preg_match('/sqlIsHidden\(|name_hidden_at/', $code) !== 1) {
                $undecided[] = $path;
            }
        }

        sort($undecided);
        self::assertSame([], $undecided, 'These read a participant\'s name without asking GetPublicParticipantNames::sqlIsHidden(), and do not say why they may.');
        self::assertSame([], array_keys($stale), 'Listed, but gone or without a participant\'s name.');
    }

    private static function readsAParticipantsName(string $code): bool
    {
        preg_match_all('/\b(?:FROM|JOIN)\s+competition_participant\b(?:\s+AS\b)?(?:\s+(?!WHERE\b|ON\b|SET\b)([a-z_0-9]+))?/', $code, $tables);

        return array_any(
            array_unique($tables[1]),
            static fn (string $alias): bool => preg_match('/\b' . ($alias !== '' ? $alias : 'competition_participant') . '\.name\b/', $code) === 1,
        );
    }
}
