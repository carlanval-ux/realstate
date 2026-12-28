<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Casafari\Models\Zone;
use App\Valuations\InHouseEstimator;
use App\Valuations\Municipalities;

/**
 * Which municipalities (INE codes) are inside what is asked of CASAFARI, so that the same place is not paid for twice
 * and every advert falls in our own areas whatever search brought it.
 *
 * CASAFARI keeps the old division: Paterna, Torrent, Mislata or Manises are in «L'Horta Oest». Checked against its list
 * of children on 24/12/2026.
 * ponytail: only the comarcas CLARTO works or plans to; for the rest an overlap is not noticed. Add them when they are used.
 */
final class Territory
{
    /** @var array<string, list<string>> our code of a comarca (PrivateSellers::COMARCAS) => its municipalities */
    public const COMARCAS = [
        '46C01' => ['46010', '46024', '46028', '46030', '46052', '46058', '46082', '46101', '46103', '46120', '46122', '46134', '46192', '46220', '46224', '46245'],
        '46C02' => ['46051', '46067', '46070', '46089', '46116', '46147', '46148', '46161', '46178', '46182', '46202', '46214', '46228', '46256', '46902', '46903'],
        '46C06' => ['46009', '46013', '46014', '46025', '46032', '46074', '46078', '46117', '46126', '46135', '46163', '46164', '46166', '46171', '46177', '46199', '46204', '46205', '46207', '46216', '46237', '46260'],
        '46C07' => ['46005', '46021', '46102', '46110', '46159', '46169', '46190', '46193', '46244'],
        '46C08' => ['46007', '46015', '46022', '46054', '46065', '46094', '46152', '46165', '46186', '46194', '46223', '46230'],
    ];

    /** CASAFARI's place for the whole municipality of València, with its outlying villages (not the province). */
    public const VALENCIA = 311522;

    /** @var array<string, list<int>> the Sagunto–Gran Valencia corridor: what is searched => on which weekdays */
    public const CORRIDOR = ['46C01' => [1, 2, 3, 4, 5], '46250' => [1, 2, 3, 4, 5], '46C06' => [1, 3, 5], '46C07' => [1, 3, 5], '46C08' => [1, 3, 5]];

    /** @var array<string, int> inhabitants (INE, 1 January 2026) of what is estimated before it is measured */
    private const PEOPLE = ['46C01' => 105931, '46250' => 850520, '46C06' => 250051, '46C07' => 388722, '46C08' => 196623, '46' => 2804756, '12' => 641108];

    /** New adverts a day per million people: what Camp de Morvedre brought (20 in 8 days) and Spain's average (71,956 in 30). */
    private const RATES = [23.6, 48.7];

    /** What CASAFARI calls otherwise than the INE, or has apart: the municipality it is. */
    private const INSIDE = ['Puerto de Sagunto' => '46220', 'Corinto-Almarda' => '46220', 'Alfara de Algimia' => '46024', 'Puig' => '46204', 'Alcacer' => '46015', 'Playa de Farnals' => '46199'];

    /** @return array{0: ?float, 1: ?float} new adverts a day before the first search, low and high; null when there is no basis */
    public static function estimate(string $code): array
    {
        return array_map(fn (float $rate): ?float => isset(self::PEOPLE[$code]) ? self::PEOPLE[$code] / 1e6 * $rate : null, self::RATES);
    }

    /** The municipality (INE) of a town of the Comunitat Valenciana by its name. */
    public static function ineOf(?string $town): ?string
    {
        if (blank($town)) {
            return null;
        }
        $key = InHouseEstimator::placeKey($town);
        foreach (self::INSIDE as $name => $ine) {
            if (InHouseEstimator::placeKey($name) === $key) {
                return $ine;
            }
        }
        foreach (Municipalities::ine() as $ine => $name) {
            if (in_array(substr((string) $ine, 0, 2), ['03', '12', '46'], true) && ($name === $town || in_array($key, array_map(InHouseEstimator::placeKey(...), explode('/', $name)), true))) {
                return (string) $ine;
            }
        }

        return null;
    }

    /**
     * Our commercial areas to start with (owner, 24/12/2026), which people change afterwards: name => municipalities and
     * whether it is worked now or only prepared. Horta Nord and Sud share out what CASAFARI calls Horta Oest.
     *
     * @return array<string, array{0: list<string>, 1: bool}>
     */
    public static function defaultAreas(): array
    {
        $south = array_values(array_diff(self::COMARCAS['46C07'], ['46190']));

        return [
            'Camp de Morvedre' => [self::COMARCAS['46C01'], true],
            "L'Horta Nord" => [[...self::COMARCAS['46C06'], '46190'], true],
            'València capital' => [['46250'], true],
            "L'Horta Sud" => [[...self::COMARCAS['46C08'], ...$south], true],
            'Camp de Túria' => [['46070', '46116', '46202', '46903', '46214'], false],
            'Plana Baixa sur' => [['12011', '12053', '12074', '12077'], false],
        ];
    }

    /** Whether a municipality is inside a searched place; null when we cannot tell (a place chosen by hand). */
    public static function covers(Zone $zone, string $ine): ?bool
    {
        $code = (string) $zone->ine;

        return match (true) {
            strlen($code) === 2 => str_starts_with($ine, $code),
            isset(self::COMARCAS[$code]) => in_array($ine, self::COMARCAS[$code], true),
            Municipalities::name($code) !== null => $code === $ine,
            default => null,
        };
    }

    /** Whether both would bring, at least in part, the same adverts. */
    public static function overlap(Zone $a, Zone $b): bool
    {
        if ($a->operacion !== null && $b->operacion !== null && $a->operacion !== $b->operacion) {
            return false;
        }
        if ($a->location_id !== null && $a->location_id === $b->location_id) {
            return true;
        }
        [$one, $other] = [(string) $a->ine, (string) $b->ine];
        if ($one === '' || $other === '') {
            return false;
        }
        if ($one === $other || (strlen($one) === 2 && str_starts_with($other, $one)) || (strlen($other) === 2 && str_starts_with($one, $other))) {
            return true;
        }

        return array_intersect(self::COMARCAS[$one] ?? [$one], self::COMARCAS[$other] ?? [$other]) !== [];
    }

    /**
     * Another programmed search that already brings what this one would.
     *
     * @param  list<string>  $except  codes not to look at
     */
    public static function clash(Zone $zone, array $except = []): ?Zone
    {
        return Zone::query()->where('team_id', $zone->team_id)->where('diaria', true)->when($zone->exists, fn ($q) => $q->whereKeyNot($zone->getKey()))->orderBy('id')->get()
            ->first(fn (Zone $other): bool => ! in_array((string) $other->ine, $except, true) && self::overlap($zone, $other));
    }
}
