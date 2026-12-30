<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\SearchPlayers;
use SpeedPuzzling\Web\Services\CoPuzzlerSearchRows;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PlayerSearchAutocompleteController extends AbstractController
{
    public function __construct(
        private readonly SearchPlayers $searchPlayers,
        private readonly ImageThumbnailTwigExtension $imageThumbnail,
        private readonly CoPuzzlerSearchRows $coPuzzlerSearchRows,
    ) {
    }

    #[Route(
        path: '/{_locale}/player-search-autocomplete/',
        name: 'player_search_autocomplete',
    )]
    public function __invoke(Request $request): JsonResponse
    {
        // Players are shown as "#CODE", so "#code" is what people type
        $search = ltrim(trim($request->query->getString('query', '')), '#');

        if (strlen($search) < 2) {
            return new JsonResponse([]);
        }

        $players = $this->searchPlayers->fulltext($search, 15);

        // The co-puzzler picker draws its own chips and submits player codes, so it wants the plain
        // fields - in the shape of MyCoPuzzlersController's people - rather than ready-made HTML
        if ($request->query->getString('format') === 'co-puzzler') {
            return new JsonResponse($this->coPuzzlerSearchRows->of($players));
        }

        $results = [];
        foreach ($players as $player) {
            $name = htmlspecialchars($player->playerName ?? $player->playerCode);
            $code = htmlspecialchars($player->playerCode);

            if ($player->playerAvatar !== null) {
                $avatarUrl = htmlspecialchars($this->imageThumbnail->thumbnailUrl($player->playerAvatar, 'puzzle_small'));
                $avatar = <<<HTML
<img alt="" class="rounded-circle me-2" style="width: 24px; height: 24px; object-fit: cover;" src="{$avatarUrl}">
HTML;
            } else {
                $avatar = '<i class="bi bi-person me-2"></i>';
            }

            $flag = '';
            if ($player->playerCountry !== null) {
                $flag = '<span class="shadow-custom fi fi-' . $player->playerCountry->name . ' me-1"></span> ';
            }

            $html = <<<HTML
<div class="d-flex align-items-center">{$avatar}{$flag}<div data-player-words><span>{$name}</span> <small class="text-muted">#{$code}</small></div></div>
HTML;

            $results[] = [
                'value' => $player->playerId,
                'text' => $html,
                // Two people with one name are told apart by their town, where their profile shows one - a field of its own:
                // an online event's pages leave it out (player_search_autocomplete_controller.js)
                'town' => htmlspecialchars(trim($player->playerCity ?? '')),
                // What player_face.js draws, plain values. In `text` stands the look those pages keep
                'face' => [
                    'id' => $player->playerId,
                    'label' => $player->playerName,
                    'code' => $player->playerCode,
                    'avatar' => $player->playerAvatar !== null ? $this->imageThumbnail->thumbnailUrl($player->playerAvatar, 'puzzle_small') : null,
                    'country' => $player->playerCountry?->name,
                    'hidden' => $player->isPrivate,
                ],
            ];
        }

        return new JsonResponse($results);
    }
}
