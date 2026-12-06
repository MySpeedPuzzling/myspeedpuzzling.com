<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The old edit form of a collection item ("Edit comment") is "Your copy" now - the sheet of My data, which the
 * collection pages open too (docs/features/collections/home-collection/README.md "Your copy"). Its addresses stay:
 * a link or bookmark (GET) is sent there for good (301), keeping a valid `?return=`; a form posted from a tab opened
 * before the change (POST) is sent there to look again (303) - nothing of it is saved, the sheet shows what is stored.
 *
 * Signed-in only, as before (a guest is sent to sign in; robots.txt disallows these addresses). Nothing is read here:
 * the sheet itself answers 404 for an item that is not the player's.
 */
final class EditCollectionItemCommentController extends AbstractController
{
    #[Route(
        path: [
            'cs' => '/upravit-komentar-kolekce/{collectionItemId}',
            'en' => '/en/edit-collection-item-comment/{collectionItemId}',
            'es' => '/es/editar-comentario-coleccion/{collectionItemId}',
            'ja' => '/ja/コレクションコメント編集/{collectionItemId}',
            'fr' => '/fr/modifier-commentaire-collection/{collectionItemId}',
            'de' => '/de/sammlungs-kommentar-bearbeiten/{collectionItemId}',
        ],
        name: 'edit_collection_item_comment',
        requirements: ['collectionItemId' => Requirement::UID_RFC4122],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionItemId): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'));
        $parameters = ['itemId' => strtolower($collectionItemId), 'context' => 'collection'];

        if ($return !== null) {
            $parameters['return'] = (string) $return;
        }

        $sheet = $this->generateUrl('my_data_puzzle_row', $parameters);

        return $this->redirect($sheet, $request->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_MOVED_PERMANENTLY);
    }
}
