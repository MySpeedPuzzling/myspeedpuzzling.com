<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Message\ChangeHiddenResultRelease;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Results\HiddenResultRow;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Services\HiddenResults\ApiHiddenResultCheck;
use SpeedPuzzling\Web\Value\HiddenResultReleaseOutcome;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * "Change time" / "Show now" of the website's "Hidden for now" through the very messages its buttons send
 * (docs/features/hidden-results.md §4) - the tracker only, anybody else's is a 404.
 *
 * @implements ProcessorInterface<UpdateHiddenResultInput, HiddenResultResponse>
 */
final readonly class UpdateHiddenResultProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
        private HiddenResultRepository $hiddenResultRepository,
        private GetHiddenResults $getHiddenResults,
        private ApiHiddenResultCheck $hiddenResultCheck,
    ) {
    }

    /**
     * @param UpdateHiddenResultInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): HiddenResultResponse
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        $player = $user->getPlayer();
        $playerId = $player->id->toString();

        /** @var string $hiddenResultId */
        $hiddenResultId = $uriVariables['hiddenResultId'];

        // Somebody else's (a co-puzzler's included) or none = 404, never "not yours"
        $hiddenResultId = $this->hiddenResultRepository->getTrackedBy($hiddenResultId, $playerId)->id->toString();

        if ($data->releaseNow) {
            // As it was - once shown, the row is gone
            $before = $this->row($playerId, $hiddenResultId);

            $outcome = $this->messageBus->dispatch(new ReleaseHiddenResult($hiddenResultId, evenIfNotDue: true))
                ->last(HandledStamp::class)?->getResult();

            if ($outcome === HiddenResultReleaseOutcome::Released) {
                return HiddenResultResponse::fromRow($before, HiddenResultResponse::STATUS_RELEASED);
            }

            return HiddenResultResponse::fromRow($this->row($playerId, $hiddenResultId));
        }

        $field = $data->hiddenUntilRoundId !== null ? 'hidden_until_round_id' : 'hidden_until';

        try {
            $hiddenUntil = $this->hiddenResultCheck->moment($data->hiddenUntil, $data->hiddenUntilRoundId, $playerId, $player->timezone);
            $this->messageBus->dispatch(new ChangeHiddenResultRelease($hiddenResultId, $playerId, $hiddenUntil));
        } catch (InvalidHiddenUntil $refusal) {
            throw HiddenResultViolation::from($refusal, $field) ?? $refusal;
        } catch (HandlerFailedException $exception) {
            throw HiddenResultViolation::from($exception->getPrevious(), $field) ?? $exception;
        }

        return HiddenResultResponse::fromRow($this->row($playerId, $hiddenResultId));
    }

    /**
     * @throws HiddenResultNotFound
     */
    private function row(string $playerId, string $hiddenResultId): HiddenResultRow
    {
        foreach ($this->getHiddenResults->forPlayer($playerId) as $row) {
            if ($row->isTracker && $row->id === $hiddenResultId) {
                return $row;
            }
        }

        throw new HiddenResultNotFound();
    }
}
