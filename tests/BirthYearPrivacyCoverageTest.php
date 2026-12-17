<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The year of birth is never shown nor shared (docs/features/player-birth-year.md, privacy policy section 23): the
 * owner sets it in Edit profile and gets it back in their own data download - nothing else reads it. Every file of
 * src/, templates/ and config/ that mentions it is listed here with its reason, so a new reader (a public query, an
 * API resource, a template) fails this test until someone decides it keeps the promise - a future age-group filter
 * included: it derives the group in SQL and never selects the year.
 */
final class BirthYearPrivacyCoverageTest extends TestCase
{
    private const array ALLOWED = [
        'src/Entity/Player.php' => 'the column itself',
        'src/Value/BirthYear.php' => 'the allowed years',
        'src/FormType/EditProfileFormType.php' => 'the owner\'s settings field',
        'src/FormData/EditProfileFormData.php' => 'the owner\'s settings field',
        'src/Controller/FinishProfileController.php' => 'leaves the field out (not asked at sign-up)',
        'src/Message/EditProfile.php' => 'the owner\'s settings',
        'src/MessageHandler/EditProfileHandler.php' => 'the owner\'s settings',
        'src/Query/GetPlayerProfile.php' => 'byUserId() only - the owner\'s own row (checked below)',
        'src/Results/PlayerProfile.php' => 'filled from the owner\'s own row only',
        'src/Services/Export/PuzzleLibraryExportBuilder.php' => 'the owner\'s own data download',
        'templates/settings/edit_profile.html.twig' => 'the owner\'s settings field',
    ];

    public function testOnlyTheListedFilesMentionTheYearOfBirth(): void
    {
        $root = dirname(__DIR__);
        $found = [];

        foreach (['src', 'templates', 'config'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory));

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->isFile() === false) {
                    continue;
                }

                $content = (string) file_get_contents($file->getPathname());

                if (preg_match('/birth_?year/i', $content) === 1) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        sort($found);
        $allowed = array_keys(self::ALLOWED);
        sort($allowed);

        self::assertSame($allowed, $found, 'A new reader of the year of birth - make sure it is never shown nor shared, then list it here with the reason');
    }

    public function testThePublicProfileQueryNeverSelectsIt(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/src/Query/GetPlayerProfile.php');

        $byId = strpos($source, 'public function byId(');
        $byUserId = strpos($source, 'public function byUserId(');
        self::assertIsInt($byId);
        self::assertIsInt($byUserId);

        $mentions = [];
        $offset = 0;

        while (($position = stripos($source, 'birth_year', $offset)) !== false) {
            $mentions[] = $position;
            $offset = $position + 1;
        }

        self::assertNotSame([], $mentions);

        foreach ($mentions as $position) {
            self::assertGreaterThan($byUserId, $position, 'birth_year may only be selected in byUserId()');
            self::assertGreaterThan($byId, $byUserId, 'byId() is expected before byUserId() in the file');
        }
    }
}
