<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * The answer every comment POST gives (docs/features/home-feed/phase-4-comments.md "Fresh state"): with the Turbo Stream
 * Accept header, streams into the same document - the thread block re-read and morphed, every count of the result on
 * the page (the feed card under the modal too), the hidden status line; without it a 303 back to the thread (a
 * full-page form POST never answers 200), or a 422 page with the error.
 */
readonly final class ResultCommentAnswer
{
    public function __construct(
        private ResultCommentsPage $resultCommentsPage,
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function respond(
        Request $request,
        string $timeId,
        null|string $status,
        null|string $error = null,
        string $text = '',
        int $errorStatus = Response::HTTP_UNPROCESSABLE_ENTITY,
        null|string $parentId = null,
    ): Response {
        $page = $this->resultCommentsPage->forResult($timeId);
        $isStream = str_contains((string) $request->headers->get('Accept'), 'text/vnd.turbo-stream.html');

        if ($isStream) {
            $response = new Response($this->twig->render('result_comments/_answer.stream.html.twig', [
                'page' => $page,
                'time_id' => strtolower($timeId),
                'status' => $status,
                'error' => $error,
                'text' => $text,
                'parent_id' => $parentId,
            ]), $error !== null ? $errorStatus : Response::HTTP_OK);
            $response->headers->set('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        } elseif ($error !== null && $page !== null) {
            $response = new Response($this->twig->render('result_comments/thread.html.twig', [
                'page' => $page,
                'error' => $error,
                'text' => $text,
            ]), $errorStatus);
        } else {
            $back = ReturnUrl::tryFrom($request->request->getString('return'));
            $url = $back !== null
                ? (string) $back
                : $this->urlGenerator->generate('puzzle_result_detail', ['timeId' => strtolower($timeId)]) . '#comments-' . strtolower($timeId);
            $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
