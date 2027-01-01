<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use DateTimeInterface;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationAnswer;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationNamedPuzzler;
use SpeedPuzzling\Web\Entity\CompetitionTeamPlace;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Entity\CompetitionTeamWish;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Entity\LiveCardToken;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Message\AddTeamPlaceName;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Message\AnswerForTeammate;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\AskForTeammate;
use SpeedPuzzling\Web\Message\CaptionCopyPhoto;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Message\ChangeRegistrationPhone;
use SpeedPuzzling\Web\Message\ChangeTeamPlaceName;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\DeclineTeamPlace;
use SpeedPuzzling\Web\Message\NameWholeTeam;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Message\RemoveLiveCardToken;
use SpeedPuzzling\Web\Message\RemovePushDevice;
use SpeedPuzzling\Web\Message\RenameGuestRegistration;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Message\SetCollectionItemCustomValues;
use SpeedPuzzling\Web\Message\SetCollectionItemsCustomValue;
use SpeedPuzzling\Web\Message\SetSolvingTimeCustomValues;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Message\WithdrawVenueCheckIn;
use SpeedPuzzling\Web\Results\CustomFieldsForm;
use SpeedPuzzling\Web\Results\Export\OwnCustomColumns;
use SpeedPuzzling\Web\Results\OwnTeammate;
use SpeedPuzzling\Web\Results\OwnWholeTeam;
use SpeedPuzzling\Web\Results\SheetChangeOutcome;
use SpeedPuzzling\Web\Results\TeamPlaceToTake;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\GuestRegistrationForm;
use SpeedPuzzling\Web\Value\LiveCardTokenCall;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Envelope;
use UnitEnum;

final class GenericObjectSerializer
{
    private const int MAX_DEPTH = 3;

    private const array SENSITIVE_PROPERTIES = [
        'password',
        // What a player wrote into their own fields, wherever an entity holding it is nested
        // (docs/features/custom-fields.md "Nothing of a value leaves the app")
        'customValues',
        // What people answered to an organiser's own questions, wherever it is nested
        // (docs/features/competitions-management/registration.md "Own questions")
        'ownAnswers',
        'ownRegistrationAnswers',
    ];

    /**
     * The same for classes whose property has too plain a name to withhold everywhere: the messages that carry a
     * player's own values, and the objects that hold them.
     *
     * @var array<class-string, list<string>>
     */
    private const array SENSITIVE_PROPERTIES_OF = [
        SetSolvingTimeCustomValues::class => ['values'],
        SetCollectionItemCustomValues::class => ['values'],
        // "Set a field…" on selected collection puzzles: the one value as typed
        SetCollectionItemsCustomValue::class => ['value'],
        CustomValues::class => ['values'],
        // What the inputs hold, and the owner's own earlier texts offered as suggestions
        CustomFieldsForm::class => ['inputs', 'suggestions'],
        OwnCustomColumns::class => ['valuesByRow'],
        // A hidden result's stored add form: the comment, co-puzzlers and the player's own field values
        // (docs/features/hidden-results.md) - HiddenResultPayload itself is covered by `customValues` above
        HiddenResult::class => ['payload'],
        // The owner's caption of a photo of their copy (docs/features/collections/home-collection/README.md)
        CaptionCopyPhoto::class => ['caption'],
        CopyPhoto::class => ['caption'],
        // The name of a puzzle only its player sees (docs/features/data-import/unlisted-puzzles.md "Added by hand")
        AddUnlistedPuzzle::class => ['name', 'brandText', 'picture', 'eans', 'brandCodes', 'place'],
        // ... and a solve on it, in the messages that carry it
        UnlistedSolve::class => ['seconds', 'day', 'people', 'firstTry', 'comment'],
        // A phone's push token (docs/features/mobile-apps/push-notifications.md) - never in Sentry
        RegisterPushDevice::class => ['token'],
        RemovePushDevice::class => ['token'],
        // Where a card on an iPhone's lock screen is changed, and the secret of the app's own calls (lock-screen.md "Tokens")
        RegisterLiveCardToken::class => ['token', 'secretHash'],
        RemoveLiveCardToken::class => ['token'],
        LiveCardToken::class => ['token', 'secretHash'],
        LiveCardTokenCall::class => ['token'],
        // The online venue (docs/features/online-competitions/venue.md §3): its passcode, the names guests typed and the
        // waiting browser's secret
        CheckInToVenue::class => ['passcode', 'typedName', 'insteadOfName', 'waitToken', 'teams'],
        AnswerVenueCheckInRequest::class => ['shownName', 'partnerNames'],
        WithdrawVenueCheckIn::class => ['waitToken'],
        UpdateOnlineVenue::class => ['passcode'],
        OnlineVenue::class => ['passcode'],
        OnlineCheckInRequest::class => ['typedName', 'insteadOfName', 'waitToken', 'teams'],
        // A registration without an account (docs/features/competitions-management/registration.md)
        GuestRegistrationForm::class => ['name', 'email', 'phone', 'teams'],
        RequestGuestRegistration::class => ['name', 'email'],
        RegistrationAnswers::class => ['phone', 'teams'],
        ChangeRegistrationPhone::class => ['phone', 'shownPhone'],
        ChangeRegistrationAnswers::class => ['answers', 'shownAnswers'],
        RegistrationOwnAnswer::class => ['text', 'optionIds', 'people'],
        CompetitionRegistrationAnswer::class => ['text', 'optionIds', 'namedPuzzlers'],
        CompetitionRegistrationNamedPuzzler::class => ['name', 'player'],
        AskForTeammate::class => ['name'],
        CompetitionTeamWish::class => ['name', 'player'],
        // A whole pair or team that one person registers: names of people who may not know of it yet, and the link of one of them
        TeamToRegister::class => ['name', 'teammates'],
        TeammateToRegister::class => ['name', 'playerId'],
        CompetitionTeamRegistration::class => ['teamName', 'teammates'],
        CompetitionTeamPlace::class => ['askedPlayer'],
        AddTeamPlaceName::class => ['name', 'pickedPlayerId'],
        ChangeTeamPlaceName::class => ['name'],
        NameWholeTeam::class => ['name'],
        AnswerForTeammate::class => ['answers', 'shownAnswers'],
        DeclineTeamPlace::class => ['token'],
        OwnTeammate::class => ['name', 'pickedPlayerId'],
        OwnWholeTeam::class => ['name'],
        TeamPlaceToTake::class => ['teamName', 'captainName', 'others'],
        CompetitionParticipant::class => ['phone'],
        RenameGuestRegistration::class => ['name', 'shownName', 'phone', 'shownPhone'],
        GuestRegistration::class => ['name', 'email', 'phone', 'teams'],
        // The organisers' participants sheet: names, addresses and phone numbers as typed into its cells
        SheetChange::class => ['name', 'from', 'to'],
        SheetChangeOutcome::class => ['current', 'parameters'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function __invoke(object $object): array
    {
        return $this->serializeObject($object, 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeObject(object $object, int $depth): array
    {
        $data = [];
        $reflection = new \ReflectionClass($object);

        foreach ($reflection->getProperties() as $property) {
            if (!$property->isInitialized($object)) {
                continue;
            }

            if (
                in_array($property->getName(), self::SENSITIVE_PROPERTIES, true)
                || in_array($property->getName(), self::SENSITIVE_PROPERTIES_OF[$object::class] ?? [], true)
            ) {
                $data[$property->getName()] = '[REDACTED]';
                continue;
            }

            $value = $property->getValue($object);
            $data[$property->getName()] = $this->formatValue($value, $depth);
        }

        return $data;
    }

    private function formatValue(mixed $value, int $depth): mixed
    {
        return match (true) {
            $value === null, is_bool($value), is_int($value), is_float($value) => $value,
            is_string($value) => $value,
            $value instanceof UuidInterface => $value->toString(),
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof UnitEnum => $value->name,
            $value instanceof UploadedFile => $value->getClientOriginalName(),
            $value instanceof Envelope => $this->formatEnvelope($value, $depth),
            is_array($value) => $this->formatArray($value, $depth),
            is_object($value) && $depth < self::MAX_DEPTH => $this->serializeObject($value, $depth + 1),
            is_object($value) => $this->formatObjectSummary($value),
            default => '...',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEnvelope(Envelope $envelope, int $depth): array
    {
        return [
            'message' => $this->formatValue($envelope->getMessage(), $depth),
        ];
    }

    private function formatObjectSummary(object $object): string
    {
        $className = $object::class;

        try {
            $reflection = new \ReflectionClass($object);
            if ($reflection->hasProperty('id')) {
                $property = $reflection->getProperty('id');
                if ($property->isInitialized($object)) {
                    $id = $property->getValue($object);
                    if ($id instanceof UuidInterface) {
                        return $className . '(' . $id->toString() . ')';
                    }
                }
            }
        } catch (\ReflectionException) {
            // Fallback to class name only
        }

        return $className;
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private function formatArray(array $value, int $depth): array
    {
        return array_map(
            fn(mixed $v): mixed => $this->formatValue($v, $depth),
            $value,
        );
    }
}
