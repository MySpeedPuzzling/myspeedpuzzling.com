<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Block" on somebody's line in the lounge's chat (venue-parts.md §4 "Chat", the app stores' "a way to block"): the
 * player's own blocklist (BlockUser - the profile's block, the same everywhere), from the line, without naming the
 * writer to anybody. From then on the writer's lines, voice, hand and camera are gone for the blocker (GetLoungeMessages,
 * LoungeVenue::forViewer(), OnlinePeople) and on every other page of the site; the writer is never told.
 *
 * `POST /{_locale}/compete/{token}/lounge-block` `{id}` on the `main` firewall like "Connect to my profile": only the
 * signed-in player **whose personal link this is** (the page offers it to nobody else), with the stateless CSRF token
 * (`compete_lounge_block`, the `X-CSRF-Token` header). Only a line the player may read now: of the link's lounge day,
 * not deleted, not their own or a host's, while they may be in the lounge (LoungeAccess). A guest's line has no account
 * to block: `guest` - the page offers "Hide this person" for it (this device only).
 *
 * Answers `{done: true}` or `{done: false, refused}`; 401 `sign_in_required`, 403 `invalid_csrf_token` / `not_yours`.
 */
final class CompeteLoungeBlockController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'compete_lounge_block';

    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LoungeAccess $loungeAccess,
        private readonly OnlineMessageRepository $onlineMessageRepository,
        private readonly OnlineTableRepository $onlineTableRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly LoungeSignal $loungeSignal,
        private readonly LoungeTables $loungeTables,
    ) {
    }

    #[Route(
        path: '/{_locale}/compete/{token}/lounge-block',
        name: 'compete_lounge_block',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->api->error('sign_in_required', JsonResponse::HTTP_UNAUTHORIZED);
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->headers->get(CompeteConnectController::CSRF_HEADER, '')) === false) {
            return $this->api->error('invalid_csrf_token', JsonResponse::HTTP_FORBIDDEN);
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $playerId = strtolower($profile->playerId);

        if ($access->participant->player === null || strtolower($access->participant->player->id->toString()) !== $playerId) {
            return $this->api->error('not_yours', JsonResponse::HTTP_FORBIDDEN);
        }

        $decoded = json_decode($request->getContent(), true);
        $id = is_array($decoded) ? ($decoded['id'] ?? null) : null;

        if (!is_string($id)) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $day = $this->loungeAccess->dayOf($access);

        if ($day === null) {
            return $this->refused('no_lounge');
        }

        $refusal = $this->loungeAccess->refusal($access, $day);

        if ($refusal !== null) {
            return $this->refused($refusal);
        }

        try {
            $line = $this->onlineMessageRepository->getLoungeMessage($access->competition->id->toString(), $id);
        } catch (OnlineMessageNotFound) {
            return $this->refused('not_found');
        }

        $writer = $line->participant;

        // A line of the day's chat or of one of its tables (F3)
        if ($writer === null || $line->deletedAt !== null || !$this->onlineTableRepository->isOfDay($line->scope, $day->scope)) {
            return $this->refused('not_found');
        }

        if ($writer->id->equals($access->participant->id) || ($writer->player !== null && strtolower($writer->player->id->toString()) === $playerId)) {
            return $this->refused('own');
        }

        if ($writer->player === null) {
            return $this->refused('guest');
        }

        $this->messageBus->dispatch(new BlockUser(
            blockerId: $playerId,
            blockedId: $writer->player->id->toString(),
        ));

        // At a table (F3) a block counts both ways, so the pages there must let go of the blocker at once - the table
        // chat's next read takes back what it shows of them (GetLoungeMessages `deleted`), the venue's drops their seat
        // and voice. The line's table and the blocker's own (a hall line while both sit together); the same two signals
        // as any table write, nothing named
        $tables = array_unique(array_filter([
            $line->scope === null ? null : LiveVideoScope::fromValue($line->scope)->tableId(),
            $this->loungeTables->tableOf($day, $access->participant->id->toString()),
        ]));

        foreach ($tables as $tableId) {
            $this->loungeSignal->chatChanged($day, $tableId);
        }

        if ($tables !== []) {
            $this->loungeSignal->venueChanged($day);
        }

        return $this->api->json(['done' => true]);
    }

    private function refused(string $reason): JsonResponse
    {
        return $this->api->json(['done' => false, 'refused' => $reason]);
    }
}
