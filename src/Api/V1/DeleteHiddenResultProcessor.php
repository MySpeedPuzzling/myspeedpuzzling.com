<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Security\ApiUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The website's "Delete" of a hidden result (docs/features/hidden-results.md §4): the same message - the tracker only,
 * HiddenResultNotFound (somebody else's, gone) bubbles as 404.
 *
 * @implements ProcessorInterface<DeleteHiddenResultInput, void>
 */
final readonly class DeleteHiddenResultProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param DeleteHiddenResultInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        /** @var string $hiddenResultId */
        $hiddenResultId = $uriVariables['hiddenResultId'];

        $this->messageBus->dispatch(new DeleteHiddenResult($hiddenResultId, $user->getPlayer()->id->toString()));
    }
}
