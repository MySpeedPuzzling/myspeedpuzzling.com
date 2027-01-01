<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\InternalApi;

use SpeedPuzzling\Web\Query\GetPlacesOfName;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Results\DeletedNames\PlacesOfName;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Value\ParticipantNames\NamePlaceKind;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the internal API says about the places of a name (docs/features/internal-api.md "A person's name").
 */
readonly final class PersonNamesApi
{
    public function __construct(
        private GetPlacesOfName $getPlacesOfName,
        private DeletedNameKey $deletedNameKey,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function find(string $name): PlacesOfName
    {
        return $this->getPlacesOfName->ofName($this->deletedNameKey->of($name));
    }

    /**
     * Only a participant of an event has the switch; somebody removed from it stands nowhere in public
     */
    public static function canBeHidden(NamePlace $place): bool
    {
        return $place->kind === NamePlaceKind::Participant && $place->isRemoved === false;
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(string $name, PlacesOfName $found): array
    {
        return [
            'fingerprint' => $found->fingerprint(),
            'oneWord' => $found->isOneWord,
            'places' => array_map($this->place(...), $found->places),
            'accounts' => array_map(fn (array $account): array => [
                'playerId' => strtolower($account['id']),
                'name' => $account['name'],
                'url' => $this->urlGenerator->generate('player_profile', ['playerId' => $account['id'], '_locale' => 'en'], UrlGeneratorInterface::ABSOLUTE_URL),
            ], $found->accounts),
            'inPageText' => $found->isInPageText,
            'deletedBefore' => $this->getPlacesOfName->deletedBefore($this->deletedNameKey->of($name)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function place(NamePlace $place): array
    {
        return [
            'ref' => $place->reference(),
            'kind' => $place->kind->value,
            'name' => $place->name,
            'where' => $this->translator->trans('participants_sheet_delete_name.place.' . $place->kind->value, [
                '%where%' => $place->where,
                '%count%' => $place->count ?? 0,
            ], locale: 'en'),
            'competitionId' => $place->competitionId,
            'leagueId' => $place->leagueId,
            'tiedById' => $place->isTheirs,
            'canBeHidden' => self::canBeHidden($place),
            'hidden' => $place->isHidden,
            'removed' => $place->isRemoved,
        ];
    }
}
