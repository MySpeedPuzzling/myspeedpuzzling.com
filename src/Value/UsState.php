<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A US state (or DC) as its ISO 3166-2 subdivision code - what `player.subdivision_code` and
 * `competition(_series).location_subdivision_code` store (docs/features/us-states.md). A state exists only while the
 * country is the US: forCountry() is the one gate the entities and forms go through. Another country's subdivisions
 * would be one more enum behind the same columns.
 */
enum UsState: string
{
    case AL = 'US-AL';
    case AK = 'US-AK';
    case AZ = 'US-AZ';
    case AR = 'US-AR';
    case CA = 'US-CA';
    case CO = 'US-CO';
    case CT = 'US-CT';
    case DE = 'US-DE';
    case DC = 'US-DC';
    case FL = 'US-FL';
    case GA = 'US-GA';
    case HI = 'US-HI';
    case ID = 'US-ID';
    case IL = 'US-IL';
    case IN = 'US-IN';
    case IA = 'US-IA';
    case KS = 'US-KS';
    case KY = 'US-KY';
    case LA = 'US-LA';
    case ME = 'US-ME';
    case MD = 'US-MD';
    case MA = 'US-MA';
    case MI = 'US-MI';
    case MN = 'US-MN';
    case MS = 'US-MS';
    case MO = 'US-MO';
    case MT = 'US-MT';
    case NE = 'US-NE';
    case NV = 'US-NV';
    case NH = 'US-NH';
    case NJ = 'US-NJ';
    case NM = 'US-NM';
    case NY = 'US-NY';
    case NC = 'US-NC';
    case ND = 'US-ND';
    case OH = 'US-OH';
    case OK = 'US-OK';
    case OR = 'US-OR';
    case PA = 'US-PA';
    case RI = 'US-RI';
    case SC = 'US-SC';
    case SD = 'US-SD';
    case TN = 'US-TN';
    case TX = 'US-TX';
    case UT = 'US-UT';
    case VT = 'US-VT';
    case VA = 'US-VA';
    case WA = 'US-WA';
    case WV = 'US-WV';
    case WI = 'US-WI';
    case WY = 'US-WY';

    /**
     * `US-WI`, `us-wi`, `WI` or `wi` - anything else is null.
     */
    public static function fromCode(mixed $code): null|self
    {
        if (!is_string($code)) {
            return null;
        }

        $code = strtoupper(trim($code));

        if ($code === '') {
            return null;
        }

        if (!str_starts_with($code, 'US-')) {
            $code = 'US-' . $code;
        }

        return self::tryFrom($code);
    }

    /**
     * The state only while the country is the US (a lower-case country code, as stored).
     */
    public static function forCountry(null|string $countryCode, mixed $code): null|self
    {
        if ($countryCode === null || strtolower($countryCode) !== CountryCode::us->name) {
            return null;
        }

        return self::fromCode($code);
    }

    /**
     * Form choices: name => ISO code, alphabetical.
     *
     * @return array<string, string>
     */
    public static function choices(): array
    {
        $choices = [];

        foreach (self::cases() as $state) {
            $choices[$state->label()] = $state->value;
        }

        ksort($choices);

        return $choices;
    }

    /**
     * `WI` - what a page shows next to the flag
     */
    public function shortCode(): string
    {
        return $this->name;
    }

    /**
     * `wi` - the events page scope key part and the `?state=` value
     */
    public function urlCode(): string
    {
        return strtolower($this->name);
    }

    /**
     * The English name - proper nouns, the same in every locale for now (docs/features/us-states.md).
     */
    public function label(): string
    {
        return match ($this) {
            self::AL => 'Alabama',
            self::AK => 'Alaska',
            self::AZ => 'Arizona',
            self::AR => 'Arkansas',
            self::CA => 'California',
            self::CO => 'Colorado',
            self::CT => 'Connecticut',
            self::DE => 'Delaware',
            self::DC => 'District of Columbia',
            self::FL => 'Florida',
            self::GA => 'Georgia',
            self::HI => 'Hawaii',
            self::ID => 'Idaho',
            self::IL => 'Illinois',
            self::IN => 'Indiana',
            self::IA => 'Iowa',
            self::KS => 'Kansas',
            self::KY => 'Kentucky',
            self::LA => 'Louisiana',
            self::ME => 'Maine',
            self::MD => 'Maryland',
            self::MA => 'Massachusetts',
            self::MI => 'Michigan',
            self::MN => 'Minnesota',
            self::MS => 'Mississippi',
            self::MO => 'Missouri',
            self::MT => 'Montana',
            self::NE => 'Nebraska',
            self::NV => 'Nevada',
            self::NH => 'New Hampshire',
            self::NJ => 'New Jersey',
            self::NM => 'New Mexico',
            self::NY => 'New York',
            self::NC => 'North Carolina',
            self::ND => 'North Dakota',
            self::OH => 'Ohio',
            self::OK => 'Oklahoma',
            self::OR => 'Oregon',
            self::PA => 'Pennsylvania',
            self::RI => 'Rhode Island',
            self::SC => 'South Carolina',
            self::SD => 'South Dakota',
            self::TN => 'Tennessee',
            self::TX => 'Texas',
            self::UT => 'Utah',
            self::VT => 'Vermont',
            self::VA => 'Virginia',
            self::WA => 'Washington',
            self::WV => 'West Virginia',
            self::WI => 'Wisconsin',
            self::WY => 'Wyoming',
        };
    }
}
