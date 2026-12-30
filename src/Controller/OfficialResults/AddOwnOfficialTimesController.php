<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OfficialResults;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Results\SavedOfficialTimes;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundResults\OwnOfficialTimes;
use SpeedPuzzling\Web\Services\RoundResults\SaveOfficialTimesTogether;
use SpeedPuzzling\Web\Value\OfficialTimeChoice;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Add these 9 times" of "Your official times" (docs/features/competitions-management/official-results.md "Several at once"):
 * saves the ticked rows for the signed-in player and answers with the list, which says what became of them. The form sends
 * only which rows, with the result each said, and which were a first try - the times are read here again.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddOwnOfficialTimesController extends AbstractController
{
    public function __construct(
        private readonly OwnOfficialTimes $ownOfficialTimes,
        private readonly SaveOfficialTimesTogether $saveOfficialTimesTogether,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/tvoje-oficialni-casy/{competitionId}',
            'en' => '/en/your-official-times/{competitionId}',
            'es' => '/es/tus-tiempos-oficiales/{competitionId}',
            'ja' => '/ja/your-official-times/{competitionId}',
            'fr' => '/fr/vos-temps-officiels/{competitionId}',
            'de' => '/de/deine-offiziellen-zeiten/{competitionId}',
        ],
        name: 'add_own_official_times',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $competitionId = strtolower($competitionId);

        if ($profile === null) {
            return $this->redirectToRoute('my_profile');
        }

        // As the list itself. An answer kept for a list that is not there would be said when the event is public again
        if ($this->ownOfficialTimes->hasList($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        if ($this->isCsrfTokenValid('own_official_times_' . $competitionId, $request->request->getString('_token'))) {
            $choices = [];

            foreach ($request->request->all('times') as $value) {
                $choice = OfficialTimeChoice::tryFrom($value);

                if ($choice !== null) {
                    $choices[$choice->key()] = $choice;
                }
            }

            $firstTries = $request->request->getBoolean('all_first_tries')
                ? array_keys($choices)
                : array_values(array_filter($request->request->all('first_tries'), is_string(...)));
            $saved = $this->saveOfficialTimesTogether->save($profile->playerId, $competitionId, array_values($choices), $firstTries);
        } else {
            $saved = new SavedOfficialTimes(sentTooLate: true);
        }

        $request->getSession()->set(SavedOfficialTimes::SESSION_KEY . $competitionId, $saved->toArray());

        return $this->redirectToRoute('own_official_times', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
    }
}
