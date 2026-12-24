<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineModeration;

use SpeedPuzzling\Web\Value\LoungeDay;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Message\AllowLoungeCamera;
use SpeedPuzzling\Web\Message\AnswerOnlineMessageReport;
use SpeedPuzzling\Web\Message\CallTablesBack;
use SpeedPuzzling\Web\Message\CloseOnlineTable;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\DeleteOnlineMessage;
use SpeedPuzzling\Web\Message\LowerRaisedHand;
use SpeedPuzzling\Web\Message\SendLoungeMessage;
use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Message\StopLoungeCamera;
use SpeedPuzzling\Web\Message\TakePersonOutOfVenue;
use SpeedPuzzling\Web\Message\VisitOnlineTable;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Stage\RemovedGuestsLeave;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Services\Lounge\LoungeRemoval;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\OnlineMessageReportAnswer;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A host's action on the moderation page (venue-parts.md §4 "Moderation") - one form post `{act, day, …}`:
 * `let_speak` / `lower_hand` / `mute` / `stop_camera` / `allow_camera` (participant), the switches (`mute_everyone`, `hands_only`, `hands_free`,
 * `chat_open|slow|closed`, `close_lounge`, `reopen_lounge`), `delete_message` (message), `host_message` (text),
 * `answer_report` (report + answer deleted|kept|removed), `take_out` / `ban` (participant - by person), the tables (F3): `visit_table` / `leave_table` / `close_table` (table_id), `call_tables_back`. Every write is
 * its message (logged by its handler); after the commit the pages get `online.venue` / `online.lounge` and the people
 * taken out are removed from the video rooms (LoungeRemoval). The page's script gets `{level, message}` (422 for a
 * refusal), a plain form a flash + 303 back. Stateless CSRF `submit` like the venue's host forms.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineModerationActController extends AbstractController
{
    private const array SWITCHES = ['mute_everyone', 'hands_only', 'hands_free', 'chat_open', 'chat_slow', 'chat_closed', 'close_lounge', 'reopen_lounge'];

    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly OnlineAccess $onlineAccess,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LoungeDays $loungeDays,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoungeSignal $signal,
        private readonly LoungeRemoval $removal,
        private readonly StageSignal $stageSignal,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly StageMeetingRemoval $stageMeetingRemoval,
        private readonly RemovedGuestsLeave $removedGuestsLeave,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/moderace/akce',
            'en' => '/en/online-competitions/{competitionId}/moderation/act',
            'es' => '/es/online-competitions/{competitionId}/moderation/act',
            'ja' => '/ja/online-competitions/{competitionId}/moderation/act',
            'fr' => '/fr/online-competitions/{competitionId}/moderation/act',
            'de' => '/de/online-competitions/{competitionId}/moderation/act',
        ],
        name: 'online_moderation_act',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $day = $this->loungeDays->ofScope($competitionId, $request->request->getString('day'));

        if ($profile === null || $day === null || $this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false) {
            return $this->answer($request, $competitionId, $day, 'warning', 'expired');
        }

        $action = $request->request->getString('act');
        $participantId = strtolower($request->request->getString('participant_id'));
        $host = $profile->playerId;

        try {
            switch (true) {
                case in_array($action, self::SWITCHES, true):
                    $this->dispatch(new ChangeOnlineLounge($competitionId, $day->scope, OnlineModerationActionType::from($action), $host));
                    $this->signal->venueChanged($day);

                    // Every voice muted or the lounge closed: the Stage's guests stand on (StageGuests - their invitation,
                    // never the voice); the reconcile changes nothing for them (StageMeetingRemoval)
                    if ($action === 'mute_everyone' || $action === 'close_lounge') {
                        $this->stageMeetingRemoval->tidy($day->firstRound());
                    }
                    break;

                case $action === 'let_speak':
                    // The person's own Microphone's rule (LiveVideoKeys::hallIdentityOf()): the round of their personal
                    // link that day - without video there (a simple timer) nobody could hear them, for both providers
                    $link = $this->linkOf($competitionId, $participantId, $day);
                    $identity = $link === null ? null : $this->liveVideoKeys->hallIdentityOf($link);

                    if ($link === null || $identity === null || $link->round === null) {
                        return $this->answer($request, $competitionId, $day, 'warning', 'not_in_room');
                    }

                    $this->dispatch(new AllowLiveVideoVoice(
                        competitionId: $competitionId,
                        scope: $day->scope,
                        customParticipantId: $identity,
                        allowedByPlayerId: $host,
                        participantId: $participantId,
                        presenceRoundId: $link->round->id->toString(),
                        presenceKey: $link->team?->id->toString() ?? $participantId,
                    ));
                    $this->signal->venueChanged($day);
                    break;

                case $action === 'lower_hand':
                    $this->dispatch(new LowerRaisedHand($competitionId, $day->scope, $participantId, $host));
                    $this->signal->venueChanged($day);
                    break;

                case $action === 'mute':
                    $identity = $this->liveVideoKeys->identityOf($day->firstRound(), $participantId) ?? '';
                    $this->dispatch(new StopLiveVideoVoice($day->scope, $identity, $competitionId, $host, $participantId));
                    // A host's Mute takes a guest off the stage too (their own Microphone off does not - StageGuests)
                    $this->removedGuestsLeave->leave($competitionId, $participantId, $host, stageOnly: true);
                    $this->signal->venueChanged($day);
                    // Off the Stage by that (StageGuestActs::thank() tidies already): out of the public stage meeting too
                    $this->stageMeetingRemoval->tidy($day->firstRound());
                    break;

                case $action === 'stop_camera':
                    $this->dispatch(new StopLoungeCamera($competitionId, $day->scope, $participantId, $host));
                    $this->signal->venueChanged($day);
                    break;

                case $action === 'allow_camera':
                    $this->dispatch(new AllowLoungeCamera($competitionId, $day->scope, $participantId, $host));
                    $this->signal->venueChanged($day);
                    break;

                case $action === 'delete_message':
                    $this->dispatch(new DeleteOnlineMessage($competitionId, $request->request->getString('message_id'), null, $host));
                    // A line of a table's chat (F3): that table's own signal
                    $this->signal->chatChanged($day, self::tableIdOf($request));
                    break;

                case $action === 'host_message':
                    $this->dispatch(new SendLoungeMessage(
                        messageId: Uuid::uuid7()->toString(),
                        competitionId: $competitionId,
                        scope: $day->scope,
                        roundId: $day->firstRound()->id->toString(),
                        participantId: null,
                        hostPlayerId: $host,
                        text: $request->request->getString('text'),
                        // F3: to the table this host visits (the handler requires the visit)
                        tableId: self::tableIdOf($request),
                    ));
                    $this->signal->chatChanged($day, self::tableIdOf($request));
                    break;

                case $action === 'answer_report':
                    $answer = OnlineMessageReportAnswer::tryFrom($request->request->getString('answer'));

                    if ($answer === null) {
                        return $this->answer($request, $competitionId, $day, 'warning', 'expired');
                    }

                    $writer = $this->dispatch(new AnswerOnlineMessageReport($competitionId, $request->request->getString('report_id'), $answer, $host));

                    if ($answer === OnlineMessageReportAnswer::Removed && is_string($writer)) {
                        $this->takeOut($day, $competitionId, $writer, true, $host);
                    }

                    $this->signal->chatChanged($day);
                    $this->signal->venueChanged($day);
                    break;

                // Tables (F3): a visit is written before any key - the table's pages say "A moderator is here" from the
                // next read on; leaving takes the host out of the table's room at once (no silent listening on an old key)
                case $action === 'visit_table' || $action === 'leave_table':
                    $tableId = strtolower($request->request->getString('table_id'));
                    $this->dispatch(new VisitOnlineTable($competitionId, $day->scope, $tableId, $host, visit: $action === 'visit_table'));

                    $hostIdentity = $action === 'leave_table' ? $this->liveVideoKeys->hostIdentityOf($competitionId, $host) : null;

                    if ($hostIdentity !== null) {
                        $this->removal->fromTables($competitionId, [], [], [$tableId => [$hostIdentity]]);
                    }

                    $this->signal->venueChanged($day);
                    break;

                case $action === 'call_tables_back':
                    $this->dispatch(new CallTablesBack($competitionId, $day->scope, $host));
                    $this->signal->venueChanged($day);
                    break;

                // One table closed at once: its pages see it closed (back to the hall), nothing else; its room is emptied
                // and forgotten by the worker
                case $action === 'close_table':
                    $tableId = strtolower($request->request->getString('table_id'));

                    if ($this->dispatch(new CloseOnlineTable($competitionId, $day->scope, $tableId, $host)) === true) {
                        $this->removal->fromTables($competitionId, [], [$tableId]);
                        $this->signal->venueChanged($day);
                    }

                    break;

                case $action === 'take_out' || $action === 'ban':
                    $isOut = $this->takeOut($day, $competitionId, $participantId, $action === 'ban', $host);
                    $this->signal->venueChanged($day);

                    if ($isOut === false && $action === 'take_out') {
                        return $this->answer($request, $competitionId, $day, 'warning', 'still_connected');
                    }

                    break;

                default:
                    return $this->answer($request, $competitionId, $day, 'warning', 'expired');
            }
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof LoungeRefused) {
                return $this->answer($request, $competitionId, $day, 'warning', in_array($previous->reason, ['empty', 'too_long', 'still_solving'], true) ? $previous->reason : 'refused');
            }

            if ($previous instanceof OnlineMessageNotFound || $previous instanceof CompetitionParticipantNotFound) {
                return $this->answer($request, $competitionId, $day, 'warning', 'gone');
            }

            throw $failed;
        }

        return $this->answer($request, $competitionId, $day, 'success', 'done');
    }

    /** F3: the table a chat form is for (`table_id`), null = the hall's chat */
    private static function tableIdOf(Request $request): null|string
    {
        $tableId = strtolower(trim($request->request->getString('table_id')));

        return $tableId === '' ? null : $tableId;
    }

    private function dispatch(object $message): mixed
    {
        return $this->messageBus->dispatch($message)->last(HandledStamp::class)?->getResult();
    }

    /**
     * @return bool false: they may still be in the video - a ban is tried again from the queue, nobody else is
     */
    private function takeOut(LoungeDay $day, string $competitionId, string $participantId, bool $forRestOfEvent, string $host): bool
    {
        $ids = $this->dispatch(new TakePersonOutOfVenue(
            competitionId: $competitionId,
            scope: $day->scope,
            participantId: $participantId,
            forRestOfEvent: $forRestOfEvent,
            hostPlayerId: $host,
            banId: Uuid::uuid7()->toString(),
        ));

        $isOut = $this->removal->takeOut($day, is_array($ids) ? array_values(array_filter($ids, 'is_string')) : []);
        // Off the stage as a guest either way - they are out of the hall's video (standing is the invitation, StageGuests)
        $this->removedGuestsLeave->leave($competitionId, $participantId, $host, stageOnly: true);

        // Banned for the rest of the event: their stage goes too (StageAccess `taken_out`) - the pages read it again now,
        // not at their next poll. Taken out for now only leaves the lounge; watching the stage stays theirs
        if ($forRestOfEvent) {
            $this->stageSignal->changed($day);
        }

        return $isOut;
    }

    /**
     * What the participant's personal link resolves to now (OnlineAccess, as their own page) - null without a link, or
     * when that round is not one of this day's
     */
    private function linkOf(string $competitionId, string $participantId, LoungeDay $day): null|OnlineAccessContext
    {
        $token = $this->participantRepository->getOfCompetition($competitionId, $participantId)->onlineToken;

        if ($token === null) {
            return null;
        }

        try {
            $link = $this->onlineAccess->forToken($token);
        } catch (OnlineLinkNotFound) {
            return null;
        }

        foreach ($day->rounds as $round) {
            if ($link->round !== null && $round->id->equals($link->round->id)) {
                return $link;
            }
        }

        return null;
    }

    private function answer(Request $request, string $competitionId, null|LoungeDay $day, string $level, string $key): Response
    {
        $message = $this->translator->trans('online_moderation.flash.' . $key);

        if (in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            $response = new JsonResponse(['level' => $level, 'message' => $message], $level === 'success' ? 200 : 422);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $this->addFlash($level, $message);

        return $this->redirectToRoute('online_moderation', ['competitionId' => $competitionId, 'day' => $day?->scope], Response::HTTP_SEE_OTHER);
    }
}
