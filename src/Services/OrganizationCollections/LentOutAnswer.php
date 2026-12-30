<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OrganizationCollections;

use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationAsks;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Results\OrganizationDetail;
use SpeedPuzzling\Web\Results\OrganizationLending\LentOutPuzzle;
use SpeedPuzzling\Web\Results\OrganizationLending\LoansDesk;
use SpeedPuzzling\Web\Value\ClubLoanAsItWas;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * What the tab "Lent out" says after something happened to one of its loans (organization-collections.md O27): its row is drawn
 * again and the page keeps its place, search and order. Without scripts the page opens again with the message.
 */
readonly final class LentOutAnswer
{
    public function __construct(
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private GetOrganization $getOrganization,
        private LoansDeskAccess $loansDeskAccess,
        private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        private GetOrganizationAsks $getOrganizationAsks,
    ) {
    }

    /**
     * The row stays until the page is left, with its Undo
     */
    public function returned(Request $request, OrganizationDetail $organization, LoansDesk $desk, LentOutPuzzle $row, UndoOffer $undo): Response
    {
        $message = match (true) {
            $row->puzzleName === null => $this->translator->trans('organization_collection.lend.returned_plain'),
            $row->loan->borrowerName === null => $this->translator->trans('organization_collection.lend.returned_unnamed', ['%puzzle%' => $row->puzzleName]),
            default => $this->translator->trans('organization_collection.lend.returned_flash', ['%puzzle%' => $row->puzzleName, '%name%' => $row->loan->borrowerName]),
        };

        if ($this->isStream($request) === false) {
            return $this->pageAgain($request, $organization, UndoOffer::FLASH, $undo->flash($message));
        }

        return $this->stream($request, $organization, $desk, $row->loan->loanId, $row, undo: $undo, spoken: $message);
    }

    public function putBack(Request $request, OrganizationDetail $organization, LoansDesk $desk, string $loanId): Response
    {
        $message = $this->translator->trans('organization_lending.put_back');

        return $this->isStream($request)
            ? $this->stream($request, $organization, $desk, $loanId, $this->rowOf($organization, $desk, $loanId), spoken: $message)
            : $this->pageAgain($request, $organization, 'success', $message);
    }

    /**
     * Handed on in the window that was opened from this row
     *
     * @throws OrganizationNotFound
     */
    public function passedOn(Request $request, string $organizationSlug, string $loanId, string $message): Response
    {
        $organization = $this->getOrganization->bySlug($organizationSlug);
        $desk = $this->loansDeskAccess->of($organization);

        return $this->stream($request, $organization, $desk, $loanId, $this->rowOf($organization, $desk, $loanId), message: $message, type: 'success');
    }

    /**
     * Somebody else was faster: its row goes
     */
    public function gone(Request $request, OrganizationDetail $organization, LoansDesk $desk, string $loanId): Response
    {
        $message = $this->translator->trans('lend_borrow.flash.no_longer_available');

        return $this->isStream($request)
            ? $this->stream($request, $organization, $desk, $loanId, null, message: $message)
            : $this->pageAgain($request, $organization, 'warning', $message);
    }

    /**
     * Undo refused because the puzzle is out again: the row shows the loan there is, and the message says who has it
     */
    public function lentAgain(Request $request, OrganizationDetail $organization, LoansDesk $desk, ClubLoanAsItWas $was): Response
    {
        $row = array_find(
            $this->getOrganizationCollectionLoans->everyOpen($organization->id, $desk->librarianId),
            static fn (LentOutPuzzle $open): bool => $open->loan->puzzleId === $was->puzzleId,
        );
        $message = $row?->puzzleName !== null && $row->loan->borrowerName !== null
            ? $this->translator->trans('organization_lending.lent_again', ['%puzzle%' => $row->puzzleName, '%name%' => $row->loan->borrowerName])
            : $this->translator->trans('organization_lending.lent_again_unnamed');

        return $this->isStream($request)
            ? $this->stream($request, $organization, $desk, $was->loanId, $row, message: $message, status: Response::HTTP_CONFLICT)
            : $this->pageAgain($request, $organization, 'warning', $message);
    }

    /**
     * Nothing was written; the page stays as it is
     */
    public function notPutBack(Request $request, OrganizationDetail $organization, LoansDesk $desk): Response
    {
        $message = $this->translator->trans('removal.undo_failed');

        return $this->isStream($request)
            ? $this->stream($request, $organization, $desk, null, null, message: $message, status: Response::HTTP_CONFLICT)
            : $this->pageAgain($request, $organization, 'warning', $message);
    }

    public function isStream(Request $request): bool
    {
        return $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT;
    }

    private function rowOf(OrganizationDetail $organization, LoansDesk $desk, string $loanId): null|LentOutPuzzle
    {
        return $this->getOrganizationCollectionLoans->everyOpen($organization->id, $desk->librarianId, loanId: $loanId)[0] ?? null;
    }

    /**
     * @param null|string $replaces the loan whose row on the page is drawn again - or taken away without a `$row`
     * @param null|string $spoken only read out: the row shows it
     */
    private function stream(
        Request $request,
        OrganizationDetail $organization,
        LoansDesk $desk,
        null|string $replaces,
        null|LentOutPuzzle $row,
        null|UndoOffer $undo = null,
        null|string $spoken = null,
        null|string $message = null,
        string $type = 'warning',
        int $status = Response::HTTP_OK,
    ): Response {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return new Response($this->twig->render('organization_lending/_lent_changed_stream.html.twig', [
            'organization' => $organization,
            'desk' => $desk,
            'replaces' => $replaces !== null ? strtolower($replaces) : null,
            'row' => $row,
            'undo' => $undo,
            'spoken' => $spoken,
            'message' => $message,
            'type' => $type,
            'waiting' => $desk->isTeam() ? $this->getOrganizationAsks->waitingFor($organization->id, $desk->playerId) : 0,
            'total' => $desk->isTeam() ? count($this->getOrganizationCollectionLoans->lentOut($organization->id)) : 0,
        ]), $status, ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE]);
    }

    private function pageAgain(Request $request, OrganizationDetail $organization, string $type, mixed $message): Response
    {
        $session = $request->getSession();
        assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $message);

        return new RedirectResponse($this->urlGenerator->generate('organization_lent_out', ['slug' => $organization->slug]), Response::HTTP_SEE_OTHER);
    }
}
