<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\PeopleList;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * What a page "Who can see …" gets after somebody left its list, or came back with Undo (docs/features/undo.md "People"): only
 * the row, the number and the message, so the reader stays where they are. The favourites offered above the list are left alone -
 * one line more there would move the list under the finger.
 */
readonly final class PeopleListResponder
{
    public function __construct(
        private Environment $twig,
    ) {
    }

    /**
     * Without scripts the page is opened again instead.
     */
    public function isAskedFor(Request $request): bool
    {
        return $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT;
    }

    /**
     * @param int $count how many are on the list now
     */
    public function answer(PeopleList $list, string $personId, bool $isOn, int $count, string $message, null|UndoOffer $undo = null): Response
    {
        return new Response(
            $this->twig->render('people_list/_stream.html.twig', [
                'list' => $list->value,
                'person_id' => strtolower($personId),
                'is_on' => $isOn,
                'count' => $count,
                'message' => $message,
                'undo' => $undo,
            ]),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        );
    }
}
