<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\EditCollection;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<UpdateCollectionInput, CollectionResponse>
 */
final readonly class UpdateCollectionProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
        private GetPlayerProfile $getPlayerProfile,
        private CollectionRepository $collectionRepository,
    ) {
    }

    /**
     * @param UpdateCollectionInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CollectionResponse
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        $playerId = $user->getPlayer()->id->toString();

        /** @var string $collectionId */
        $collectionId = $uriVariables['collectionId'];

        if ($collectionId === 'default') {
            throw new BadRequestHttpException('The default collection cannot be edited.');
        }

        // Validate here so an invalid/unknown id surfaces as 404 instead of a wrapped 500 from the handler
        $collection = $this->collectionRepository->get($collectionId);

        if ($collection->player->id->toString() !== $playerId) {
            throw new CollectionNotFound();
        }

        $profile = $this->getPlayerProfile->byId($playerId);

        if ($profile->activeMembership === false) {
            throw new AccessDeniedHttpException('Active membership is required to edit custom collections.');
        }

        // Left out = unchanged (TellsWhatWasSent)
        $description = $data->wasSent('description') ? $data->description : $collection->description;
        $visibility = $data->wasSent('visibility')
            ? CollectionVisibility::tryFrom($data->visibility) ?? CollectionVisibility::Private
            : $collection->visibility;
        // Validated against CollectionLookValues already; left out = unchanged
        $type = CollectionType::tryFrom($data->type ?? '') ?? $collection->type;
        $icon = CollectionIcon::tryFrom($data->icon ?? '') ?? $collection->icon;
        $color = CollectionColor::tryFrom($data->color ?? '') ?? $collection->color;

        $this->messageBus->dispatch(
            new EditCollection(
                collectionId: $collectionId,
                playerId: $playerId,
                name: $data->name,
                description: $description,
                visibility: $visibility,
                type: $type,
                icon: $icon,
                color: $color,
            ),
        );

        return new CollectionResponse(
            collectionId: $collectionId,
            name: $data->name,
            description: $description,
            visibility: $visibility->value,
            collectionType: $type,
            look: CollectionLook::of($type, ...CollectionLook::stored($type, $icon, $color)),
        );
    }
}
