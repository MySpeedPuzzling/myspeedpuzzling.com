<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeZone;
use Throwable;

/**
 * A coarse region of the world by network distance from the server (lily, Falkenstein): the label of the apps'
 * navigation timing (NativeNavTimingController, docs/features/mobile-apps/native-chrome.md "Navigation timing"). The
 * buckets follow the research's table of where the players are (no-blip proposal, 2026-12-05). A continent, never a
 * country or anything finer - it labels a count, it must not point at a person.
 */
enum NetworkRegion: string
{
    case Europe = 'europe';
    case NorthAmerica = 'north_america';
    case LatinAmerica = 'latin_america';
    case Oceania = 'oceania';
    case Asia = 'asia';
    case MiddleEastAfrica = 'middle_east_africa';
    /** A guest, a player without a country or time zone, or a country no bucket takes (Antarctica, Bouvet Island) */
    case Unknown = 'unknown';

    /**
     * The profile's country; without one, the country of the profile's time zone
     */
    public static function forPlayer(null|CountryCode $country, null|string $timezone): self
    {
        if ($country !== null) {
            return self::forCountry($country);
        }

        if ($timezone === null || $timezone === '') {
            return self::Unknown;
        }

        try {
            $location = new DateTimeZone($timezone)->getLocation();
        } catch (Throwable) {
            return self::Unknown;
        }

        $code = is_array($location) ? $location['country_code'] : null;
        $countryOfZone = is_string($code) && $code !== '??' ? CountryCode::fromCode(strtolower($code)) : null;

        return $countryOfZone === null ? self::Unknown : self::forCountry($countryOfZone);
    }

    public static function forCountry(CountryCode $country): self
    {
        foreach (self::cases() as $region) {
            if (in_array($country, $region->countries(), true)) {
                return $region;
            }
        }

        return self::Unknown;
    }

    /**
     * @return list<CountryCode>
     */
    public function countries(): array
    {
        return match ($this) {
            // The Caucasus, Russia and Türkiye go with Europe: their networks reach Falkenstein through it
            self::Europe => [
                CountryCode::al, CountryCode::ad, CountryCode::am, CountryCode::at, CountryCode::az, CountryCode::by,
                CountryCode::be, CountryCode::ba, CountryCode::bg, CountryCode::hr, CountryCode::cy, CountryCode::cz,
                CountryCode::dk, CountryCode::ee, CountryCode::fo, CountryCode::fi, CountryCode::fr, CountryCode::ge,
                CountryCode::de, CountryCode::gi, CountryCode::gr, CountryCode::gg, CountryCode::va, CountryCode::hu,
                CountryCode::is, CountryCode::ie, CountryCode::im, CountryCode::it, CountryCode::je, CountryCode::lv,
                CountryCode::li, CountryCode::lt, CountryCode::lu, CountryCode::mt, CountryCode::md, CountryCode::mc,
                CountryCode::me, CountryCode::nl, CountryCode::mk, CountryCode::no, CountryCode::pl, CountryCode::pt,
                CountryCode::ro, CountryCode::ru, CountryCode::sm, CountryCode::rs, CountryCode::sk, CountryCode::si,
                CountryCode::es, CountryCode::sj, CountryCode::se, CountryCode::ch, CountryCode::tr, CountryCode::ua,
                CountryCode::gb, CountryCode::ax,
            ],
            self::NorthAmerica => [
                CountryCode::us, CountryCode::ca, CountryCode::mx, CountryCode::bm, CountryCode::pm, CountryCode::gl,
            ],
            self::LatinAmerica => [
                CountryCode::ai, CountryCode::ag, CountryCode::ar, CountryCode::aw, CountryCode::bs, CountryCode::bb,
                CountryCode::bz, CountryCode::bo, CountryCode::bq, CountryCode::br, CountryCode::ky, CountryCode::cl,
                CountryCode::co, CountryCode::cr, CountryCode::cu, CountryCode::cw, CountryCode::dm, CountryCode::do,
                CountryCode::ec, CountryCode::sv, CountryCode::fk, CountryCode::gf, CountryCode::gd, CountryCode::gp,
                CountryCode::gt, CountryCode::gy, CountryCode::ht, CountryCode::hn, CountryCode::jm, CountryCode::mq,
                CountryCode::ms, CountryCode::ni, CountryCode::pa, CountryCode::py, CountryCode::pe, CountryCode::pr,
                CountryCode::bl, CountryCode::kn, CountryCode::lc, CountryCode::mf, CountryCode::vc, CountryCode::sx,
                CountryCode::sr, CountryCode::tt, CountryCode::tc, CountryCode::uy, CountryCode::ve, CountryCode::vg,
                CountryCode::vi, CountryCode::gs,
            ],
            self::Oceania => [
                CountryCode::as, CountryCode::au, CountryCode::ck, CountryCode::fj, CountryCode::pf, CountryCode::gu,
                CountryCode::ki, CountryCode::mh, CountryCode::fm, CountryCode::nr, CountryCode::nc, CountryCode::nz,
                CountryCode::nu, CountryCode::nf, CountryCode::mp, CountryCode::pw, CountryCode::pg, CountryCode::pn,
                CountryCode::ws, CountryCode::sb, CountryCode::tk, CountryCode::to, CountryCode::tv, CountryCode::vu,
                CountryCode::wf, CountryCode::um, CountryCode::hm, CountryCode::cx, CountryCode::cc,
            ],
            self::Asia => [
                CountryCode::af, CountryCode::bd, CountryCode::bt, CountryCode::bn, CountryCode::kh, CountryCode::cn,
                CountryCode::hk, CountryCode::in, CountryCode::id, CountryCode::jp, CountryCode::kz, CountryCode::kp,
                CountryCode::kr, CountryCode::kg, CountryCode::la, CountryCode::mo, CountryCode::my, CountryCode::mv,
                CountryCode::mn, CountryCode::mm, CountryCode::np, CountryCode::pk, CountryCode::ph, CountryCode::sg,
                CountryCode::lk, CountryCode::tw, CountryCode::tj, CountryCode::th, CountryCode::tl, CountryCode::tm,
                CountryCode::uz, CountryCode::vn, CountryCode::io,
            ],
            self::MiddleEastAfrica => [
                CountryCode::ae, CountryCode::bh, CountryCode::eg, CountryCode::iq, CountryCode::ir, CountryCode::il,
                CountryCode::jo, CountryCode::kw, CountryCode::lb, CountryCode::om, CountryCode::ps, CountryCode::qa,
                CountryCode::sa, CountryCode::sy, CountryCode::ye, CountryCode::dz, CountryCode::ao, CountryCode::bj,
                CountryCode::bw, CountryCode::bf, CountryCode::bi, CountryCode::cv, CountryCode::cm, CountryCode::cf,
                CountryCode::td, CountryCode::km, CountryCode::cd, CountryCode::cg, CountryCode::ci, CountryCode::dj,
                CountryCode::gq, CountryCode::er, CountryCode::sz, CountryCode::et, CountryCode::ga, CountryCode::gm,
                CountryCode::gh, CountryCode::gn, CountryCode::gw, CountryCode::ke, CountryCode::ls, CountryCode::lr,
                CountryCode::ly, CountryCode::mg, CountryCode::mw, CountryCode::ml, CountryCode::mr, CountryCode::mu,
                CountryCode::yt, CountryCode::ma, CountryCode::mz, CountryCode::na, CountryCode::ne, CountryCode::ng,
                CountryCode::re, CountryCode::rw, CountryCode::sh, CountryCode::st, CountryCode::sn, CountryCode::sc,
                CountryCode::sl, CountryCode::so, CountryCode::za, CountryCode::ss, CountryCode::sd, CountryCode::tz,
                CountryCode::tg, CountryCode::tn, CountryCode::ug, CountryCode::eh, CountryCode::zm, CountryCode::zw,
                CountryCode::tf,
            ],
            self::Unknown => [],
        };
    }
}
