<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\SetCollectionItemsCustomValue;
use SpeedPuzzling\Web\Query\GetCustomFields;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Results\CustomFieldOverview;
use SpeedPuzzling\Web\Results\CustomFieldsForm;
use SpeedPuzzling\Web\Services\CustomFields\OwnValueSuggestions;
use SpeedPuzzling\Web\Services\CustomFields\SubmittedCustomValues;
use SpeedPuzzling\Web\Services\CustomFields\SubmittedValuesChange;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionSelection;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\SetFieldOnSelectedOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Set a field…" for the puzzles selected on one of the owner's collection pages (members, like the selection bar -
 * docs/features/collections/bulk-actions.md, home-collection/README.md "Owner tools"). The bar posts the ids into the
 * modal frame: step 1 picks one of the owner's fields for collection puzzles (skipped with only one), step 2 takes the
 * value - the field's own input (my_fields/_inputs.html.twig) - and "Only where it is empty" (default) or "Overwrite".
 * Everything is checked before anything is written: a refused value answers 422 in the modal, nothing changes.
 *
 * Done: the modal closes and a toast says what happened - no refresh, the values are on no card. The owner's values
 * and fields are the signed-in player's alone (RetrieveLoggedUserProfile); the value travels as `my_fields[…]`, the
 * name OwnFieldsSentryScrubber withholds.
 */
final class SetFieldOnSelectedPuzzlesController extends AbstractController
{
    public const string ONLY_WHERE_EMPTY = 'empty';
    public const string OVERWRITE = 'overwrite';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private GetCustomFields $getCustomFields,
        readonly private OwnValueSuggestions $ownValueSuggestions,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/vybrane/nastavit-pole',
            'en' => '/en/collections/{collectionId}/selected/set-field',
            'es' => '/es/colecciones/{collectionId}/seleccionados/campo',
            'ja' => '/ja/collections/{collectionId}/selected/set-field',
            'fr' => '/fr/collections/{collectionId}/selection/champ',
            'de' => '/de/sammlungen/{collectionId}/auswahl/feld',
        ],
        name: 'collection_selected_set_field',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        if ($player->activeMembership === false) {
            throw $this->createAccessDeniedException();
        }

        $selection = CollectionSelection::fromRequest(
            $request,
            $collectionId,
            $this->getPlayerCollections->byPlayerId($player->playerId, true),
            $this->translator->trans('collections.system_name'),
        );

        if ($selection === null) {
            throw new CollectionNotFound();
        }

        $fields = $this->getCustomFields->usableOnCollectionItems($player->playerId);
        $field = self::chosen($fields, $request->request->getString('field'));
        $onlyWhereEmpty = $request->request->getString('mode') !== self::OVERWRITE;
        $typed = $field !== null ? (SubmittedCustomValues::of($request)[$field->fieldId] ?? '') : '';
        $problems = [];
        $empty = false;

        if ($field !== null && $request->request->getBoolean('confirm') && $selection->puzzleIds !== []) {
            if ($this->isCsrfTokenValid(CollectionSelection::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            // Setting nothing on many puzzles at once would take their values away - never what this does
            $empty = trim($typed) === '';
            $problems = $empty ? [] : SubmittedValuesChange::problems(new CustomValues(), [$field], [$field->fieldId => $typed]);

            if ($empty === false && $problems === []) {
                $outcome = $this->messageBus
                    ->dispatch(new SetCollectionItemsCustomValue(
                        playerId: $player->playerId,
                        collectionId: $selection->collectionId,
                        puzzleIds: $selection->puzzleIds,
                        fieldId: $field->fieldId,
                        value: $typed,
                        onlyWhereEmpty: $onlyWhereEmpty,
                    ))
                    ->last(HandledStamp::class)
                    ?->getResult();
                assert($outcome instanceof SetFieldOnSelectedOutcome);

                return $this->done($request, $selection, $outcome);
            }
        }

        $response = $this->render('my_fields/set_on_selected_modal.html.twig', [
            'selection' => $selection,
            'fields' => $fields,
            'field' => $field,
            'my_fields' => $field !== null
                ? new CustomFieldsForm([$field], [$field->fieldId => $typed], $problems, $this->ownValueSuggestions->forCollectionItemFieldsOfSignedInViewer([$field]))
                : null,
            'only_where_empty' => $onlyWhereEmpty,
            'empty' => $empty,
        ]);

        if ($empty || $problems !== []) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * The field asked for among the player's own usable ones - or the only one there is.
     *
     * @param list<CustomFieldOverview> $fields
     */
    private static function chosen(array $fields, string $fieldId): null|CustomFieldOverview
    {
        foreach ($fields as $field) {
            if ($field->fieldId === strtolower($fieldId)) {
                return $field;
            }
        }

        return count($fields) === 1 ? $fields[0] : null;
    }

    private function done(Request $request, CollectionSelection $selection, SetFieldOnSelectedOutcome $outcome): Response
    {
        $message = $this->translator->trans('collection_tools.set_field.done', ['%count%' => $outcome->set]);

        if ($outcome->alreadyHadValue > 0) {
            $message .= ' · ' . $this->translator->trans('collection_tools.set_field.already_had_value', ['%count%' => $outcome->alreadyHadValue]);
        }

        if ($outcome->skipped > 0) {
            $message .= ' · ' . $this->translator->trans('collection_tools.set_field.skipped', ['%count%' => $outcome->skipped]);
        }

        // The values are on no card: close the modal and say so - never a refresh of a page of 1,754 cards
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('my_fields/set_on_selected_done_stream.html.twig', [
                'message' => $message,
                'warning' => $outcome->set === 0,
            ]);
        }

        $this->addFlash($outcome->set === 0 ? 'warning' : 'success', $message);

        return $this->redirectToRoute(
            $selection->collectionId === null ? 'system_collection_detail' : 'collection_detail',
            $selection->collectionId === null ? ['playerId' => $this->retrieveLoggedUserProfile->getProfile()?->playerId] : ['collectionId' => $selection->collectionId],
            Response::HTTP_SEE_OTHER,
        );
    }
}
