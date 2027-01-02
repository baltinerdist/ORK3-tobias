<?php

/**
 * Chapter Targeting: US and Canadian cities of over 25,000 people with no active
 * park within DriveTime::MINUTES, as candidates for a new chapter.
 *
 * City names, positions and populations: GeoNames (CC BY 4.0), stored in
 * data/target-cities.json and rebuilt by bin/build-target-cities.php. Pages
 * showing them must credit GeoNames.
 */
class ChapterTarget extends Ork3
{
    public const MIN_POPULATION = 25000;

    /**
     * Target cities, largest first.
     *
     * @return list<array{name: string, region: string, lat: float, lng: float, population: int, park_id: int, miles: int}>
     *         park_id and miles: the nearest active park, in a straight line
     */
    public function targets(): array
    {
        $cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, 'all', 3600);
        if (is_array($cached)) {
            return $cached;
        }
        $driveTime = Ork3::$Lib->drivetime;
        $parks = $driveTime->active_parks();
        $areas = $driveTime->areas();
        if ($parks === [] || $areas === []) {
            // Nothing measured, or a failed query. Without them every city would
            // count as a target, so show none and look again on the next page.
            return [];
        }
        $targets = self::find(self::cities(), $parks, $areas);

        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, 'all', $targets);
    }

    /**
     * @param list<array{string, string, float, float, int}> $cities name, region, lat, lng, population
     * @param array<int, array{lat: float, lng: float}>      $parks  active parks by id
     * @param array<int, list<list<array{float, float}>>>    $areas  measured drive areas by park id
     */
    public static function find(array $cities, array $parks, array $areas): array
    {
        $boxes = [];
        foreach ($areas as $id => $rings) {
            $points = array_merge(...$rings);
            $lats = array_column($points, 0);
            $lngs = array_column($points, 1);
            $boxes[$id] = [min($lats), max($lats), min($lngs), max($lngs)];
        }

        $targets = [];
        foreach ($cities as [$name, $region, $lat, $lng, $population]) {
            if ($population <= self::MIN_POPULATION) {
                continue;
            }
            $nearest = 0;
            $miles = INF;
            foreach ($parks as $id => $park) {
                $distance = self::miles($lat, $lng, $park['lat'], $park['lng']);
                if ($distance < $miles) {
                    [$nearest, $miles] = [$id, $distance];
                }
                // Same rule as the map: a park not measured yet counts as a circle.
                if (!isset($areas[$id])) {
                    $covered = $distance <= DriveTime::UNMEASURED_MILES;
                } else {
                    [$south, $north, $west, $east] = $boxes[$id];
                    $covered = $lat >= $south && $lat <= $north && $lng >= $west && $lng <= $east
                        && self::inside($lat, $lng, $areas[$id]);
                }
                if ($covered) {
                    continue 2;
                }
            }
            $targets[] = [
                'name' => $name, 'region' => $region, 'lat' => $lat, 'lng' => $lng, 'population' => $population,
                'park_id' => $nearest, 'miles' => $nearest ? (int) round($miles) : 0,
            ];
        }
        usort($targets, static fn (array $a, array $b): int => $b['population'] <=> $a['population']);

        return $targets;
    }

    /** Even-odd test against rings of [lat, lng], as the map fills them. */
    public static function inside(float $lat, float $lng, array $rings): bool
    {
        $inside = false;
        foreach ($rings as $ring) {
            $previous = end($ring);
            foreach ($ring as $point) {
                if (($point[0] > $lat) !== ($previous[0] > $lat)
                    && $lng < ($previous[1] - $point[1]) * ($lat - $point[0]) / ($previous[0] - $point[0]) + $point[1]) {
                    $inside = !$inside;
                }
                $previous = $point;
            }
        }

        return $inside;
    }

    /** Great-circle distance. */
    public static function miles(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * 3958.8 * asin(min(1, sqrt($a)));
    }

    /** @return list<array{string, string, float, float, int}> */
    private static function cities(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/data/target-cities.json'), true) ?: [];
    }
}
