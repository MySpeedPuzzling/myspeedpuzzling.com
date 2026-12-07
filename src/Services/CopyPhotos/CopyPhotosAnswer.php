<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CopyPhotos;

use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * How every write of the photos of a copy answers (templates/copy_photos/_section.html.twig):
 *
 * - **asked for a stream** (Turbo sends `Accept: text/vnd.turbo-stream.html` with every form, the section's own script
 *   does the same, and a form inside the modal frame carries `Turbo-Frame`): a stream replacing `#copy-photos-<itemId>`
 *   - the section read again after the write, with the refusal said inside it (never an error page: inside the "Your
 *   copy" sheet that would replace the sheet and lose what was typed there);
 * - **else** (a form without JavaScript): 303 to the `return` address it came from (ReturnUrl), else the section's own
 *   page, the refusal as a flash.
 */
readonly final class CopyPhotosAnswer
{
    public function __construct(
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
    ) {
    }

    public static function streamAsked(Request $request): bool
    {
        return $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT || $request->headers->has('Turbo-Frame');
    }

    /**
     * @param null|string $error translation key of a refusal (`copy_photos.error.*`), said in the section
     * @param array<string, mixed> $context more for the section (`caption_error` - the photo id and what was typed)
     */
    public function answer(Request $request, string $collectionItemId, null|string $error = null, int $status = Response::HTTP_OK, array $context = []): Response
    {
        $return = ReturnUrl::tryFrom($request->isMethod('POST') ? $request->request->getString('return') : $request->query->getString('return'));

        if (self::streamAsked($request)) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            $html = $this->twig->render('copy_photos/_stream.html.twig', [
                ...$context,
                'item_id' => $collectionItemId,
                'return_url' => $return !== null ? (string) $return : null,
                'error' => $error !== null ? $this->translator->trans($error) : null,
            ]);

            return new Response($html, $status, [
                'Content-Type' => TurboBundle::STREAM_MEDIA_TYPE . '; charset=UTF-8',
                'Vary' => 'Accept',
            ]);
        }

        $session = $request->hasSession() ? $request->getSession() : null;

        if ($error !== null && $session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('danger', $this->translator->trans($error));
        }

        return new RedirectResponse(
            $return !== null ? (string) $return : $this->urlGenerator->generate('copy_photos_section', ['collectionItemId' => $collectionItemId]),
            Response::HTTP_SEE_OTHER,
        );
    }
}
