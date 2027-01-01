<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Query\GetExportableSolvingTimes;
use SpeedPuzzling\Web\Query\GetPuzzleChessGames;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzleChessGame;
use SpeedPuzzling\Web\Results\PuzzleChess\KeptPuzzleChessGame;
use SpeedPuzzling\Web\Services\CustomFields\OwnCustomValuesInExport;
use SpeedPuzzling\Web\Services\PuzzleChessFeature;
use SpeedPuzzling\Web\Services\PuzzlerDataExporter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ExportFormat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ExportPuzzlerDataDownloadController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetExportableSolvingTimes $getExportableSolvingTimes,
        readonly private PuzzlerDataExporter $exporter,
        readonly private OwnCustomValuesInExport $ownCustomValuesInExport,
        readonly private PuzzleChessFeature $puzzleChessFeature,
        readonly private GetPuzzleChessGames $getPuzzleChessGames,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/export-dat-hrace/{playerId}/stahnout/{format}',
            'en' => '/en/export-puzzler-data/{playerId}/download/{format}',
            'es' => '/es/exportar-datos-puzzler/{playerId}/descargar/{format}',
            'ja' => '/ja/パズラーデータエクスポート/{playerId}/ダウンロード/{format}',
            'fr' => '/fr/export-donnees-puzzler/{playerId}/telecharger/{format}',
            'de' => '/de/puzzler-daten-exportieren/{playerId}/herunterladen/{format}',
        ],
        name: 'export_puzzler_data_download',
        requirements: ['format' => 'json|xlsx|csv|xml'],
    )]
    public function __invoke(
        string $playerId,
        string $format,
        #[CurrentUser] UserInterface $user,
    ): Response {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        if ($playerId !== $player->playerId) {
            throw $this->createAccessDeniedException();
        }

        $exportFormat = ExportFormat::from($format);
        $data = $this->getExportableSolvingTimes->byPlayerId($playerId);
        $chessGames = $this->puzzleChessFeature->isOn()
            ? array_map(static fn (KeptPuzzleChessGame $game): ExportablePuzzleChessGame => new ExportablePuzzleChessGame($game), $this->getPuzzleChessGames->ofPlayer($playerId))
            : [];
        // The player's own fields on their results - of whoever is signed in, which is this player
        $content = $this->exporter->export($data, $exportFormat, $this->ownCustomValuesInExport->onResultsOfSignedInViewer(), $chessGames);

        $filename = sprintf(
            'speedpuzzling-export-%s.%s',
            $this->clock->now()->format('Y-m-d'),
            $exportFormat->fileExtension(),
        );

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => $exportFormat->contentType(),
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
