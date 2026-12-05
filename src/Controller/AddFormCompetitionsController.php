<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\CompetitionChoicesBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The add form's "Competition / event" picker options - every publicly visible one-time event and series
 * (CompetitionChoicesBuilder, the same list for everybody), fetched by the page after it has drawn instead of being
 * part of every add form (competition_picker_controller.js `data-competition-options-url`; the form embeds only the
 * option it opens with). Editions are found by typing (competition_picker_editions) as before.
 *
 * The ETag is the answer's own hash: a 304 saves the transfer (the list is read either way - it depends on today and
 * on every event, there is no cheaper fingerprint). Revalidated every time (no-cache): an event approved a minute ago
 * is offered by the next form.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddFormCompetitionsController extends AbstractController
{
    public function __construct(
        readonly private CompetitionChoicesBuilder $competitionChoicesBuilder,
    ) {
    }

    #[Route(
        path: '/{_locale}/add-form-competitions.json',
        name: 'add_form_competitions',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $choices = $this->competitionChoicesBuilder->build();

        $response = new JsonResponse([
            'options' => $choices->options(),
            'optgroups' => $choices->optgroups(),
        ]);

        $response->setEtag(sha1((string) $response->getContent()));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
        $response->isNotModified($request);

        return $response;
    }
}
