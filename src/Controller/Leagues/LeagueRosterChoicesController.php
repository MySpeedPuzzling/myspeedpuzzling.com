<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Value\ColumnMapping;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organiser's choices on a league roster's preview - a division, venue and side per ticket type and per team, and
 * "Set for the selected" - kept with the upload (ParticipantImportStash::saveChoices(): the URL would be too long for
 * hundreds of teams). Only the shape is kept here; the planner takes only ids of this league. Always a 303 back.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueRosterChoicesController extends AbstractController
{
    private const array FIELDS = ['division', 'event', 'side'];

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly ParticipantImportStash $stash,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/manage-league/{leagueId}/roster/{token}/choices',
            'en' => '/en/manage-league/{leagueId}/roster/{token}/choices',
            'es' => '/es/manage-league/{leagueId}/roster/{token}/choices',
            'ja' => '/ja/manage-league/{leagueId}/roster/{token}/choices',
            'fr' => '/fr/manage-league/{leagueId}/roster/{token}/choices',
            'de' => '/de/manage-league/{leagueId}/roster/{token}/choices',
        ],
        name: 'league_roster_choices',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}', 'token' => LeagueRosterPreviewController::TOKEN_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $token): Response
    {
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);
        $scope = ParticipantImportStash::leagueScope($leagueId);
        $back = $this->redirectToRoute('league_roster_preview', ['leagueId' => $leagueId, 'token' => $token], Response::HTTP_SEE_OTHER);

        if (!$this->isCsrfTokenValid(LeagueRosterPreviewController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->addFlash('danger', $this->translator->trans('league_roster.preview.expired'));

            return $back;
        }

        $roster = $this->stash->roster($token, $scope);

        if ($roster === null) {
            return $back;
        }

        $ticketKeys = [];
        $teamKeys = [];
        $orderKeys = [];

        foreach ($roster->teams as $team) {
            $ticketKeys[ColumnMapping::ticketKey($team->title)] = true;
            $teamKeys[LeagueEntrant::externalIdKey($team->externalId)] = true;
            $orderKeys[LeagueEntrant::externalIdKey($team->orderNumber)] = true;
        }

        $choices = $this->stash->choices($token, $scope);
        $input = $request->request->all();

        foreach (['tickets' => $ticketKeys, 'teams' => $teamKeys] as $kind => $known) {
            $posted = is_array($input[$kind] ?? null) ? $input[$kind] : [];

            foreach ($posted as $key => $fields) {
                if (isset($known[(string) $key]) && is_array($fields)) {
                    $choices = self::with($choices, $kind, (string) $key, $fields);
                }
            }
        }

        // An order whose teams swapped names (LeagueRosterPlanner::confirmRenamedOrders): "These teams are right"
        if ($request->request->has('orders_shown')) {
            $confirmedOrders = [];

            foreach (is_array($input['orders'] ?? null) ? $input['orders'] : [] as $key => $value) {
                if (isset($orderKeys[(string) $key]) && $value === 'confirmed') {
                    $confirmedOrders[(string) $key] = 'confirmed';
                }
            }

            $choices['orders'] = $confirmedOrders + (is_array($choices['orders'] ?? null) ? $choices['orders'] : []);
        }

        // "Set for the selected": the bulk fields win over the selected teams' own selects
        $bulk = is_array($input['bulk'] ?? null) ? $input['bulk'] : [];
        $selected = is_array($input['selected'] ?? null) ? $input['selected'] : [];

        if ($request->request->has('apply_bulk')) {
            $bulkFields = array_filter($bulk, static fn (mixed $value): bool => is_string($value) && $value !== '');

            foreach ($selected as $key) {
                if (is_string($key) && isset($teamKeys[$key])) {
                    $choices = self::with($choices, 'teams', $key, $bulkFields);
                }
            }
        }

        $this->stash->saveChoices($token, $scope, $choices);

        return $back;
    }

    /**
     * @param array<string, mixed> $choices
     * @param array<mixed> $fields
     * @return array<string, mixed>
     */
    private static function with(array $choices, string $kind, string $key, array $fields): array
    {
        foreach (self::FIELDS as $field) {
            $value = $fields[$field] ?? null;

            if (is_string($value) && ($value === '' || preg_match('/^[0-9a-fA-F-]{36}$/', $value) === 1)) {
                $current = is_array($choices[$kind] ?? null) ? $choices[$kind] : [];
                $entry = is_array($current[$key] ?? null) ? $current[$key] : [];
                $entry[$field] = strtolower($value);
                $current[$key] = $entry;
                $choices[$kind] = $current;
            }
        }

        return $choices;
    }
}
