<?php

/**
 * Drive areas (MINUTES by car) around active parks, for the Atlas "drive gaps" layer.
 *
 * refresh_due_parks() is the only thing that calls openrouteservice, from cron
 * (bin/refresh-drive-times.php). Pages read the stored areas and never fetch.
 * A park is measured once, then again only if its pin moves, the limit changes or
 * a year passes.
 *
 * Attribution: openrouteservice.org by HeiGIT, map data OpenStreetMap
 * contributors. Anything showing these areas must carry that credit.
 */
class DriveTime extends Ork3
{
    // What the map promises. openrouteservice's highway speeds are cautious
    // (about 55-65 mph), so it is asked for SPEED_ALLOWANCE times as long. It
    // refuses more than 60 minutes, so MINUTES cannot go above 52.
    public const MINUTES = 45;
    public const SPEED_ALLOWANCE = 1.15;
    // 0-100. By default an area hugs single roads and leaves out reachable land
    // between them. At 10 it took in every reachable point tried around Denver
    // and Wichita; at 25 and up it reached well past the time limit.
    public const SMOOTHING = 10;
    public const URL = 'https://api.heigit.org/openrouteservice/v2/isochrones/driving-car';

    // The free plan allows 500 requests a day, 20 a minute, 5 parks a request.
    public const PARKS_PER_REQUEST = 5;
    public const SECONDS_BETWEEN_REQUESTS = 3.2; // start to start
    // A batch that times out or errors is skipped; this many running means the
    // service is down, so the run stops.
    public const MAX_FAILURES_IN_A_ROW = 3;

    // Until a park is measured the map counts this far around it as in reach, so
    // it never paints a gap on top of a park.
    public const UNMEASURED_MILES = 25;

    public const REMEASURE_DAYS = 365;  // roads change slowly
    public const RETRY_DAYS = 30;       // no road near the pin last time
    public const MOVED_DEGREES = 0.002; // about 200 metres

    // Detail dropped from each outline, in degrees (about 200 metres).
    // Every area goes to the browser at once, so this sets the download size.
    public const SIMPLIFY_DEGREES = 0.002;

    /** The last thing that went wrong in a refresh, or ''. */
    public string $last_error = '';

    private bool $refused = false;

    /**
     * Stored areas: [park_id => [ring, ...]], a ring being [[lat, lng], ...].
     * Only active parks, and only areas measured from the park's current pin
     * for the current limit.
     */
    public function areas(): array
    {
        $parks = $this->active_parks();
        $areas = [];
        foreach ($this->stored_rows(true) as $park_id => $row) {
            if ($row['rings'] === null || $row['seconds'] !== self::limit_seconds()
                || !isset($parks[$park_id]) || self::has_moved($row, $parks[$park_id])) {
                continue;
            }
            $rings = json_decode($row['rings'], true);
            if (is_array($rings) && $rings !== []) {
                $areas[$park_id] = $rings;
            }
        }

        return $areas;
    }

    /** areas() as a JSON object, cached unless empty: a failed query reads as empty too. */
    public function areas_json(): string
    {
        $cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, 'all', 3600);
        if (is_string($cached)) {
            return $cached;
        }

        $areas = $this->areas();
        if ($areas === []) {
            return '{}';
        }

        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, 'all', json_encode((object) $areas));
    }

    /** Whether any area is stored: decides if the Atlas offers the layer. */
    public function has_areas(): bool
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT park_id FROM ' . DB_PREFIX . 'park_drivetime WHERE rings IS NOT NULL AND seconds = ' . self::limit_seconds() . ' LIMIT 1');

        return $rs && $rs->Size() > 0;
    }

    /**
     * Measure the parks that are due, at most $limit of them.
     *
     * @return array{due: int, measured: int, unroutable: int, failed: int}
     *         failed: parks tried without an answer; they stay due
     */
    public function refresh_due_parks(int $limit = 400): array
    {
        $this->last_error = '';
        $stored = $this->stored_rows();
        $due = array_filter(
            $this->active_parks(),
            static fn (array $park, int $id): bool => self::is_due($stored[$id] ?? null, $park),
            ARRAY_FILTER_USE_BOTH
        );
        $result = ['due' => count($due), 'measured' => 0, 'unroutable' => 0, 'failed' => 0];
        $failuresInARow = 0;

        $queue = array_chunk(array_slice($due, 0, $limit, true), self::PARKS_PER_REQUEST, true);
        while ($queue !== []) {
            $batch = array_shift($queue);
            $started = microtime(true);
            $areas = $this->measure($batch);
            if ($areas === null) {
                $result['failed'] += count($batch);
                if ($this->refused || ++$failuresInARow >= self::MAX_FAILURES_IN_A_ROW) {
                    break; // the next run picks up from here
                }
                $this->pause(self::SECONDS_BETWEEN_REQUESTS - (microtime(true) - $started));
                continue;
            }
            $failuresInARow = 0;
            if ($areas === [] && count($batch) > 1) {
                // One pin with no road nearby fails its whole batch: go one by one.
                $queue = array_merge(array_chunk($batch, 1, true), $queue);
            } else {
                foreach ($batch as $park_id => $park) {
                    $rings = $areas[$park_id] ?? null;
                    $saved = $rings === null && self::is_good($stored[$park_id] ?? null, $park)
                        ? $this->postpone($park_id) : $this->store($park_id, $park, $rings);
                    if (!$saved) {
                        $this->last_error = 'could not save to ' . DB_PREFIX . 'park_drivetime (has its migration been run?)';
                        break 2;
                    }
                    $result[$rings === null ? 'unroutable' : 'measured']++;
                }
            }
            if ($queue !== []) {
                $this->pause(self::SECONDS_BETWEEN_REQUESTS - (microtime(true) - $started));
            }
        }
        Ork3::$Lib->ghettocache->bust(__CLASS__ . '.areas_json', 'all');
        Ork3::$Lib->ghettocache->bust('ChapterTarget.targets', 'all');

        return $result;
    }

    /** The drive time asked of openrouteservice. */
    public static function limit_seconds(): int
    {
        return (int) round(self::MINUTES * 60 * self::SPEED_ALLOWANCE);
    }

    /** Whether a stored row still holds a usable area for where the park is now. */
    private static function is_good(?array $row, array $park): bool
    {
        return $row !== null && $row['rings'] !== null && $row['seconds'] === self::limit_seconds() && !self::has_moved($row, $park);
    }

    public static function is_due(?array $row, array $park, ?int $now = null): bool
    {
        if ($row === null || $row['seconds'] !== self::limit_seconds() || self::has_moved($row, $park)) {
            return true;
        }
        $days = $row['rings'] === null ? self::RETRY_DAYS : self::REMEASURE_DAYS;

        return (int) strtotime($row['fetched_at']) < ($now ?? time()) - $days * 86400;
    }

    public static function has_moved(array $row, array $park): bool
    {
        return abs($row['lat'] - $park['lat']) > self::MOVED_DEGREES
            || abs($row['lng'] - $park['lng']) > self::MOVED_DEGREES;
    }

    /**
     * The pin position in a park's `location` JSON, as the Atlas draws it, or null.
     *
     * @return array{lat: float, lng: float}|null
     */
    public static function parse_location($location): ?array
    {
        $geo = json_decode(stripslashes((string) $location), true);
        $pin = $geo['location'] ?? $geo['bounds']['northeast'] ?? null;
        if (!is_numeric($pin['lat'] ?? null) || !is_numeric($pin['lng'] ?? null)) {
            return null;
        }

        return ['lat' => (float) $pin['lat'], 'lng' => (float) $pin['lng']];
    }

    /**
     * Turn a GeoJSON Polygon or MultiPolygon into simplified [lat, lng] rings.
     *
     * @return list<list<array{float, float}>>
     */
    public static function rings_from_geometry(array $geometry): array
    {
        $polygons = ($geometry['type'] ?? '') === 'MultiPolygon'
            ? $geometry['coordinates'] : [$geometry['coordinates'] ?? []];
        $rings = [];
        foreach ($polygons as $polygon) {
            foreach ($polygon as $ring) {
                $points = [];
                foreach (self::simplify($ring, self::SIMPLIFY_DEGREES) as [$lng, $lat]) {
                    $points[] = [round($lat, 3), round($lng, 3)];
                }
                if (count($points) >= 4) {
                    $rings[] = $points;
                }
            }
        }

        return $rings;
    }

    /** Douglas-Peucker on a closed ring; keeps the first and last point. */
    public static function simplify(array $points, float $tolerance): array
    {
        $last = count($points) - 1;
        if ($last < 4) {
            return $points;
        }
        // A closed ring starts and ends at one point, so split it at the far side.
        $far = 0;
        $best = -1.0;
        foreach ($points as $i => $p) {
            $d = hypot($p[0] - $points[0][0], $p[1] - $points[0][1]);
            if ($d > $best) {
                [$best, $far] = [$d, $i];
            }
        }
        $keep = [0 => true, $far => true, $last => true];
        $stack = [[0, $far], [$far, $last]];
        while ($stack !== []) {
            [$a, $b] = array_pop($stack);
            [$ax, $ay] = $points[$a];
            $dx = $points[$b][0] - $ax;
            $dy = $points[$b][1] - $ay;
            $length2 = $dx * $dx + $dy * $dy;
            $worst = $tolerance;
            $index = null;
            for ($i = $a + 1; $i < $b; $i++) {
                [$x, $y] = $points[$i];
                $t = $length2 > 0 ? max(0, min(1, (($x - $ax) * $dx + ($y - $ay) * $dy) / $length2)) : 0;
                $d = hypot($x - $ax - $t * $dx, $y - $ay - $t * $dy);
                if ($d > $worst) {
                    [$worst, $index] = [$d, $i];
                }
            }
            if ($index !== null) {
                $keep[$index] = true;
                $stack[] = [$a, $index];
                $stack[] = [$index, $b];
            }
        }
        ksort($keep);

        return array_values(array_intersect_key($points, $keep));
    }

    /**
     * Ask openrouteservice about up to PARKS_PER_REQUEST parks.
     *
     * @return array<int, list<list<array{float, float}>>>|null rings by park; []
     *         when a pin has no road nearby; null when there was no answer
     */
    private function measure(array $parks): ?array
    {
        $this->refused = false;
        $ids = array_keys($parks);
        [$status, $body] = $this->post([
            'locations' => array_map(static fn (array $p): array => [$p['lng'], $p['lat']], array_values($parks)),
            'range' => [self::limit_seconds()],
            'range_type' => 'time',
            'smoothing' => self::SMOOTHING,
        ]);
        $reply = json_decode($body, true);
        if ($status === 200 && is_array($reply['features'] ?? null)) {
            $areas = [];
            foreach ($reply['features'] as $feature) {
                $id = $ids[$feature['properties']['group_index'] ?? -1] ?? null;
                $rings = self::rings_from_geometry($feature['geometry'] ?? []);
                if ($id !== null && $rings !== []) {
                    $areas[$id] = $rings;
                }
            }
            return $areas;
        }
        // 3099: no area could be built. 2010: no road near the point.
        if (in_array($reply['error']['code'] ?? null, [3099, 2010], true)) {
            return [];
        }
        // A bad key or a spent allowance will not get better during this run.
        $this->refused = in_array($status, [401, 403, 429], true);
        $this->last_error = "openrouteservice answered HTTP $status"
            . ($status === 429 ? ' (daily or per-minute limit reached)' : '');

        return null;
    }

    /** @return array{int, string} HTTP status and body */
    protected function post(array $request): array
    {
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($request),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . self::api_key()],
            CURLOPT_TIMEOUT => 120, // a batch usually takes 12 seconds, sometimes 40 or more
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ORK3 drive time refresh (https://ork.amtgard.com)',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$status, (string) $body];
    }

    protected function pause(float $seconds): void
    {
        usleep((int) (max(0, $seconds) * 1000000));
    }

    /** '' when the site has no key; older config files do not define one. */
    public static function api_key(): string
    {
        return defined('OPENROUTESERVICE_API_KEY') ? (string) OPENROUTESERVICE_API_KEY : '';
    }

    /**
     * Active parks with a pin, by id. Like the Atlas, leaves out parks with no
     * active kingdom: an area nobody can see must not hide a gap.
     *
     * @return array<int, array{lat: float, lng: float}>
     */
    public function active_parks(): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT p.park_id, p.location FROM ' . DB_PREFIX . 'park p INNER JOIN ' . DB_PREFIX . "kingdom k
            ON k.kingdom_id = p.kingdom_id AND k.active = 'Active' AND k.name <> ''
            WHERE p.active = 'Active' ORDER BY p.park_id");
        $parks = [];
        while ($rs && $rs->Next()) {
            $pin = self::parse_location($rs->location);
            if ($pin !== null) {
                $parks[(int) $rs->park_id] = $pin;
            }
        }

        return $parks;
    }

    /** @return array<int, array{lat: float, lng: float, seconds: int, rings: ?string, fetched_at: string}> */
    private function stored_rows(bool $withRings = false): array
    {
        // Without $withRings, 'rings' only says whether an area is stored.
        $rings = $withRings ? 'rings' : "IF(rings IS NULL, NULL, '1') AS rings";
        $this->db->Clear();
        $rs = $this->db->DataSet("SELECT park_id, lat, lng, seconds, $rings, fetched_at FROM " . DB_PREFIX . 'park_drivetime');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[(int) $rs->park_id] = [
                'lat' => (float) $rs->lat,
                'lng' => (float) $rs->lng,
                'seconds' => (int) $rs->seconds,
                'rings' => $rs->rings,
                'fetched_at' => (string) $rs->fetched_at,
            ];
        }

        return $rows;
    }

    /** Keep a good area that could not be measured again, and retry in RETRY_DAYS. */
    private function postpone(int $park_id): bool
    {
        $fetched = date('Y-m-d H:i:s', time() - (self::REMEASURE_DAYS - self::RETRY_DAYS) * 86400);
        $this->db->Clear();

        return $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . "park_drivetime SET fetched_at = '$fetched' WHERE park_id = $park_id");
    }

    private function store(int $park_id, array $park, ?array $rings): bool
    {
        // Only numbers go into the JSON, so it is safe to quote directly.
        $json = $rings === null ? 'NULL' : "'" . json_encode($rings) . "'";
        $this->db->Clear();

        return $this->db->ExecuteChecked('REPLACE INTO ' . DB_PREFIX . 'park_drivetime (park_id, lat, lng, seconds, rings, fetched_at) VALUES ('
            . $park_id . ', ' . round($park['lat'], 5) . ', ' . round($park['lng'], 5) . ', ' . self::limit_seconds() . ", $json, '" . date('Y-m-d H:i:s') . "')");
    }
}
