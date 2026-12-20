<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Who is who in the event, for the holder of this link (docs/features/online-competitions/venue-parts.md §0, §1; what it
 * says of whom: OnlinePeople) - `{serverNowMs, people: [{id, name, country, avatar, video, following, card}], hosts: [{video, name}], ageMs}`
 * (`ageMs`: how old the cached rows behind it are - the strip counts it as of then, people.js vouchesForCamera()). The
 * personal link is the access right, as for the video key (OnlineParticipantApi): no session, the answer is the link's
 * participant's own and never stored by anybody (`private, no-store`).
 *
 * The page reads it when it joins a video room, when somebody it does not know appears there (at most once per 3 s), on
 * the `online.people` signal and once a minute (assets/online/people.js). Limited on its own (admitPeople()).
 */
final class ApiPeopleController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlinePeople $onlinePeople,
    ) {
    }

    #[Route(path: '/api/compete/{token}/people', name: 'compete_api_people', methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admitPeople($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $answer = $this->onlinePeople->forParticipant($access);
        $answer['ageMs'] = max(0, $this->api->nowMs() - $answer['asOfMs']);
        unset($answer['asOfMs']);

        return $this->api->json($answer);
    }
}
