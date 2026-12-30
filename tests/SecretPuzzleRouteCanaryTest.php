<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Every route that takes a puzzle id is either exercised with a secret competition puzzle in SecretPuzzleRoutesTest
 * (its path appears there, `{puzzleId}` written as `{id}`) or listed below with the reason it needs no guard. A new
 * puzzle route fails here until somebody decides - "move in the collections" printed a secret puzzle's name because
 * nobody had.
 */
final class SecretPuzzleRouteCanaryTest extends KernelTestCase
{
    /**
     * Route name (without the locale suffix) => why a secret puzzle needs no guard there.
     */
    private const array ALLOWED = [
        '_api_/v1/puzzles/{puzzleId}_get' => 'PuzzleDetailResponseProvider answers 404 while hide_until is ahead',
        '_api_/v1/me/puzzles/{puzzleId}/predicted-time_get' => 'numbers only, no name or picture (the 200 is a known existence signal, docs/TODO.md)',
        'admin_puzzle_approval_detail' => 'admins and moderators only; GetPuzzleApprovals leaves secret puzzles out, so the page is a 404',
        'admin_confirm_puzzle_picture' => 'admins and moderators only, POST; a puzzle whose picture is hidden answers 404 with nothing stored (ConfirmPuzzlePictureHandler) - ConfirmPuzzlePictureHandlerTest',
        'puzzle_qa_ask' => 'puzzle Q&A (FEED_QA): every statement reads the puzzle through PuzzleQaRules::sqlPuzzleOpen() (approved, PuzzleSecrecy::sqlNotSecret) - a secret or unapproved puzzle answers 404 (PuzzleQaGateTest)',
        'puzzle_qa_list' => 'puzzle Q&A (FEED_QA): PuzzleQaRules::sqlPuzzleOpen() - a secret or unapproved puzzle answers 404',
        'puzzle_qa_question' => 'puzzle Q&A (FEED_QA): GetPuzzleQa::question() reads the puzzle through PuzzleQaRules::sqlPuzzleOpen() - a secret or unapproved puzzle answers 404',
        'puzzle_qa_tip' => 'puzzle Q&A (FEED_QA): PuzzleQaRules::sqlPuzzleOpen() - a secret or unapproved puzzle answers 404',
        'admin_merge_unapproved_puzzle' => 'admins and moderators only; merges of a secret puzzle are refused (PuzzleIsStillSecret)',
        'admin_time_verification_slow_threshold' => 'admins and moderators only, POST; a secret puzzle has no card (GetSuspiciousTimeQueue leaves its times out) and is refused (PuzzleIsStillSecret)',
        'box_photo_asked' => 'one yes or no for the add form: a secret puzzle, one that does not exist and one with a picture of its box all answer the same {"ask": false} (IsBoxPhotoMissing) - ResultBoxPhotoTest',
        'first_try_conflict_resolve' => 'POST on the player\'s own results only - nothing can be recorded before the reveal',
        'legacy_add_time' => '301 to puzzle_add, which is guarded',
        'ask_owner_to_lend' => 'a favorite\'s collection page (wishlist-availability.md): SecretPuzzleAccess::assertVisible() before the puzzle is read; the ask itself only takes what GetBorrowCandidates::fromOwners() lists, never secret',
        'organization_collection_ask' => 'an organization\'s collection (organization-collections.md O14): behind CollectionAccess, then SecretPuzzleAccess::assertVisible() before the puzzle is read, like lend_puzzle; the ask itself only takes puzzles the club may lend (GetBorrowCandidates::fromOrganizations(), never secret)',
        'organization_puzzle_history' => 'who had a puzzle of an organization, its team and librarians only (O28): LoansDeskAccess, then SecretPuzzleAccess::assertVisible() before the puzzle is read',
        'organization_collection_lend' => 'an organization\'s collection, its team only (O7): SecretPuzzleAccess::assertVisible() before the puzzle is read, like lend_puzzle; LendOrganizationPuzzlesHandler refuses a puzzle not revealed yet',
        'link_suggested_puzzle_ean' => 'POST JSON, links only a puzzle the scan suggests and those queries never return a hidden or secret-picture puzzle (FindPuzzlesByBrandCodeInEanTest, FindPuzzlesByWaitingEanTest) - anything else answers 422 not_suggested; a picked puzzle for a code another one carries goes through LinkEanToPuzzle, which refuses a secret one',
        'puzzle_detail_qr' => '301 to puzzle_detail, which is guarded',
        'puzzle_qr_redirect' => 'redirect to puzzle_detail, which is guarded',
        'puzzle_qr_code_image' => 'encodes the /p/{id} link only - reads nothing about the puzzle',
        'collection_remove' => 'removes the viewer\'s own collection item - none can be added before the reveal',
        'collection_remove_at_once' => 'removes the viewer\'s own collection item - none can be added before the reveal; its Undo is guarded',
        'remove_puzzle_from_wish_list' => 'removes the viewer\'s own wishlist item - none can be added before the reveal',
        'sellswap_remove' => 'removes the viewer\'s own listing - none can be added before the reveal',
        'speedpuzzling_web_internalapi_getpuzzletags__invoke' => 'internal API (admin token); a hidden image (hide_until / hide_image_until ahead) answers 404 - PuzzleTagsInternalApiTest',
        'speedpuzzling_web_internalapi_putpuzzletagcorrection__invoke' => 'internal API (admin token); a hidden image answers 404, nothing stored - PuzzleTagsInternalApiTest',
        'speedpuzzling_web_internalapi_deletepuzzletagcorrection__invoke' => 'internal API (admin token); a hidden image answers 404 - PuzzleTagsInternalApiTest',
        'speedpuzzling_web_internalapi_getpuzzleimageanalyses__invoke' => 'internal API (admin token); a hidden image (hide_until / hide_image_until ahead) answers 404 - PuzzleImageAnalysisInternalApiTest',
        'speedpuzzling_web_internalapi_putpuzzleimageanalysis__invoke' => 'internal API (admin token); a hidden image (hide_until / hide_image_until ahead) is refused with 404, nothing stored - PuzzleImageAnalysisInternalApiTest',
        'internal_api_finished_photo' => 'internal API (admin token); a hidden puzzle\'s finished photo answers 404 (GetFinishedPhotosForAnalysis::photoPath) - FinishedPhotosInternalApiTest',
    ];

    public function testEveryPuzzleRouteIsGuardedOrExplained(): void
    {
        self::bootKernel();
        $routes = self::getContainer()->get(RouterInterface::class)->getRouteCollection();
        $guardedTest = (string) file_get_contents(__DIR__ . '/Controller/SecretPuzzleRoutesTest.php');

        $unexplained = [];
        $seen = [];

        foreach ($routes->all() as $name => $route) {
            $takesPuzzleId = false;

            foreach ($route->compile()->getPathVariables() as $variable) {
                $takesPuzzleId = $takesPuzzleId || in_array($variable, ['puzzleId', 'puzzle'], true);
            }

            if ($takesPuzzleId === false) {
                continue;
            }

            $baseName = (string) preg_replace('/\.(cs|en|es|ja|fr|de)$/', '', $name);
            $locale = $route->getDefault('_locale');

            // A localized route counts once, by its English path
            if (is_string($locale) && $locale !== 'en' && preg_match('/\.(cs|es|ja|fr|de)$/', $name) === 1) {
                continue;
            }

            $seen[$baseName] = true;
            $path = str_replace(['{puzzleId}', '{puzzle}', '{_locale}'], ['{id}', '{id}', 'en'], $route->getPath());

            if (isset(self::ALLOWED[$baseName]) || str_contains($guardedTest, "'" . $path . "'")) {
                continue;
            }

            $unexplained[] = $baseName . ' ' . $route->getPath();
        }

        self::assertSame([], $unexplained, 'Routes taking a puzzle id without a secret-puzzle test: add them to SecretPuzzleRoutesTest, or to ALLOWED here with the reason.');

        // An allowlist entry for a route that is gone hides nothing - keep the list honest
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_keys($seen))), 'Allowlisted routes that no longer exist');
    }
}
