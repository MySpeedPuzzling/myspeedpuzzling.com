<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The Messages list is a class B page in the apps (docs/features/mobile-apps/native-chrome.md "Messages as B"): Back shows
 * the copy Turbo kept, so the tapped conversation must already be read in it. conversation_list_controller.js readOnTap
 * takes the unread marks away before the visit starts (tests/conversation-list-read-harness.mjs, the real Stimulus).
 */
final class ConversationListReadScriptTest extends TestCase
{
    public function testTheTappedConversationIsReadBeforeTheVisitStarts(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/conversation-list-read-harness.mjs']);
        $process->mustRun();

        /** @var array{atVisit: array<string, mixed>, read: array<string, mixed>} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['unread' => false, 'name' => 'fw-bold', 'preview' => 'small text-truncate text-muted', 'badge' => false], $result['atVisit']);
        // A row already read stays as it was
        self::assertSame(['unread' => false, 'name' => 'fw-bold', 'preview' => 'small text-truncate text-muted', 'badge' => false], $result['read']);
    }
}
