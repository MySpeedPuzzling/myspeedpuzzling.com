<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * "An online evening" (OnlineEveningFormType, creation-wizard.md "An online evening"): what must be asked - the name, the
 * day, the rounds with their puzzles and how people take part. The zone is asked only where the organisation's country
 * keeps several clocks (or it has none); a description and a series sit under "More options".
 */
final class OnlineEveningFormData
{
    public const int MAX_ROUNDS = 6;

    // The new event's id, made when the page is shown: the same page sent again creates nothing twice
    public null|string $draftId = null;

    #[Assert\NotBlank(message: 'organizer_form.name_required')]
    #[Assert\Length(max: 255, maxMessage: 'organizer_form.too_long')]
    public null|string $name = null;

    #[Assert\NotNull(message: 'organizer_form.first_day_required')]
    public null|DateTimeImmutable $day = null;

    public null|string $timezone = null;

    /** @var array<int, OnlineEveningRoundFormData> */
    #[Assert\Valid]
    #[Assert\Count(min: 1, max: self::MAX_ROUNDS)]
    public array $rounds = [];

    #[Assert\NotNull]
    public null|OnlineCameraMode $cameraMode = OnlineCameraMode::Required;

    #[Assert\Length(max: 5000, maxMessage: 'organizer_form.too_long')]
    public null|string $description = null;

    // "Part of one of your series?" - one of the organisation's online series, null = an event on its own
    public null|string $series = null;
}
