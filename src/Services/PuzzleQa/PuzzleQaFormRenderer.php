<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleQa;

use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaSection;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\PuzzleQaLanguage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * The ask, tip and edit forms (docs/features/home-feed/phase-5-puzzle-qa.md "Asking and tipping"): the site modal on the
 * web (explicit `action:` - CLAUDE.md Turbo gotcha 1), a page everywhere else - the apps open that page in a native modal
 * (NativePathConfiguration::QA_FORM_ROUTES). The field first, then the language, the button and the muted lines.
 */
readonly final class PuzzleQaFormRenderer
{
    public function __construct(
        private Environment $twig,
        private PlatformDetector $platformDetector,
    ) {
    }

    public function render(
        Request $request,
        PuzzleQaKind $kind,
        PuzzleOverview $puzzle,
        string $action,
        string $text,
        string $language,
        null|string $countryCode,
        bool $isPrivate,
        null|string $error = null,
        int $status = Response::HTTP_OK,
        null|PuzzleQaSection $section = null,
        bool $isEdit = false,
        null|string $openQuestionId = null,
    ): Response {
        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        $response = new Response($this->twig->render($inModal ? 'puzzle_qa/form_modal.html.twig' : 'puzzle_qa/form.html.twig', [
            'kind' => $kind->value,
            'puzzle' => $puzzle,
            'action' => $action,
            'text' => $text,
            'language' => $language,
            'languages' => PuzzleQaLanguage::choicesFor($countryCode),
            'max_length' => $kind->maxLength(),
            'is_private' => $isPrivate,
            'error' => $error,
            'section' => $section,
            'is_edit' => $isEdit,
            'open_question_id' => $openQuestionId,
            'native_modal' => $this->platformDetector->isNativeApp(),
        ]), $status);

        return PuzzleQaResponder::private($response);
    }
}
