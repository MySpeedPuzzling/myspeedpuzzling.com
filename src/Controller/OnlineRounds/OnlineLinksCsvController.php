<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineLinkRow;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\Export\SpreadsheetSafeValue;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLinkList;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLinkUrl;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The personal links as CSV (docs/features/online-competitions/README.md §5.4, contract §5 `online_links_csv`) - name and
 * link of everybody going, for the organiser's own mailing. The links carry no language (`compete_link`, stream RP):
 * each participant's page opens in their own profile's or browser's language, never in the one of the organiser's
 * page the CSV came from. The names are typed by people: every cell goes through SpreadsheetSafeValue (text never
 * becomes a formula). The links are secrets: never stored by a browser or a proxy.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineLinksCsvController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly OnlineLinkList $onlineLinkList,
        private readonly OnlineLinkUrl $onlineLinkUrl,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/odkazy.csv',
            'en' => '/en/online-competitions/{competitionId}/links.csv',
            'es' => '/es/online-competitions/{competitionId}/links.csv',
            'ja' => '/ja/online-competitions/{competitionId}/links.csv',
            'fr' => '/fr/online-competitions/{competitionId}/links.csv',
            'de' => '/de/online-competitions/{competitionId}/links.csv',
        ],
        name: 'online_links_csv',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $usesOnlineTiming = $this->onlineRoundRepository->ofCompetition($competitionId) !== [];

        $rows = $this->onlineLinkList->forCompetition($competitionId, $this->retrieveLoggedUserProfile->getProfile()?->playerId, $usesOnlineTiming);
        // A "Team" column only when somebody competes in a pair/team (join-link.md §3.3) - a solo event's CSV stays as it was
        $withTeams = array_any($rows, static fn (OnlineLinkRow $row): bool => $row->teams !== []);

        $lines = [[
            $this->translator->trans('online_rounds.links.csv.name'),
            $this->translator->trans('online_rounds.links.csv.link'),
            ...($withTeams ? [$this->translator->trans('online_rounds.links.csv.team')] : []),
        ]];

        foreach ($rows as $row) {
            if ($this->hasLink($row)) {
                assert($row->token !== null);
                $lines[] = [$row->name, $this->onlineLinkUrl->neutral($row->token), ...($withTeams ? [implode(' · ', $row->teams)] : [])];
            }
        }

        $slug = new AsciiSlugger()->slug($competition->name)->lower()->truncate(60)->toString();

        return new Response(self::csv($lines), Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => new ResponseHeaderBag()->makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                ($slug !== '' ? $slug : 'event') . '-personal-links.csv',
            ),
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function hasLink(OnlineLinkRow $row): bool
    {
        return $row->waitlisted === false && $row->token !== null;
    }

    /**
     * @param list<list<string>> $lines
     */
    private static function csv(array $lines): string
    {
        $handle = fopen('php://temp', 'r+');
        assert($handle !== false);

        // A BOM, so a spreadsheet opened by double click reads names with accents as UTF-8
        fwrite($handle, "\xEF\xBB\xBF");

        foreach ($lines as $line) {
            fputcsv($handle, array_map(SpreadsheetSafeValue::forCsv(...), $line), ',', '"', '');
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content !== false ? $content : '';
    }
}
