<?php

/**
 * Who conducted a disciplinary action: any combination of these bodies, or Other in words.
 * Park and kingdom officers are named one by one, and what is stored is their name, office
 * and place as they were when chosen. It stays that way when the office changes hands.
 * Not who typed it in (the author) or who a suspension is recorded as being imposed by.
 * The keys are stored, so never reuse or rename one.
 */
class DisciplinaryAuthority extends Ork3
{
    public const BODIES = [
        'park'      => 'Park officers',
        'kingdom'   => 'Kingdom officers',
        'althing'   => 'Vote of the Althing',
        'board'     => 'Board of Directors',
        'committee' => 'Disciplinary Committee',
    ];
    /** The bodies whose officers are named. */
    public const NAMED = ['park', 'kingdom'];
    public const ROLES = ['Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR'];

    private const NOBODY       = ['Items' => [], 'Officers' => [], 'Other' => ''];
    private const MAX_OFFICERS = 20;

    /** @return array{Items: array<string, string>, Officers: list<array>, Other: string} what a row's authority_* columns name */
    public static function cited(array $row): array
    {
        return [
            'Items'    => array_intersect_key(self::BODIES, array_flip(explode(',', (string) $row['authority_bodies']))),
            'Officers' => json_decode((string) $row['authority_officers'], true) ?: [],
            'Other'    => (string) $row['authority_other'],
        ];
    }

    /** @return list<string> a list a form sent, known values or not */
    private static function sent(array $request, string $name): array
    {
        return array_values(array_unique(array_filter((array) ($request[$name] ?? []), 'is_string')));
    }

    public static function isBlank(array $request): bool
    {
        return self::sent($request, 'AuthorityBodies') === [] && trim((string) ($request['AuthorityOther'] ?? '')) === '';
    }

    /** @param array{Items: array<string, string>, Officers: list<array>, Other: string}|null $cited */
    public static function label(?array $cited): string
    {
        $cited ??= self::NOBODY;
        $out = [];
        foreach ($cited['Items'] as $body => $label) {
            $names = array_map([self::class, 'officerLabel'], array_filter($cited['Officers'], fn ($o) => $o['Body'] === $body));
            $out[] = $label . ($names !== [] ? ': ' . implode(', ', $names) : '');
        }

        return implode('; ', array_merge($out, $cited['Other'] !== '' ? [$cited['Other']] : []));
    }

    private static function officerLabel(array $o): string
    {
        return $o['Name'] . ' (' . trim($o['Place'] . ' ' . $o['Role']) . ')';
    }

    /** How a form names an officer: which seat, and who. */
    private static function value(array $o): string
    {
        return "{$o['Body']}:{$o['PlaceId']}:{$o['Role']}:{$o['MundaneId']}";
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = (array) $rs->CurrentFieldSet();
        }

        return $out;
    }

    /**
     * The parks and kingdoms whose officers may be named: each home's park, its kingdom and
     * that kingdom's parent.
     *
     * @param list<array{ParkId: int, KingdomId: int}> $homes
     * @return array{park: array<int, string>, kingdom: array<int, string>} id => name
     */
    private function places(array $homes): array
    {
        $parks    = implode(',', array_map(fn ($h) => (int) $h['ParkId'], $homes)) ?: '0';
        $kingdoms = implode(',', array_map(fn ($h) => (int) $h['KingdomId'], $homes)) ?: '0';
        $k        = DB_PREFIX . 'kingdom';

        return [
            'park'    => array_column($this->rows('SELECT park_id AS id, name FROM ' . DB_PREFIX . "park WHERE park_id IN ($parks) AND park_id > 0"), 'name', 'id'),
            'kingdom' => array_column($this->rows("SELECT kingdom_id AS id, IF(abbreviation = '', name, abbreviation) AS name FROM $k
                          WHERE kingdom_id > 0 AND (kingdom_id IN ($kingdoms) OR kingdom_id IN (SELECT parent_kingdom_id FROM $k WHERE kingdom_id IN ($kingdoms)))
                          ORDER BY kingdom_id IN ($kingdoms) DESC, kingdom_id"), 'name', 'id'),
        ];
    }

    /**
     * What the form needs to offer officers: who is in office now, the offices someone else
     * may have held, and those already chosen, as they were stored.
     *
     * @param list<array{ParkId: int, KingdomId: int}> $homes
     * @param int $subject the player it is about, who is never offered
     * @return array{items: list<string>, other: string, officers: list<array>, seats: list<array>, places: list<array>}
     */
    public function form(array $homes, int $subject, ?array $cited): array
    {
        $cited ??= self::NOBODY;
        $seats = $offices = [];
        foreach ($this->places($homes) as $body => $places) {
            foreach ($places as $id => $place) {
                $offices[] = ['value' => "$body:$id", 'label' => (string) $place];
                $at = $body === 'park' ? "o.park_id = $id" : "o.kingdom_id = $id AND o.park_id = 0";
                foreach ($this->rows('SELECT o.role, m.mundane_id, m.persona FROM ' . DB_PREFIX . 'officer o
                        JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = o.mundane_id
                       WHERE $at AND o.mundane_id NOT IN (0, $subject)
                       ORDER BY FIELD(o.role, '" . implode("','", self::ROLES) . "')") as $r) {
                    $seats[] = ['Body' => $body, 'PlaceId' => $id, 'Place' => $place, 'Role' => $r['role'], 'MundaneId' => (int) $r['mundane_id'], 'Name' => self::name($r)];
                }
            }
        }
        $options = fn (array $list) => array_map(fn ($o) => ['value' => self::value($o), 'label' => self::officerLabel($o)], $list);

        return [
            'items' => array_keys($cited['Items']), 'other' => $cited['Other'],
            'officers' => $options($cited['Officers']), 'seats' => $options($seats), 'places' => $offices,
        ];
    }

    private static function name(array $row): string
    {
        return trim((string) $row['persona']) !== '' ? trim((string) $row['persona']) : 'Player #' . (int) $row['mundane_id'];
    }

    /**
     * What a form chose, as the columns to save. An officer already in $was keeps the name and
     * office stored for them; a new one is written down as they are now. Someone chosen for an
     * office they no longer hold is taken on the officer's word: ORK keeps no office history.
     *
     * @param list<array{ParkId: int, KingdomId: int}> $homes
     * @param array|null $was what cited() gives for the row being changed
     * @param bool $required whether it may be blank
     * @return array{authority_bodies: string, authority_officers: string, authority_other: string}|array{Status: int}
     */
    public function chosen(array $request, bool $required, array $homes, int $subject, ?array $was = null): array
    {
        $bodies = self::sent($request, 'AuthorityBodies');
        $other  = trim((string) ($request['AuthorityOther'] ?? ''));
        if (array_diff($bodies, array_keys(self::BODIES)) !== [] || ($required && self::isBlank($request))) {
            return InvalidParameter('Choose the Disciplinary Authority: who conducted this action. For anyone not listed, choose Other and say who.');
        }
        if (mb_strlen($other) > 400) {
            return InvalidParameter('Keep Other to 400 characters.');
        }
        $officers = $this->officersFrom(self::sent($request, 'AuthorityOfficers'), $bodies, $homes, $subject, $was['Officers'] ?? []);
        if (isset($officers['Status'])) {
            return $officers;
        }
        foreach (array_intersect(self::NAMED, $bodies) as $body) {
            if (!in_array($body, array_column($officers, 'Body'), true)) {
                return InvalidParameter("Choose which $body officers conducted this action.");
            }
        }

        return [
            'authority_bodies'   => implode(',', array_intersect(array_keys(self::BODIES), $bodies)),
            'authority_officers' => $officers === [] ? '' : (string) json_encode($officers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'authority_other'    => $other,
        ];
    }

    /** @return list<array>|array{Status: int} the officers named for the bodies chosen, in a fixed order, or a refusal */
    private function officersFrom(array $values, array $bodies, array $homes, int $subject, array $was): array
    {
        $was    = array_column(array_map(fn ($o) => [self::value($o), $o], $was), 1, 0);
        $places = $this->places($homes);
        $out    = [];
        foreach ($values as $value) {
            if (!in_array(strstr($value, ':', true), $bodies, true)) {
                continue;
            }
            if (!isset($was[$value])) {
                [$body, $placeId, $role, $id] = array_pad(explode(':', $value, 4), 4, '');
                if (!isset($places[$body][(int) $placeId]) || !in_array($role, self::ROLES, true)) {
                    return InvalidParameter('Cannot find that office.');
                }
                if ((int) $id === $subject) {
                    return InvalidParameter('The player this is about cannot be one of the officers who conducted it.');
                }
                $who = $this->rows('SELECT mundane_id, persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $id)[0] ?? null;
                if ($who === null) {
                    return InvalidParameter('Player not found.');
                }
                $officer = ['Body' => $body, 'PlaceId' => (int) $placeId, 'Place' => (string) $places[$body][(int) $placeId], 'Role' => $role, 'MundaneId' => (int) $id, 'Name' => self::name($who)];
            }
            $out[$value] = $was[$value] ?? $officer;
        }
        if (count($out) > self::MAX_OFFICERS) {
            return InvalidParameter('Choose at most ' . self::MAX_OFFICERS . ' officers.');
        }
        $rank = fn (array $o) => [array_search($o['Body'], self::NAMED, true), $o['PlaceId'], array_search($o['Role'], self::ROLES, true), $o['MundaneId']];
        usort($out, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $out;
    }

    /** SQL that points $from's place in a table's officer lists at $to, for a player merge. The stored name stays. */
    public static function mergeSql(string $table, int $from, int $to): string
    {
        // Quotes inside a stored name are escaped, so only the key itself can match.
        return 'UPDATE ' . DB_PREFIX . "$table SET authority_officers = REPLACE(authority_officers, '\"MundaneId\":$from,', '\"MundaneId\":$to,')
                 WHERE authority_officers LIKE '%\"MundaneId\":$from,%'";
    }
}
