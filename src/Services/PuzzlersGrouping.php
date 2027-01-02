<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\PuzzlersGroup;
use SpeedPuzzling\Web\Value\TeamComposition;

readonly final class PuzzlersGrouping
{
    /** How many people the pickers take beside the player: of the add form, and of a stopwatch */
    public const int MOST_CO_PUZZLERS = 15;

    public function __construct(
        private PlayerRepository $playerRepository,
    ) {
    }

    /**
     * @param array<string> $teamPlayers
     *
     * @throws CanNotAssembleEmptyGroup
     */
    public function assembleGroup(Player $player, array $teamPlayers): null|PuzzlersGroup
    {
        $teamPlayers = self::splitInputs($teamPlayers);

        if (count($teamPlayers) === 0) {
            return null;
        }

        $teamPlayers = array_unique($teamPlayers);
        $puzzlers = array_map(
            fn(string $playerCodeOrName): Puzzler => $this->getPuzzlerFromUserInput($playerCodeOrName),
            $teamPlayers,
        );

        // Filter out player itself (it is added later)
        $puzzlers = array_filter(
            $puzzlers,
            static fn(Puzzler $puzzler): bool => $puzzler->playerId !== $player->id->toString(),
        );

        if (count($puzzlers) === 0) {
            throw new CanNotAssembleEmptyGroup();
        }

        // Add self to the group (as first)
        array_unshift($puzzlers, new Puzzler(
            playerId: $player->id->toString(),
            playerName: null,
            playerCode: null,
            playerCountry: null,
            isPrivate: $player->isPrivate,
        ));

        return new PuzzlersGroup(null, $puzzlers);
    }

    /**
     * The stored co-puzzlers of a result as the inputs assembleGroup() reads - for an edit that leaves its people as
     * they are. Whoever tracked it is not among them, assembleGroup() puts them first.
     *
     * @return list<string>
     */
    public function inputsOf(PuzzleSolvingTime $solvingTime): array
    {
        $inputs = [];

        foreach ($solvingTime->team->puzzlers ?? [] as $puzzler) {
            if ($puzzler->playerId === null) {
                $inputs[] = $puzzler->playerName ?? '';
            } elseif ($puzzler->playerId !== $solvingTime->player?->id->toString()) {
                $inputs[] = '#' . $this->playerRepository->get($puzzler->playerId)->code;
            }
        }

        return $inputs;
    }

    /**
     * The registered players among the co-puzzler inputs, read exactly like assembleGroup() reads them -
     * for checks that must not create anything (the first-try rules).
     *
     * @param array<string> $teamPlayers
     * @return list<string>
     */
    public function registeredPlayerIds(array $teamPlayers): array
    {
        $ids = [];

        foreach (array_unique(self::splitInputs($teamPlayers)) as $playerCodeOrName) {
            $puzzler = $this->getPuzzlerFromUserInput($playerCodeOrName);

            if ($puzzler->playerId !== null) {
                $ids[] = $puzzler->playerId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Everybody of a result with these co-puzzler inputs, before the group is assembled. Never fewer than assembleGroup() finds
     * (it leaves out doubles and the player themself), so a pace judged with it refuses nothing the save would take
     *
     * @param array<mixed> $teamPlayers
     */
    public static function atMostPeople(array $teamPlayers): int
    {
        return 1 + count(self::splitInputs($teamPlayers));
    }

    /**
     * One co-puzzler input holds one person - "Anna, Ben, Clara" typed into the guest box are three guests,
     * never one guest of that name (a pair saved instead of a team of four). Every reader of the inputs splits
     * the same way: the group, the first-try rules and the pace check's head count.
     *
     * @param array<mixed> $teamPlayers
     * @return list<string>
     */
    public static function splitInputs(array $teamPlayers): array
    {
        $inputs = [];

        foreach ($teamPlayers as $input) {
            if (is_string($input) === false) {
                continue;
            }

            foreach (explode(',', $input) as $part) {
                $part = trim($part);

                if ($part !== '') {
                    $inputs[] = $part;
                }
            }
        }

        return $inputs;
    }

    /**
     * Whether one of the names typed is longer than a pair or team can keep - asked by every form that takes the inputs, so
     * it is a mistake there and not a failed save
     *
     * @param array<mixed> $teamPlayers
     */
    public static function hasTooLongName(array $teamPlayers): bool
    {
        return array_any(self::splitInputs($teamPlayers), static fn (string $input): bool => mb_strlen($input) > TeamComposition::LONGEST_GUEST_NAME);
    }

    private function getPuzzlerFromUserInput(string $playerCodeOrName): Puzzler
    {
        $isRegisteredPlayer = str_starts_with($playerCodeOrName, '#');

        // Can start with hashtag and contains space on the end
        $playerCodeOrName = trim($playerCodeOrName, "\# \t\n\r\0");

        try {
            // Do not look up for players when not starting with #
            if ($isRegisteredPlayer === false) {
                throw new PlayerNotFound();
            }

            $player = $this->playerRepository->getByCode($playerCodeOrName);

            return new Puzzler(
                playerId: $player->id->toString(),
                playerName: null,
                playerCode: $player->code,
                playerCountry: CountryCode::fromCode($player->country),
                isPrivate: $player->isPrivate,
            );
        } catch (PlayerNotFound) {
            return new Puzzler(
                playerId: null,
                playerName: $playerCodeOrName,
                playerCode: null,
                playerCountry: null,
                isPrivate: false,
            );
        }
    }
}
