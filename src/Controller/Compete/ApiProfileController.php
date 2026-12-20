<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Message\AnswerOnlineResultWindow;
use SpeedPuzzling\Web\Message\ChangeOnlineResultToProfile;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEarlierRounds;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineProfileWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The result to the profile on the compete page (docs/features/online-competitions/venue-parts.md §1, profile_panel.js):
 * GET = OnlineProfileWindow; POST `{on?: bool, firstTry?: bool, keepPhoto?: bool, photoPublic?: bool}` stores the
 * person's answers (ChangeOnlineResultToProfile, AnswerOnlineResultWindow - the result follows after the commit) and
 * answers the same as GET. Only for a row proven to be an account's (`not_offered` 403 otherwise); a field that is not a
 * boolean, or none at all, is `invalid_fields` 422. Limited per link like event batches.
 */
final class ApiProfileController extends AbstractController
{
    private const array WINDOW_FIELDS = ['firstTry', 'keepPhoto', 'photoPublic'];

    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineProfileWindow $window,
        private readonly OnlineEarlierRounds $onlineEarlierRounds,
    ) {
    }

    #[Route(path: '/api/compete/{token}/profile', name: 'compete_api_profile', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token) ?? ($request->isMethod('POST') ? $this->api->admitEvents($token) : null);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $earlier = $this->onlineEarlierRounds->ownEntryIn($access, $request->query->getString('round'));

        if ($request->isMethod('GET')) {
            return $this->api->json($this->window->of($access, $earlier));
        }

        $body = $this->api->body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $on = $body['on'] ?? null;
        $answers = [];

        foreach (self::WINDOW_FIELDS as $field) {
            $value = $body[$field] ?? null;

            if ($value !== null && !is_bool($value)) {
                return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            $answers[$field] = $value;
        }

        if (($on !== null && !is_bool($on)) || ($on === null && array_filter($answers, static fn (null|bool $value): bool => $value !== null) === [])) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $participant = $access->participant;

        if ($participant->isProvenToBeThePlayers() === false || $participant->player?->userId === null) {
            return $this->api->error('not_offered', JsonResponse::HTTP_FORBIDDEN);
        }

        $competitionId = $access->competition->id->toString();
        $participantId = $participant->id->toString();

        if (is_bool($on)) {
            $this->messageBus->dispatch(new ChangeOnlineResultToProfile($competitionId, $participantId, $on));
        }

        if ($access->round !== null && array_filter($answers, static fn (null|bool $value): bool => $value !== null) !== []) {
            try {
                $this->messageBus->dispatch(new AnswerOnlineResultWindow(
                    competitionId: $competitionId,
                    roundId: ($earlier->round ?? $access->round)->id->toString(),
                    participantId: $participantId,
                    firstTry: $answers['firstTry'],
                    keepPhoto: $answers['keepPhoto'],
                    photoPublic: $answers['photoPublic'],
                ));
            } catch (OnlineParticipantNotEntered) {
                return $this->api->error('not_entered', JsonResponse::HTTP_CONFLICT);
            }
        }

        $fresh = $this->api->access($token);

        return $this->api->json($this->window->of($fresh instanceof JsonResponse ? $access : $fresh, $earlier));
    }
}
