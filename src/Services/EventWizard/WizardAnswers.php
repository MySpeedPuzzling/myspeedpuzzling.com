<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Answers of a wizard's step the draft itself has no place for, kept in the session until they are used: "Part of one of
 * your series?" (asked on Basics, applied when the event is published or kept - a date of a series has no wizard steps)
 * and "A pool to pick from" without a puzzle yet. Anything lost with the session is asked again, never guessed:
 * null = not answered here.
 */
readonly final class WizardAnswers
{
    private const string SESSION_KEY = 'wizard_answers';

    // The drafts worked on last - a session is no archive
    private const int DRAFTS = 20;

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function of(string $draftId, string $question): null|string
    {
        return $this->all($this->requestStack->getSession())[strtolower($draftId)][$question] ?? null;
    }

    public function remember(string $draftId, string $question, string $answer): void
    {
        $session = $this->requestStack->getSession();
        $all = $this->all($session);
        $answers = $all[strtolower($draftId)] ?? [];

        if (($answers[$question] ?? null) === $answer) {
            return;
        }

        unset($all[strtolower($draftId)]);
        $all[strtolower($draftId)] = [...$answers, $question => $answer];
        $session->set(self::SESSION_KEY, array_slice($all, -self::DRAFTS, null, true));
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function all(SessionInterface $session): array
    {
        /** @var array<string, array<string, string>> $all */
        $all = $session->get(self::SESSION_KEY, []);

        return $all;
    }
}
