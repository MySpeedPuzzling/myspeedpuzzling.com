<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SaveOnlineGiveaway;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawaySignal;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A giveaway created or changed from the hosts' page (venue-parts.md §6 "Steps" 1-2) → SaveOnlineGiveaway. Fields
 * (never named like a form property): `giveaway_id` (the page's new id for a new one), `giveaway_title`, `pool_rule`,
 * `repeat_winners`, `excluded[]`, and per prize row `prize_id[]`, `prize_label[]`, `prize_pieces[]` (an empty name =
 * no prize). 303 back to the page.
 */
final class OnlineGiveawaySaveController extends AbstractController
{
    use AnswersTheGiveawayHost;

    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineGiveawaySignal $signal,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/darky/ulozit',
            'en' => '/en/online-competitions/{competitionId}/giveaways/save',
            'es' => '/es/online-competitions/{competitionId}/giveaways/save',
            'ja' => '/ja/online-competitions/{competitionId}/giveaways/save',
            'fr' => '/fr/online-competitions/{competitionId}/giveaways/save',
            'de' => '/de/online-competitions/{competitionId}/giveaways/save',
        ],
        name: 'online_giveaway_save',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $giveawayId = $request->request->getString('giveaway_id');
        $giveawayId = Uuid::isValid($giveawayId) ? strtolower($giveawayId) : Uuid::uuid7()->toString();

        if ($profile === null || $this->giveawayFormIsFresh($request, $this->translator) === false) {
            return $this->backToGiveaways($competitionId);
        }

        $ids = self::strings($request->request->all('prize_id'));
        $labels = self::strings($request->request->all('prize_label'));
        $pieces = self::strings($request->request->all('prize_pieces'));
        $prizes = [];

        foreach ($labels as $index => $label) {
            $id = $ids[$index] ?? '';
            $prizes[] = [
                'id' => $id !== '' ? $id : null,
                'label' => $label,
                'pieces' => is_numeric($pieces[$index] ?? null) ? (int) $pieces[$index] : 1,
            ];
        }

        $this->dispatchForHost(new SaveOnlineGiveaway(
            giveawayId: $giveawayId,
            competitionId: $competitionId,
            hostPlayerId: $profile->playerId,
            title: $request->request->getString('giveaway_title'),
            pool: $request->request->getString('pool_rule'),
            repeatWinners: $request->request->getBoolean('repeat_winners'),
            excludedParticipantIds: self::strings($request->request->all('excluded')),
            prizes: $prizes,
            includeOffline: $request->request->getBoolean('include_offline'),
        ), $competitionId, $this->messageBus, $this->signal, $this->translator, 'online_giveaways.flash.saved');

        return $this->backToGiveaways($competitionId, $giveawayId);
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_map(static fn (mixed $value): string => is_string($value) ? $value : '', $values));
    }
}
