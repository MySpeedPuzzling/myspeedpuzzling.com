<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Collator;
use Symfony\Component\Intl\Countries;

enum CountryCode: string
{
    case af = 'Afghanistan';
    case al = 'Albania';
    case dz = 'Algeria';
    case as = 'American Samoa';
    case ad = 'Andorra';
    case ao = 'Angola';
    case ai = 'Anguilla';
    case aq = 'Antarctica';
    case ag = 'Antigua and Barbuda';
    case ar = 'Argentina';
    case am = 'Armenia';
    case aw = 'Aruba';
    case au = 'Australia';
    case at = 'Austria';
    case az = 'Azerbaijan';
    case bs = 'Bahamas';
    case bh = 'Bahrain';
    case bd = 'Bangladesh';
    case bb = 'Barbados';
    case by = 'Belarus';
    case be = 'Belgium';
    case bz = 'Belize';
    case bj = 'Benin';
    case bm = 'Bermuda';
    case bt = 'Bhutan';
    case bo = 'Bolivia (Plurinational State of)';
    case bq = 'Bonaire, Sint Eustatius and Saba';
    case ba = 'Bosnia and Herzegovina';
    case bw = 'Botswana';
    case bv = 'Bouvet Island';
    case br = 'Brazil';
    case io = 'British Indian Ocean Territory';
    case bn = 'Brunei Darussalam';
    case bg = 'Bulgaria';
    case bf = 'Burkina Faso';
    case bi = 'Burundi';
    case cv = 'Cabo Verde';
    case kh = 'Cambodia';
    case cm = 'Cameroon';
    case ca = 'Canada';
    case ky = 'Cayman Islands';
    case cf = 'Central African Republic';
    case td = 'Chad';
    case cl = 'Chile';
    case cn = 'China';
    case cx = 'Christmas Island';
    case cc = 'Cocos (Keeling) Islands';
    case co = 'Colombia';
    case km = 'Comoros';
    case cd = 'Congo (the Democratic Republic of the)';
    case cg = 'Congo';
    case ck = 'Cook Islands';
    case cr = 'Costa Rica';
    case hr = 'Croatia';
    case cu = 'Cuba';
    case cw = 'Curaçao';
    case cy = 'Cyprus';
    case cz = 'Czechia';
    case ci = 'Côte d\'Ivoire';
    case dk = 'Denmark';
    case dj = 'Djibouti';
    case dm = 'Dominica';
    case do = 'Dominican Republic';
    case ec = 'Ecuador';
    case eg = 'Egypt';
    case sv = 'El Salvador';
    case gq = 'Equatorial Guinea';
    case er = 'Eritrea';
    case ee = 'Estonia';
    case sz = 'Eswatini';
    case et = 'Ethiopia';
    case fk = 'Falkland Islands [Malvinas]';
    case fo = 'Faroe Islands';
    case fj = 'Fiji';
    case fi = 'Finland';
    case fr = 'France';
    case gf = 'French Guiana';
    case pf = 'French Polynesia';
    case tf = 'French Southern Territories';
    case ga = 'Gabon';
    case gm = 'Gambia';
    case ge = 'Georgia';
    case de = 'Germany';
    case gh = 'Ghana';
    case gi = 'Gibraltar';
    case gr = 'Greece';
    case gl = 'Greenland';
    case gd = 'Grenada';
    case gp = 'Guadeloupe';
    case gu = 'Guam';
    case gt = 'Guatemala';
    case gg = 'Guernsey';
    case gn = 'Guinea';
    case gw = 'Guinea-Bissau';
    case gy = 'Guyana';
    case ht = 'Haiti';
    case hm = 'Heard Island and McDonald Islands';
    case va = 'Holy See';
    case hn = 'Honduras';
    case hk = 'Hong Kong';
    case hu = 'Hungary';
    case is = 'Iceland';
    case in = 'India';
    case id = 'Indonesia';
    case ir = 'Iran (Islamic Republic of)';
    case iq = 'Iraq';
    case ie = 'Ireland';
    case im = 'Isle of Man';
    case il = 'Israel';
    case it = 'Italy';
    case jm = 'Jamaica';
    case jp = 'Japan';
    case je = 'Jersey';
    case jo = 'Jordan';
    case kz = 'Kazakhstan';
    case ke = 'Kenya';
    case ki = 'Kiribati';
    case kp = 'Korea (the Democratic People\'s Republic of)';
    case kr = 'Korea (the Republic of)';
    case kw = 'Kuwait';
    case kg = 'Kyrgyzstan';
    case la = 'Lao People\'s Democratic Republic';
    case lv = 'Latvia';
    case lb = 'Lebanon';
    case ls = 'Lesotho';
    case lr = 'Liberia';
    case ly = 'Libya';
    case li = 'Liechtenstein';
    case lt = 'Lithuania';
    case lu = 'Luxembourg';
    case mo = 'Macao';
    case mg = 'Madagascar';
    case mw = 'Malawi';
    case my = 'Malaysia';
    case mv = 'Maldives';
    case ml = 'Mali';
    case mt = 'Malta';
    case mh = 'Marshall Islands';
    case mq = 'Martinique';
    case mr = 'Mauritania';
    case mu = 'Mauritius';
    case yt = 'Mayotte';
    case mx = 'Mexico';
    case fm = 'Micronesia (Federated States of)';
    case md = 'Moldova (the Republic of)';
    case mc = 'Monaco';
    case mn = 'Mongolia';
    case me = 'Montenegro';
    case ms = 'Montserrat';
    case ma = 'Morocco';
    case mz = 'Mozambique';
    case mm = 'Myanmar';
    case na = 'Namibia';
    case nr = 'Nauru';
    case np = 'Nepal';
    case nl = 'Netherlands (Kingdom of the)';
    case nc = 'New Caledonia';
    case nz = 'New Zealand';
    case ni = 'Nicaragua';
    case ne = 'Niger';
    case ng = 'Nigeria';
    case nu = 'Niue';
    case nf = 'Norfolk Island';
    case mk = 'North Macedonia';
    case mp = 'Northern Mariana Islands';
    case no = 'Norway';
    case om = 'Oman';
    case pk = 'Pakistan';
    case pw = 'Palau';
    case ps = 'Palestine, State of';
    case pa = 'Panama';
    case pg = 'Papua New Guinea';
    case py = 'Paraguay';
    case pe = 'Peru';
    case ph = 'Philippines';
    case pn = 'Pitcairn';
    case pl = 'Poland';
    case pt = 'Portugal';
    case pr = 'Puerto Rico';
    case qa = 'Qatar';
    case ro = 'Romania';
    case ru = 'Russian Federation';
    case rw = 'Rwanda';
    case re = 'Réunion';
    case bl = 'Saint Barthélemy';
    case sh = 'Saint Helena, Ascension and Tristan da Cunha';
    case kn = 'Saint Kitts and Nevis';
    case lc = 'Saint Lucia';
    case mf = 'Saint Martin (French part)';
    case pm = 'Saint Pierre and Miquelon';
    case vc = 'Saint Vincent and the Grenadines';
    case ws = 'Samoa';
    case sm = 'San Marino';
    case st = 'Sao Tome and Principe';
    case sa = 'Saudi Arabia';
    case sn = 'Senegal';
    case rs = 'Serbia';
    case sc = 'Seychelles';
    case sl = 'Sierra Leone';
    case sg = 'Singapore';
    case sx = 'Sint Maarten (Dutch part)';
    case sk = 'Slovakia';
    case si = 'Slovenia';
    case sb = 'Solomon Islands';
    case so = 'Somalia';
    case za = 'South Africa';
    case gs = 'South Georgia and the South Sandwich Islands';
    case ss = 'South Sudan';
    case es = 'Spain';
    case lk = 'Sri Lanka';
    case sd = 'Sudan';
    case sr = 'Suriname';
    case sj = 'Svalbard and Jan Mayen';
    case se = 'Sweden';
    case ch = 'Switzerland';
    case sy = 'Syrian Arab Republic';
    case tw = 'Taiwan';
    case tj = 'Tajikistan';
    case tz = 'Tanzania, the United Republic of';
    case th = 'Thailand';
    case tl = 'Timor-Leste';
    case tg = 'Togo';
    case tk = 'Tokelau';
    case to = 'Tonga';
    case tt = 'Trinidad and Tobago';
    case tn = 'Tunisia';
    case tm = 'Turkmenistan';
    case tc = 'Turks and Caicos Islands';
    case tv = 'Tuvalu';
    case tr = 'Türkiye';
    case ug = 'Uganda';
    case ua = 'Ukraine';
    case ae = 'United Arab Emirates';
    case gb = 'United Kingdom of Great Britain and Northern Ireland';
    case um = 'United States Minor Outlying Islands';
    case us = 'United States of America';
    case uy = 'Uruguay';
    case uz = 'Uzbekistan';
    case vu = 'Vanuatu';
    case ve = 'Venezuela (Bolivarian Republic of)';
    case vn = 'Viet Nam';
    case vg = 'Virgin Islands (British)';
    case vi = 'Virgin Islands (U.S.)';
    case wf = 'Wallis and Futuna';
    case eh = 'Western Sahara*';
    case ye = 'Yemen';
    case zm = 'Zambia';
    case zw = 'Zimbabwe';
    case ax = 'Åland Islands';

    /**
     * The four the standard list writes longer in English than people do ("Hong Kong SAR China", "Myanmar (Burma)"); Jan,
     * 2026-12-26: only these four differ from it. The same ones: countryName() in assets/events_index.js
     */
    public const array SHORT_ENGLISH_NAMES = [
        'HK' => 'Hong Kong',
        'MO' => 'Macao',
        'MM' => 'Myanmar',
        'PS' => 'Palestine',
    ];

    /**
     * @return array<string, string> code => name in the language, by name - the options of a country select
     */
    public static function choices(string $locale): array
    {
        $choices = [];

        foreach (self::cases() as $country) {
            $choices[$country->name] = $country->localizedName($locale);
        }

        new Collator($locale)->asort($choices);

        return $choices;
    }

    public static function fromCode(null|string $code): null|self
    {
        if ($code === null) {
            return null;
        }

        // Called once per hydrated player row (thousands on a big leaderboard), so a name => case map instead of a
        // scan of all cases. Built once per process: enum cases never change, so sharing it between requests in
        // FrankenPHP worker mode is safe and needs no ResetInterface.
        /** @var null|array<string, self> $byName */
        static $byName = null;

        if ($byName === null) {
            $byName = [];

            foreach (self::cases() as $case) {
                $byName[$case->name] = $case;
            }
        }

        return $byName[strtolower($code)] ?? null;
    }

    /**
     * The country's name in $locale (Symfony Intl, four of them shorter in English: SHORT_ENGLISH_NAMES), else the English
     * name of the case. Every page shows this one, Twig from a code with `|country_label`; the case's own value is only for
     * the search, so that the English name is found on a page in any language.
     */
    public function localizedName(string $locale): string
    {
        $code = strtoupper($this->name);

        if (isset(self::SHORT_ENGLISH_NAMES[$code]) && \Locale::getPrimaryLanguage($locale) === 'en') {
            return self::SHORT_ENGLISH_NAMES[$code];
        }

        if (Countries::exists($code)) {
            return Countries::getName($code, $locale);
        }

        return $this->value;
    }

    public function defaultTimezone(): string
    {
        return match ($this) {
            self::cz, self::sk => 'Europe/Prague',
            self::de => 'Europe/Berlin',
            self::at => 'Europe/Vienna',
            self::pl => 'Europe/Warsaw',
            self::fr, self::mc => 'Europe/Paris',
            self::es => 'Europe/Madrid',
            self::it, self::sm, self::va => 'Europe/Rome',
            self::nl => 'Europe/Amsterdam',
            self::be => 'Europe/Brussels',
            self::lu => 'Europe/Luxembourg',
            self::ch, self::li => 'Europe/Zurich',
            self::gb, self::im, self::je, self::gg => 'Europe/London',
            self::ie => 'Europe/Dublin',
            self::pt => 'Europe/Lisbon',
            self::no, self::sj => 'Europe/Oslo',
            self::se => 'Europe/Stockholm',
            self::dk, self::fo => 'Europe/Copenhagen',
            self::fi, self::ax => 'Europe/Helsinki',
            self::ee => 'Europe/Tallinn',
            self::lv => 'Europe/Riga',
            self::lt => 'Europe/Vilnius',
            self::hu => 'Europe/Budapest',
            self::ro => 'Europe/Bucharest',
            self::bg => 'Europe/Sofia',
            self::gr, self::cy => 'Europe/Athens',
            self::hr => 'Europe/Zagreb',
            self::si => 'Europe/Ljubljana',
            self::rs => 'Europe/Belgrade',
            self::me => 'Europe/Podgorica',
            self::ba => 'Europe/Sarajevo',
            self::mk => 'Europe/Skopje',
            self::al => 'Europe/Tirane',
            self::mt => 'Europe/Malta',
            self::is => 'Atlantic/Reykjavik',
            self::ua => 'Europe/Kyiv',
            self::by => 'Europe/Minsk',
            self::md => 'Europe/Chisinau',
            self::ru => 'Europe/Moscow',
            self::tr => 'Europe/Istanbul',
            self::il => 'Asia/Jerusalem',
            self::us, self::um => 'America/New_York',
            self::ca => 'America/Toronto',
            self::mx => 'America/Mexico_City',
            self::br => 'America/Sao_Paulo',
            self::ar => 'America/Argentina/Buenos_Aires',
            self::cl => 'America/Santiago',
            self::co => 'America/Bogota',
            self::pe => 'America/Lima',
            self::au, self::nf => 'Australia/Sydney',
            self::nz, self::ck => 'Pacific/Auckland',
            self::jp => 'Asia/Tokyo',
            self::kr => 'Asia/Seoul',
            self::cn, self::hk, self::mo => 'Asia/Shanghai',
            self::tw => 'Asia/Taipei',
            self::sg => 'Asia/Singapore',
            self::my => 'Asia/Kuala_Lumpur',
            self::th => 'Asia/Bangkok',
            self::vn => 'Asia/Ho_Chi_Minh',
            self::ph => 'Asia/Manila',
            self::id => 'Asia/Jakarta',
            self::in => 'Asia/Kolkata',
            self::pk => 'Asia/Karachi',
            self::bd => 'Asia/Dhaka',
            self::ae => 'Asia/Dubai',
            self::sa, self::qa, self::bh, self::kw => 'Asia/Riyadh',
            self::za => 'Africa/Johannesburg',
            self::eg => 'Africa/Cairo',
            self::ke => 'Africa/Nairobi',
            self::ng => 'Africa/Lagos',
            self::ma => 'Africa/Casablanca',
            default => 'Europe/Prague',
        };
    }
}
