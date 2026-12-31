<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantsSheet;

use SpeedPuzzling\Web\FormData\ExcelImportFormData;
use SpeedPuzzling\Web\FormType\ExcelImportFormType;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The participants spreadsheet of an event (docs/features/competitions-management/participants-spreadsheet.md): the
 * People tab and one tab per round, full screen, for the event's organisers. Twig renders the frame - the top bar, the
 * Tools menu, the import dialog, the setup checklist - and embeds the state the state endpoint answers
 * (GetParticipantsSheetState), so the first paint needs no request; the `participants-sheet` Stimulus controller
 * renders the tabs and the grid from it and saves through the sheet's JSON endpoints.
 *
 * Replaced the old participants page and the round teams page (D12) - both redirect here, a validated `?return=`
 * passed on (ReturnQuery).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ParticipantsSheetController extends AbstractController
{
    public const string TAB_PEOPLE = 'people';

    // Generated into URLs whose round the page fills in (`__ROUND__`) - a route's requirement accepts only a UUID
    private const string ROUND_PLACEHOLDER_ID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly GetParticipantsSheetState $getParticipantsSheetState,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/tabulka-ucastniku/{competitionId}',
            'en' => '/en/participants-sheet/{competitionId}',
            'es' => '/es/participants-sheet/{competitionId}',
            'ja' => '/ja/participants-sheet/{competitionId}',
            'fr' => '/fr/participants-sheet/{competitionId}',
            'de' => '/de/participants-sheet/{competitionId}',
        ],
        name: 'participants_sheet',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $state = $this->getParticipantsSheetState->forCompetition(
            $competitionId,
            $this->retrieveLoggedUserProfile->getProfile()?->playerId,
        );

        // A round of this event, else the People tab - an id of another event's round is nobody's business here
        $tabRound = $state->round($request->query->getString('tab', self::TAB_PEOPLE));
        $tab = $tabRound !== null ? $tabRound->id : self::TAB_PEOPLE;

        $importForm = $this->createForm(ExcelImportFormType::class, new ExcelImportFormData(), [
            'action' => $this->generateUrl('import_competition_participants', ['competitionId' => $competitionId]),
        ]);

        // Back where the organiser came from (a series' editions, the registration settings, ...) - a validated
        // same-site path only, else the event's edit page (docs/features/return-url.md)
        $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));
        $returnTitle = trim($request->query->getString('return_title'));

        $response = $this->render('participants_sheet/page.html.twig', [
            'state' => $state,
            'back_url' => $returnUrl->path ?? $state->competition->editUrl,
            'back_title' => $returnUrl !== null && $returnTitle !== '' ? $returnTitle : null,
            // Without a return address the link goes to the event's edit page - it says so ("Edit event")
            'back_to_edit' => $returnUrl === null,
            // In a <script type="application/json">: `<`, `>`, `&`, quotes escaped - a name can never close the tag
            'state_json' => json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR),
            'tab' => $tab,
            'urls' => $this->urls($competitionId),
            'countries' => self::countries($request->getLocale()),
            'import_form' => $importForm,
            'csrf_token_id' => OfficialResultsApi::CSRF_TOKEN_ID,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        // Stateless CSRF checks the Origin/Referer of the JSON writes - a no-referrer policy would break them
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function urls(string $competitionId): array
    {
        $state = $this->generateUrl('participants_sheet_state', ['competitionId' => $competitionId]);
        $roundUrl = fn (string $route): string => str_replace(
            self::ROUND_PLACEHOLDER_ID,
            '__ROUND__',
            $this->generateUrl($route, ['roundId' => self::ROUND_PLACEHOLDER_ID]),
        );

        // Deleting a name for good (hidden-names.md) is an admin's, never an organiser's: without the addresses the sheet
        // does not offer it
        $deleteName = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) ? [
            'placesOfName' => str_replace(self::ROUND_PLACEHOLDER_ID, '__PARTICIPANT__', $this->generateUrl('participants_sheet_places_of_name', ['competitionId' => $competitionId, 'participantId' => self::ROUND_PLACEHOLDER_ID])),
            'deleteName' => $this->generateUrl('participants_sheet_delete_name', ['competitionId' => $competitionId]),
        ] : [];

        return [
            ...$deleteName,
            'state' => $state,
            'version' => $this->generateUrl('participants_sheet_version', ['competitionId' => $competitionId]),
            'changes' => $this->generateUrl('participants_sheet_changes', ['competitionId' => $competitionId]),
            // Whom copying a round's people to the other rounds would add (always a preview - the sheet saves it itself)
            'copyPeople' => $this->generateUrl('participants_sheet_copy_people', ['competitionId' => $competitionId]),
            'registration' => $this->generateUrl('participants_sheet_registration', ['competitionId' => $competitionId]),
            // They have looked at the answers people changed (registration.md "Own questions")
            'changedAnswers' => $this->generateUrl('participants_sheet_changed_answers', ['competitionId' => $competitionId]),
            // An e-mail to whoever still owes them an answer (registration.md "Asking by e-mail")
            'askForAnswers' => $this->generateUrl('participants_sheet_ask_for_answers', ['competitionId' => $competitionId]),
            // A person's personal claim link and its QR (participant-linking.md §7.1)
            'claimLink' => $this->generateUrl('participants_sheet_claim_link', ['competitionId' => $competitionId]),
            // Who the people without a profile may be - the People tab's "Suggestions" (participant-linking.md §7.2)
            'linkSuggestions' => $this->generateUrl('participants_sheet_link_suggestions', ['competitionId' => $competitionId]),
            // The claim invitation e-mails (participant-linking.md §7.1, L4b)
            'claimInvitations' => $this->generateUrl('participants_sheet_claim_invitations', ['competitionId' => $competitionId]),
            'record' => $roundUrl('official_results_record'),
            'tables' => $roundUrl('official_results_assign_table_numbers'),
            // The sheet's own search: players the organiser blocked are found too (player-blocklist.md rule 7)
            'playerSearch' => $this->generateUrl('participants_sheet_player_search', ['competitionId' => $competitionId]),
            'import' => $this->generateUrl('import_competition_participants', ['competitionId' => $competitionId]),
            'export' => $this->generateUrl('export_competition_participants', ['competitionId' => $competitionId]),
            'rounds' => $this->generateUrl('manage_competition_rounds', ['competitionId' => $competitionId]),
        ];
    }

    /**
     * Country code (CountryCode case name) => its name in the page's language, by name - the sheet's country cells
     * and their typeahead.
     *
     * @return array<string, string>
     */
    private static function countries(string $locale): array
    {
        $countries = [];
        foreach (CountryCode::cases() as $country) {
            $countries[$country->name] = $country->localizedName($locale);
        }

        $collator = new \Collator($locale);
        uasort($countries, static fn (string $a, string $b): int => (int) $collator->compare($a, $b));

        return $countries;
    }
}
