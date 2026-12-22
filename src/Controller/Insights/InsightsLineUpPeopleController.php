<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Insights;

use SpeedPuzzling\Web\Services\Insights\InsightsFrameRequest;
use SpeedPuzzling\Web\Services\Insights\LineUpSynergies;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Value\EstimateCardRequest;
use SpeedPuzzling\Web\Value\InsightsLazyPart;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Find someone or set up a team" of the Insights section 13, loaded when it is opened. Two frames of one address: the
 * people to choose (ViewerLineUps::peopleToChoose(): co-puzzlers and favourites with a solo pace the viewer may see,
 * nobody blocked either way) and, in RESULT_FRAME_ID, the line-up of the people ticked (`with[]` = their codes, never
 * player ids) - what they did together, and what their solo paces predict on an average puzzle. Members only.
 */
final class InsightsLineUpPeopleController extends AbstractController
{
    public const string FRAME_ID = 'insights-line-up-people';
    public const string RESULT_FRAME_ID = 'insights-line-up-result';

    /** The piece count of the combined pace - the most common one */
    public const int PIECES = 500;

    public function __construct(
        readonly private InsightsFrameRequest $insightsFrameRequest,
        readonly private ViewerLineUps $viewerLineUps,
        readonly private LineUpSynergies $lineUpSynergies,
    ) {
    }

    #[Route(
        path: '/{_locale}/insights/pairs-and-teams/people',
        name: 'insights_line_up_people',
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $context = $this->insightsFrameRequest->context($request, InsightsLazyPart::Pairs);
        $redirect = $this->insightsFrameRequest->pageRedirect($request, $context);

        if ($redirect !== null) {
            return $redirect;
        }

        if ($context->isMember === false) {
            throw $this->createNotFoundException();
        }

        if ($request->headers->get('Turbo-Frame') !== self::RESULT_FRAME_ID) {
            return InsightsFrameRequest::privateResponse($this->render('insights/frames/_line_up_people.html.twig', [
                'people' => $this->viewerLineUps->peopleToChoose($context->profile),
                'max' => ViewerLineUps::MAX_NEW_LINE_UP_SIZE - 1,
            ]));
        }

        $codes = EstimateCardRequest::fromQuery($request->query->all()['with'] ?? null);
        $lineUp = $codes !== [] ? $this->viewerLineUps->newLineUp($context->profile, $codes) : null;

        return InsightsFrameRequest::privateResponse($this->render('insights/frames/_line_up_result.html.twig', [
            'line_up' => $lineUp,
            'pieces' => self::PIECES,
            'can_pick_puzzle' => $context->predictionsAllowed,
            'pace' => $lineUp !== null && $context->predictionsAllowed ? $this->lineUpSynergies->combinedPace($lineUp->playerIds, self::PIECES) : null,
        ]));
    }
}
