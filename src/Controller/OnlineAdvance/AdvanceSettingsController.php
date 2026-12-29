<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use SpeedPuzzling\Web\Message\AllowSolvingInAdvance;
use DateTimeImmutable;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RenewAdvanceAddress;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHostActions;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Can be solved in advance" of a round's Online timing settings (venue-parts.md §7): who may, from which day, how many -
 * and a new private address. A run that has started is never taken away by a narrower choice.
 */
final class AdvanceSettingsController extends AbstractController
{
    public const int MOST_STARTS = 1000;
    public const int MOST_DAYS_AFTER = 60;

    public function __construct(
        private readonly AdvanceHostActions $actions,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/predem/nastaveni',
            'en' => '/en/online-rounds/{roundId}/advance/settings',
            'es' => '/es/online-rounds/{roundId}/advance/settings',
            'ja' => '/ja/online-rounds/{roundId}/advance/settings',
            'fr' => '/fr/online-rounds/{roundId}/advance/settings',
            'de' => '/de/online-rounds/{roundId}/advance/settings',
        ],
        name: 'online_advance_settings',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        [$onlineRound, $playerId] = $this->actions->admit($request, $roundId);
        $roundId = $onlineRound->round->id->toString();
        $competitionId = $onlineRound->round->competition->id->toString();
        $backUrl = $this->generateUrl('online_round_settings', ['roundId' => $roundId]) . '#online-advance';

        if ($playerId === null) {
            return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
        }

        if ($request->request->has('renew')) {
            $this->messageBus->dispatch(new RenewAdvanceAddress($competitionId, $roundId));
            $this->actions->say('success', 'renewed', landing: 'online-advance');

            return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
        }

        $access = OnlineAdvanceAccess::tryFrom($request->request->getString('access'));
        $from = trim($request->request->getString('from'));
        $limit = trim($request->request->getString('limit'));
        $after = trim($request->request->getString('after'));
        $day = $from === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $from);

        if (
            $access === null
            || $day === false
            || ($day !== null && $day->format('Y-m-d') !== $from)
            || ($limit !== '' && (preg_match('/^\d{1,4}$/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > self::MOST_STARTS))
            || ($after !== '' && (preg_match('/^\d{1,2}$/', $after) !== 1 || (int) $after > self::MOST_DAYS_AFTER))
        ) {
            $this->actions->say('warning', 'settings_invalid', landing: 'online-advance');

            return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
        }

        $this->messageBus->dispatch(new AllowSolvingInAdvance($competitionId, $roundId, $access, $day?->format('Y-m-d'), $limit === '' ? null : (int) $limit, (int) $after));
        $this->actions->say('success', 'settings', landing: 'online-advance');

        return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
    }
}
