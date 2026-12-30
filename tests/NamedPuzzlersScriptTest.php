<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Results\RegistrationQuestionField;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Twig\Environment;

/**
 * Naming other puzzlers in a question of the organisers (docs/features/competitions-management/registration.md "Own questions"): the
 * real template with the real scripts in jsdom (tests/named-puzzlers-harness.mjs). What is kept of it is
 * RegistrationOwnQuestionsControllerTest's.
 */
final class NamedPuzzlersScriptTest extends KernelTestCase
{
    public function testNamingOthers(): void
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/'));
        $question = new RegistrationQuestion('018d0005-0000-0000-0000-000000000001', RegistrationQuestionKind::People, 'Who with?', isRequired: true, maxPeople: 3);
        $field = self::getContainer()->get(Environment::class)->render('_registration_question.html.twig', [
            'field' => new RegistrationQuestionField(new RegistrationQuestionAsked($question), new RegistrationOwnAnswer(), isNeeded: true, offersNotKnownYet: true),
            'suggests' => true,
        ]);
        $page = '<form>' . str_replace('data-named-puzzlers-me-value=""', 'data-named-puzzlers-me-value="me"', $field) . '<button>Save</button></form>';

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/named-puzzlers-harness.mjs'], input: $page);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, string> $said */
        $said = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(7, $said);
        self::assertSame(array_fill_keys(array_keys($said), 'ok'), $said);
    }
}
