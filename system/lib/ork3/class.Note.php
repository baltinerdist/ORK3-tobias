<?php

/**
 * Officer notes (ork_note): the single owner of who may read, write, change and
 * delete a note. Pages, the JSON API (through Player's *Note* methods) and counts
 * all come through here; nothing else may restate the rules.
 * Design: docs/superpowers/specs/2026-12-25-officer-notes-design.md
 *
 * A note follows its player. Readers are measured against the player's HOME (park
 * and kingdom now) or the note's ORIGIN (park and kingdom when it was written),
 * whichever gives more; changing a note takes authority over the ORIGIN.
 *
 * "Officer" is RecommendationVisibility::officerLevel, shared with Monarchy Only
 * recommendations. An attendance record also lets the officers of the park or
 * kingdom that hosted it write a note on it, from there. A note on a recommendation
 * also takes permission to see that recommendation, and is never shown to the player
 * it is about: they may not know it exists.
 *
 * A note on a park or a unit (company or household) is for officers only and is about
 * no player: mundane_id is 0 and place() stands in for the player's home. A park is its
 * own home. A unit has none, so its notes are read only from their origin, and never by
 * the unit's own members or managers.
 *
 * $viewer must come from a validated token. Not whitelisted in orkservice/Json.
 */
class Note extends Ork3
{
    public const LEVEL_SHARED  = 0;
    public const LEVEL_PARK    = 1;
    public const LEVEL_KINGDOM = 2;
    public const LEVEL_ADMIN   = 3;

    private const LABELS = [
        self::LEVEL_SHARED  => 'Shared with the player',
        self::LEVEL_PARK    => 'Park officers',
        self::LEVEL_KINGDOM => 'Kingdom officers',
        self::LEVEL_ADMIN   => 'ORK Admin',
    ];

    private const HINTS = [
        self::LEVEL_SHARED  => 'The player can read this note, and so can their park and kingdom officers.',
        self::LEVEL_PARK    => 'Park and kingdom officers can read this. The player cannot. If the player moves, officers at their new park and kingdom can read it too.',
        self::LEVEL_KINGDOM => 'Kingdom officers can read this. The player and park officers cannot. If the player moves, officers of their new kingdom can read it too.',
        self::LEVEL_ADMIN   => 'Only ORK admins can read this.',
    ];

    public const ON_PLAYER         = 'player';
    public const ON_AWARD          = 'award';
    public const ON_RECOMMENDATION = 'recommendation';
    public const ON_ATTENDANCE     = 'attendance';
    public const ON_PARK           = 'park';
    public const ON_UNIT           = 'unit';

    private const PLACES = [self::ON_PARK, self::ON_UNIT];

    private const PLACE_HINTS = [
        self::ON_PARK => [
            self::LEVEL_PARK    => "This park's officers, now and later, and its kingdom's officers can read this. If the park changes kingdom, its new kingdom can read it too.",
            self::LEVEL_KINGDOM => "Kingdom officers can read this. The park's officers cannot. If the park changes kingdom, its new kingdom can read it too.",
        ],
        self::ON_UNIT => [
            self::LEVEL_PARK    => "Officers of the park this is written from, and of its kingdom, can read this. The group's members and managers cannot.",
            self::LEVEL_KINGDOM => "Officers of the kingdom this is written from can read this. Park officers, and the group's members and managers, cannot.",
        ],
    ];

    /** The record behind a note: aliases sa (award), sr (recommendation) and st (attendance), whichever applies, and its name. */
    private const SUBJECT_NAMES = '
               LEFT JOIN ' . DB_PREFIX . 'kingdomaward ska ON ska.kingdomaward_id = COALESCE(sa.kingdomaward_id, sr.kingdomaward_id)
               LEFT JOIN ' . DB_PREFIX . 'award saw ON saw.award_id = COALESCE(sa.award_id, sr.award_id)
               LEFT JOIN ' . DB_PREFIX . 'award sal ON sal.award_id = sa.alias_award_id
               LEFT JOIN ' . DB_PREFIX . 'event sev ON sev.event_id = st.event_id AND st.event_id > 0
               LEFT JOIN ' . DB_PREFIX . 'park spk ON spk.park_id = st.park_id AND st.park_id > 0
               LEFT JOIN ' . DB_PREFIX . 'kingdom skg ON skg.kingdom_id = st.kingdom_id AND st.kingdom_id > 0';
    private const SUBJECT_LABEL = "IF(st.attendance_id > 0, CONCAT_WS(' at ', st.date, COALESCE(NULLIF(sev.name, ''), spk.name, skg.name)), CONCAT(COALESCE(NULLIF(sa.custom_name, ''), ska.name, sal.name, saw.name),
                    IF(COALESCE(sa.rank, sr.rank, 0) > 0, CONCAT(' ', COALESCE(sa.rank, sr.rank)), '')))";

    /** @var array<int, bool> */
    private array $adminMemo = [];

    private const NOT_FOUND  = 'Cannot find Note.';
    private const NOT_ORIGIN = 'Only officers of the park or kingdom that wrote this note, or an ORK admin, may change it.';
    private const ABOUT_SELF = 'You cannot write, change or delete notes about yourself.';

    /** Anything that is not a known level is read as ORK Admin: bad data may only hide a note. */
    public static function storedLevel(int $stored): int
    {
        return isset(self::LABELS[$stored]) ? $stored : self::LEVEL_ADMIN;
    }

    // ---- Authority ---------------------------------------------------------

    private function isAdmin(int $viewer): bool
    {
        return $viewer > 0
            && ($this->adminMemo[$viewer] ??= (bool) Ork3::$Lib->authorization->HasAuthority($viewer, AUTH_ADMIN, 0, AUTH_EDIT));
    }

    /** The highest level $viewer reaches over a park and its kingdom: 0 none, else a LEVEL_*. */
    public function authority(int $viewer, int $kingdomId, int $parkId): int
    {
        if ($this->isAdmin($viewer)) {
            return self::LEVEL_ADMIN;
        }

        return Ork3::$Lib->recommendationvisibility->officerLevel($viewer, $kingdomId, $parkId);
    }

    /** @return array{MundaneId: int, ParkId: int, KingdomId: int}|null the player's home, read live */
    public function home(int $mundaneId): ?array
    {
        if ($mundaneId <= 0) {
            return null;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId . ' LIMIT 1');

        return ($rs && $rs->Next())
            ? ['MundaneId' => $mundaneId, 'ParkId' => (int) $rs->park_id, 'KingdomId' => (int) $rs->kingdom_id]
            : null;
    }

    /**
     * The park or unit a note is on, in the shape home() gives for a player. Barred is
     * true for someone in the unit: they are to it what a player is to their own notes.
     *
     * @return array{MundaneId: int, ParkId: int, KingdomId: int, Type: string, Id: int, Name: string, Barred: bool}|null
     */
    private function place(int $viewer, string $type, int $id): ?array
    {
        if ($id <= 0 || !in_array($type, self::PLACES, true)) {
            return null;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet($type === self::ON_PARK
            ? 'SELECT name, park_id, kingdom_id, 0 AS barred FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $id
            : 'SELECT u.name, 0 AS park_id, 0 AS kingdom_id,
                      (EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'unit_mundane um WHERE um.unit_id = u.unit_id AND um.mundane_id = ' . $viewer . " AND um.active = 'Active')
                       OR EXISTS (SELECT 1 FROM " . DB_PREFIX . 'authorization ua WHERE ua.unit_id = u.unit_id AND ua.mundane_id = ' . $viewer . ')) AS barred
                 FROM ' . DB_PREFIX . 'unit u WHERE u.unit_id = ' . $id);
        if (!$rs || !$rs->Next()) {
            return null;
        }

        return [
            'MundaneId' => 0, 'ParkId' => (int) $rs->park_id, 'KingdomId' => (int) $rs->kingdom_id,
            'Type' => $type, 'Id' => $id, 'Name' => (string) $rs->name, 'Barred' => (int) $rs->barred === 1,
        ];
    }

    /**
     * The levels $viewer may write at on a park or unit, each with the origin it would
     * carry. A unit offers one per park and kingdom its active roster sits in (all who
     * were ever on it when nobody is active, as Authorization::HasUnitOfficerAuthority).
     *
     * @return list<array{Level: int, Label: string, Hint: string, ParkId: int, KingdomId: int}>
     */
    private function placeLevels(int $viewer, array $place): array
    {
        if ($viewer <= 0 || $place['Barred']) {
            return [];
        }
        if ($place['Type'] === self::ON_PARK) {
            return array_map(
                fn ($level) => $level + ['ParkId' => $place['ParkId'], 'KingdomId' => $place['KingdomId']],
                self::levelsUpTo($this->authority($viewer, $place['KingdomId'], $place['ParkId']), self::LEVEL_PARK, self::ON_PARK)
            );
        }
        $sql = 'SELECT DISTINCT m.park_id, p.name AS park, k.kingdom_id, k.name AS kingdom
                  FROM ' . DB_PREFIX . 'unit_mundane um
                  JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = um.mundane_id
                  JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id
                  LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id AND m.park_id > 0
                 WHERE um.unit_id = ' . $place['Id'];
        $homes = $this->rows($sql . " AND um.active = 'Active' ORDER BY kingdom, park") ?: $this->rows($sql . ' ORDER BY kingdom, park');
        $byLevel = [self::LEVEL_PARK => [], self::LEVEL_KINGDOM => []];
        foreach ($homes as $home) {
            $parkId    = (int) $home['park_id'];
            $kingdomId = (int) $home['kingdom_id'];
            $authority = $this->authority($viewer, $kingdomId, $parkId);
            if ($authority >= self::LEVEL_PARK && $parkId > 0) {
                $byLevel[self::LEVEL_PARK][] = $this->placeLevel(self::LEVEL_PARK, 'Park officers of ' . $home['park'], $parkId, $kingdomId);
            }
            if ($authority >= self::LEVEL_KINGDOM) {
                $byLevel[self::LEVEL_KINGDOM][$kingdomId] = $this->placeLevel(self::LEVEL_KINGDOM, 'Kingdom officers of ' . $home['kingdom'], 0, $kingdomId);
            }
        }
        $out = array_merge($byLevel[self::LEVEL_PARK], array_values($byLevel[self::LEVEL_KINGDOM]));
        if ($this->isAdmin($viewer)) {
            $out[] = $this->placeLevel(self::LEVEL_ADMIN, self::LABELS[self::LEVEL_ADMIN], 0, 0);
        }

        return $out;
    }

    private function placeLevel(int $level, string $label, int $parkId, int $kingdomId): array
    {
        return ['Level' => $level, 'Label' => $label, 'Hint' => self::PLACE_HINTS[self::ON_UNIT][$level] ?? self::HINTS[$level], 'ParkId' => $parkId, 'KingdomId' => $kingdomId];
    }

    /** @return array{KingdomId: int, ParkId: int} where a note was written from; one that recorded nowhere falls back to the player's home */
    private static function origin(array $note, array $home): array
    {
        return (int) $note['origin_kingdom_id'] > 0
            ? ['KingdomId' => (int) $note['origin_kingdom_id'], 'ParkId' => (int) $note['origin_park_id']]
            : ['KingdomId' => $home['KingdomId'], 'ParkId' => $home['ParkId']];
    }

    /** An officer's reach over a note's origin. */
    private function originAuthority(int $viewer, array $note, array $home): int
    {
        $origin = self::origin($note, $home);

        return $this->authority($viewer, $origin['KingdomId'], $origin['ParkId']);
    }

    /**
     * Where $viewer would write a note from, and how far their authority goes there.
     * The player's home, or for an attendance record the park or kingdom that hosted it
     * when they are no officer of the home. That place becomes the note's origin.
     *
     * @return array{Level: int, KingdomId: int, ParkId: int} Level 0 when they may not write
     */
    private function writesFrom(int $viewer, array $subject, array $home): array
    {
        $from = ['Level' => 0, 'KingdomId' => $home['KingdomId'], 'ParkId' => $home['ParkId']];
        if ($viewer <= 0 || $viewer === $home['MundaneId']) {
            return $from;
        }
        $from['Level'] = $this->authority($viewer, $home['KingdomId'], $home['ParkId']);
        if ($from['Level'] === 0 && $subject['subject_type'] === self::ON_ATTENDANCE) {
            $host = $this->hostPlace((int) $subject['host_kingdom_id'], (int) $subject['host_park_id']);

            return ['Level' => $this->hostAuthority($viewer, $host)] + $host;
        }

        return $from;
    }

    /** @return array{KingdomId: int, ParkId: int} a park counts under the kingdom it is in now, as a player's home does */
    private function hostPlace(int $kingdomId, int $parkId): array
    {
        return ['KingdomId' => Ork3::$Lib->recommendationvisibility->kingdomOfPark($parkId) ?: $kingdomId, 'ParkId' => $parkId];
    }

    private function hostAuthority(int $viewer, array $host): int
    {
        return $host['KingdomId'] > 0 ? $this->authority($viewer, $host['KingdomId'], $host['ParkId']) : 0;
    }

    private function canRead(int $viewer, array $note, array $home): bool
    {
        if ($viewer <= 0 || !$this->canSeeSubject($viewer, $note, $home)) {
            return false;
        }
        // Checked first: no office, ORK Admin included, shows a player an officer-only note about themselves.
        if ($viewer === $home['MundaneId']) {
            return $note['level'] === self::LEVEL_SHARED;
        }
        $need = max(self::LEVEL_PARK, $note['level']);

        return $this->authority($viewer, $home['KingdomId'], $home['ParkId']) >= $need
            || $this->originAuthority($viewer, $note, $home) >= $need;
    }

    /** Whether $viewer may know there could be notes here. Recommendations hide, and a unit from its own people. */
    private function canSeeSubject(int $viewer, array $row, array $home): bool
    {
        if (!empty($home['Barred'])) {
            return false;
        }
        if ($row['subject_type'] !== self::ON_RECOMMENDATION) {
            return true;
        }

        return $viewer !== $home['MundaneId'] && Ork3::$Lib->recommendationvisibility->canSee($viewer, [
            'MundaneId'       => $home['MundaneId'],
            'KingdomId'       => $home['KingdomId'],
            'ParkId'          => $home['ParkId'],
            'RecommendedById' => (int) $row['rec_by'],
            'MonarchyOnly'    => (int) ($row['rec_monarchy_only'] ?? RecommendationVisibility::LEVEL_KINGDOM),
            'PassedToLocal'   => (int) $row['rec_passed'],
        ]);
    }

    /**
     * The lowest level a note on this subject may take: a recommendation's note is no more
     * open than it is. A unit's note goes no lower than the origin it was written from.
     */
    private static function floor(array $row): int
    {
        if ($row['subject_type'] === self::ON_PARK) {
            return self::LEVEL_PARK;
        }
        if ($row['subject_type'] === self::ON_UNIT) {
            return (int) $row['origin_park_id'] > 0 ? self::LEVEL_PARK : ((int) $row['origin_kingdom_id'] > 0 ? self::LEVEL_KINGDOM : self::LEVEL_ADMIN);
        }

        return $row['subject_type'] === self::ON_RECOMMENDATION
            ? max(self::LEVEL_PARK, RecommendationVisibility::effectiveLevel((int) $row['rec_monarchy_only'], (int) $row['rec_passed'] > 0))
            : self::LEVEL_SHARED;
    }

    private function canChange(int $viewer, array $note, array $home): bool
    {
        return $viewer > 0
            && $viewer !== $home['MundaneId']
            && $this->originAuthority($viewer, $note, $home) >= max(self::LEVEL_PARK, $note['level'])
            && !Legend::blocksEdit($viewer, $home['MundaneId']);
    }

    /** @return list<array{Level: int, Label: string, Hint: string}> the levels an authority may write at */
    private static function levelsUpTo(int $authority, int $floor = self::LEVEL_SHARED, string $type = self::ON_PLAYER): array
    {
        $out = [];
        foreach (self::LABELS as $level => $label) {
            if ($authority > 0 && $level >= $floor && $level <= $authority) {
                $out[] = ['Level' => $level, 'Label' => $label, 'Hint' => self::PLACE_HINTS[$type][$level] ?? self::HINTS[$level]];
            }
        }

        return $out;
    }

    /**
     * What the profile shows $viewer. Show is true for the player's own officers,
     * and for anyone else only when there is a note they may read, so a tab never
     * hints at a hidden one.
     *
     * @return array{Show: bool, Officer: bool, CanAdd: bool, Levels: list<array{Level: int, Label: string}>}
     */
    public function access(int $viewer, int $mundaneId): array
    {
        $none = ['Show' => false, 'Officer' => false, 'CanAdd' => false, 'Levels' => []];
        $home = $viewer > 0 ? $this->home($mundaneId) : null;
        if ($home === null) {
            return $none;
        }
        $self      = $viewer === $mundaneId;
        $authority = $self ? 0 : $this->authority($viewer, $home['KingdomId'], $home['ParkId']);
        $show      = $authority > 0 || $this->readable($viewer, $home) !== [];
        $canAdd    = $authority > 0 && !Legend::blocksEdit($viewer, $mundaneId);

        return [
            'Show'    => $show,
            'Officer' => $show && !$self,
            'CanAdd'  => $canAdd,
            'Levels'  => $canAdd ? self::levelsUpTo($authority) : [],
        ];
    }

    // ---- Office held at the time -------------------------------------------

    private function placeName(string $table, int $id, string $columns = 'name'): string
    {
        if ($id <= 0) {
            return '';
        }
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT ' . $columns . ' AS place FROM ' . DB_PREFIX . $table . ' WHERE ' . $table . '_id = ' . $id . ' LIMIT 1');

        return ($rs && $rs->Next()) ? trim((string) $rs->place) : '';
    }

    /**
     * The office $viewer is writing under, to be frozen on the note. Only seats over
     * the given park and kingdom count, and a kingdom note only takes a kingdom seat.
     * Seats that carry authority come first, then the note's own level, then rank.
     *
     * @return array{role: string, park_id: int, kingdom_id: int, label: string}
     */
    public function office(int $viewer, int $level, int $kingdomId, int $parkId): array
    {
        $admin = ['role' => '', 'park_id' => 0, 'kingdom_id' => 0, 'label' => 'ORK Admin'];
        if ($level === self::LEVEL_ADMIN) {
            return $admin;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT o.role, o.park_id, o.kingdom_id FROM ' . DB_PREFIX . 'officer o
              WHERE o.mundane_id = ' . $viewer . '
                AND ((o.park_id = 0 AND o.kingdom_id > 0 AND (o.kingdom_id = ' . $kingdomId . '
                      OR o.kingdom_id = (SELECT k.parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom k WHERE k.kingdom_id = ' . $kingdomId . ')))
                     ' . ($level < self::LEVEL_KINGDOM && $parkId > 0 ? 'OR o.park_id = ' . $parkId : '') . ")
              ORDER BY o.role IN ('Champion', 'GMR'), o.park_id = 0, o.kingdom_id <> " . $kingdomId . ",
                       FIELD(o.role, 'Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR')
              LIMIT 1"
        );
        $seat = ($rs && $rs->Next())
            ? ['role' => (string) $rs->role, 'park_id' => (int) $rs->park_id, 'kingdom_id' => (int) $rs->kingdom_id]
            : null;
        if ($seat === null) {
            if ($this->isAdmin($viewer)) {
                return $admin;
            }
            // Edit access granted directly, with no seat behind it.
            $asKingdom = $this->authority($viewer, $kingdomId, $parkId) >= self::LEVEL_KINGDOM;
            $seat = ['role' => '', 'park_id' => $asKingdom ? 0 : $parkId, 'kingdom_id' => $kingdomId];
        }
        $place = $seat['park_id'] > 0
            ? $this->placeName('park', $seat['park_id'])
            : $this->placeName('kingdom', $seat['kingdom_id'], "IF(abbreviation = '', name, abbreviation)");

        return $seat + ['label' => trim($place . ' ' . ($seat['role'] !== '' ? $seat['role'] : 'authorized editor'))];
    }

    // ---- Reading -----------------------------------------------------------

    /**
     * The award, recommendation or attendance record a note may be put on, or null when there is no such
     * record or it has no player.
     *
     * @return array<string, mixed>|null subject_type, subject_id, mundane_id, label, the rec_* fields canSeeSubject reads and the host_* fields writesFrom reads
     */
    private function subject(string $type, int $id): ?array
    {
        if ($id <= 0 || !in_array($type, [self::ON_AWARD, self::ON_RECOMMENDATION, self::ON_ATTENDANCE], true)) {
            return null;
        }
        $this->db->Clear();
        // A revoked award has given up its mundane_id and keeps the player in stripped_from.
        $rs = $this->db->DataSet(
            'SELECT COALESCE(sr.mundane_id, st.mundane_id, NULLIF(sa.mundane_id, 0), sa.stripped_from, 0) AS mundane_id, ' . self::SUBJECT_LABEL . ' AS label,
                    sr.recommended_by_id AS rec_by, sr.monarchy_only AS rec_monarchy_only, sr.passed_to_local AS rec_passed,
                    st.kingdom_id AS host_kingdom_id, st.park_id AS host_park_id
               FROM (SELECT ' . $id . ' AS id) q
               LEFT JOIN ' . DB_PREFIX . 'awards sa ON sa.awards_id = q.id AND ' . (int) ($type === self::ON_AWARD) . '
               LEFT JOIN ' . DB_PREFIX . 'recommendations sr ON sr.recommendations_id = q.id AND ' . (int) ($type === self::ON_RECOMMENDATION) . '
               LEFT JOIN ' . DB_PREFIX . 'attendance st ON st.attendance_id = q.id AND ' . (int) ($type === self::ON_ATTENDANCE)
            . self::SUBJECT_NAMES
        );
        if (!$rs || !$rs->Next() || (int) $rs->mundane_id <= 0) {
            return null;
        }

        return ['subject_type' => $type, 'subject_id' => $id] + (array) $rs->CurrentFieldSet();
    }

    /**
     * An attendance row can be reassigned to someone else; a note does not go with it, so
     * it then falls back to the name it was written with.
     *
     * @param string $where extra SQL, built from ints only
     *
     * @return list<array<string, mixed>> live notes about a player, whatever they are on, or on a park or unit, unfiltered: callers must apply canRead
     */
    private function load(array $home, int $noteId = 0, string $where = ''): array
    {
        $rows = $this->rows(
            'SELECT n.*, a.persona AS author_persona, e.persona AS editor_persona, p.name AS origin_park, k.name AS origin_kingdom,
                    ' . self::SUBJECT_LABEL . ' AS live_label, sr.recommended_by_id AS rec_by, sr.monarchy_only AS rec_monarchy_only,
                    sr.passed_to_local AS rec_passed
               FROM ' . DB_PREFIX . 'note n
               LEFT JOIN ' . DB_PREFIX . 'mundane a ON a.mundane_id = n.author_id AND n.author_id > 0
               LEFT JOIN ' . DB_PREFIX . 'mundane e ON e.mundane_id = n.editor_id AND n.editor_id > 0
               LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = n.origin_park_id AND n.origin_park_id > 0
               LEFT JOIN ' . DB_PREFIX . "kingdom k ON k.kingdom_id = n.origin_kingdom_id AND n.origin_kingdom_id > 0
               LEFT JOIN " . DB_PREFIX . "awards sa ON n.subject_type = 'award' AND sa.awards_id = n.subject_id
               LEFT JOIN " . DB_PREFIX . "recommendations sr ON n.subject_type = 'recommendation' AND sr.recommendations_id = n.subject_id
               LEFT JOIN " . DB_PREFIX . "attendance st ON n.subject_type = 'attendance' AND st.attendance_id = n.subject_id AND st.mundane_id = n.mundane_id" . self::SUBJECT_NAMES . '
              WHERE ' . (isset($home['Type'])
                ? "n.subject_type = '" . $home['Type'] . "' AND n.subject_id = " . $home['Id']
                : 'n.mundane_id = ' . $home['MundaneId']) . ' AND n.deleted_at IS NULL'
            . ($noteId > 0 ? ' AND n.note_id = ' . $noteId : '') . ($where !== '' ? ' AND (' . $where . ')' : '') . '
              ORDER BY n.note_id'
        );

        return array_map(fn ($row) => array_merge($row, ['level' => self::storedLevel((int) $row['level'])]), $rows);
    }

    private function readable(int $viewer, array $home, string $where = ''): array
    {
        return array_values(array_filter(
            $this->load($home, 0, $where),
            fn ($note) => $this->canRead($viewer, $note, $home)
        ));
    }

    private static function originLabel(array $note): string
    {
        if ($note['level'] === self::LEVEL_ADMIN) {
            return 'ORK Admin';
        }
        if ((int) $note['origin_kingdom_id'] <= 0) {
            return (int) $note['is_import'] ? 'Imported' : 'Origin not recorded';
        }
        $park = $note['level'] === self::LEVEL_KINGDOM ? '' : (string) $note['origin_park'];

        return implode(', ', array_filter([$park, (string) $note['origin_kingdom']]));
    }

    /** What a note is on: '' for the player themselves, else 'Award: Order of the Rose 3'. */
    private static function aboutLabel(array $note): string
    {
        if ($note['subject_type'] === self::ON_PLAYER) {
            return '';
        }
        $name = (string) ($note['live_label'] ?? '') ?: (string) $note['subject_label'];

        return ucfirst($note['subject_type']) . ($name !== '' ? ': ' . $name : '');
    }

    /** The API's shape. Note, Description, GivenBy, Date and DateComplete predate this class. */
    private function present(int $viewer, array $note, array $home): array
    {
        $canChange = $this->canChange($viewer, $note, $home);

        return [
            'NoteId'          => (int) $note['note_id'],
            'SubjectType'     => (string) $note['subject_type'],
            'SubjectId'       => (int) $note['subject_id'],
            'About'           => self::aboutLabel($note),
            'Note'            => (string) $note['title'],
            'Description'     => (string) $note['body'],
            'GivenBy'         => (int) $note['author_id'] > 0 ? (string) $note['author_id'] : (string) $note['author_name'],
            'Date'            => (string) $note['note_date'],
            'DateComplete'    => (string) $note['date_complete'],
            'Level'           => $note['level'],
            'LevelLabel'      => self::LABELS[$note['level']],
            'Origin'          => self::originLabel($note),
            'IsImport'        => (bool) $note['is_import'],
            'EnteredById'     => (int) $note['author_id'],
            'EnteredBy'       => (string) ($note['author_persona'] ?? '') ?: (string) $note['author_name'],
            'EnteredByOffice' => (string) $note['author_office_label'],
            'EditedById'      => (int) $note['editor_id'],
            'EditedBy'        => (string) ($note['editor_persona'] ?? ''),
            'EditedByOffice'  => (string) $note['editor_office_label'],
            'CanEdit'         => $canChange,
            'Levels'          => $canChange ? self::levelsUpTo($this->originAuthority($viewer, $note, $home), min($note['level'], self::floor($note)), $note['subject_type']) : [],
        ];
    }

    /**
     * The notes on one award, recommendation or attendance record, for its panel. An award also
     * brings the notes from the recommendations it was granted from. A recommendation
     * brings those on every recommendation of the same player for the same award and
     * rank, open or closed: the Recommendations Manager shows them as one row, and why
     * an earlier one was dismissed is what the next officer needs.
     *
     * A park or unit brings its own notes, with MundaneId 0.
     *
     * @return array{Show: bool, MundaneId: int, CanAdd: bool, Levels: list<array{Level: int, Label: string, Hint: string}>, Notes: list<array<string, mixed>>}
     */
    public function forSubject(int $viewer, string $type, int $id): array
    {
        $none    = ['Show' => false, 'MundaneId' => 0, 'CanAdd' => false, 'Levels' => [], 'Notes' => []];
        if ($viewer > 0 && ($place = $this->place($viewer, $type, $id)) !== null) {
            $notes  = $this->readable($viewer, $place);
            $levels = $this->placeLevels($viewer, $place);

            return $notes === [] && $levels === [] ? $none : [
                'Show'      => true,
                'MundaneId' => 0,
                'CanAdd'    => $levels !== [],
                'Levels'    => $levels,
                'Notes'     => array_map(fn ($note) => $this->present($viewer, $note, $place), $notes),
            ];
        }
        $subject = $viewer > 0 ? $this->subject($type, $id) : null;
        $home    = $subject !== null ? $this->home((int) $subject['mundane_id']) : null;
        if ($home === null || !$this->canSeeSubject($viewer, $subject, $home)) {
            return $none;
        }
        $recs  = 'SELECT s.recommendations_id FROM ' . DB_PREFIX . 'recommendations s';
        $notes = $this->readable($viewer, $home, match ($type) {
            self::ON_ATTENDANCE => "n.subject_type = 'attendance' AND n.subject_id = $id",
            self::ON_AWARD      => "(n.subject_type = 'award' AND n.subject_id = $id) OR (n.subject_type = 'recommendation' AND n.subject_id IN ($recs WHERE s.granted_awards_id = $id))",
            default             => "n.subject_type = 'recommendation' AND n.subject_id IN ($recs JOIN " . DB_PREFIX . 'recommendations t ON ' . self::SAME_HONOR . " WHERE t.recommendations_id = $id)",
        });
        $authority = $this->writesFrom($viewer, $subject, $home)['Level'];
        if ($notes === [] && $authority <= 0) {
            return $none;
        }
        $levels = Legend::blocksEdit($viewer, $home['MundaneId']) ? [] : self::levelsUpTo($authority, self::floor($subject));

        return [
            'Show'      => true,
            'MundaneId' => $home['MundaneId'],
            'CanAdd'    => $levels !== [],
            'Levels'    => $levels,
            'Notes'     => array_map(fn ($note) => $this->present($viewer, $note, $home), $notes),
        ];
    }

    /** Recommendations s and t are for the same player, award and rank. */
    private const SAME_HONOR = 's.mundane_id = t.mundane_id
            AND (s.recommendations_id = t.recommendations_id OR (t.kingdomaward_id > 0 AND s.kingdomaward_id = t.kingdomaward_id AND s.rank = t.rank))';

    /**
     * How many notes forSubject would show $viewer for each recommendation. Ones with
     * none they may read are left out, never reported as zero-but-hidden.
     *
     * @param list<int> $recIds
     *
     * @return array<int, int> recommendation id => count
     */
    public function recommendationCounts(int $viewer, array $recIds): array
    {
        $ids = array_filter(array_map('intval', $recIds), fn ($id) => $id > 0);
        if ($viewer <= 0 || $ids === []) {
            return [];
        }
        $rows = $this->rows(
            'SELECT t.recommendations_id AS rec_id, t.mundane_id, n.note_id
               FROM ' . DB_PREFIX . 'recommendations t
               JOIN ' . DB_PREFIX . 'recommendations s ON ' . self::SAME_HONOR . '
               JOIN ' . DB_PREFIX . "note n ON n.subject_type = 'recommendation' AND n.subject_id = s.recommendations_id AND n.deleted_at IS NULL
              WHERE t.recommendations_id IN (" . implode(',', $ids) . ')'
        );
        $byPlayer = [];
        foreach ($rows as $row) {
            $byPlayer[(int) $row['mundane_id']][] = [(int) $row['rec_id'], (int) $row['note_id']];
        }

        return $this->countReadable($viewer, self::ON_RECOMMENDATION, $byPlayer);
    }

    /**
     * Which of these attendance records get a notes button for $viewer, and its count.
     * A record is listed when they may write on it (count 0 included) or there is a note
     * they may read. $checkHome also asks about each player's home officers; a list of
     * many players leaves it out and serves the host's officers.
     *
     * @param list<int> $attendanceIds
     *
     * @return array<int, int> attendance id => count
     */
    public function attendanceButtons(int $viewer, array $attendanceIds, bool $checkHome): array
    {
        $ids = array_filter(array_map('intval', $attendanceIds), fn ($id) => $id > 0);
        if ($viewer <= 0 || $ids === []) {
            return [];
        }
        $in = ' WHERE a.mundane_id > 0 AND a.attendance_id IN (' . implode(',', $ids) . ')';
        $rows = $this->rows(
            'SELECT a.attendance_id, a.mundane_id, n.note_id
               FROM ' . DB_PREFIX . 'attendance a
               JOIN ' . DB_PREFIX . "note n ON n.subject_type = 'attendance' AND n.subject_id = a.attendance_id
                AND n.mundane_id = a.mundane_id AND n.deleted_at IS NULL" . $in
        );
        $byPlayer = [];
        foreach ($rows as $row) {
            $byPlayer[(int) $row['mundane_id']][] = [(int) $row['attendance_id'], (int) $row['note_id']];
        }
        $buttons = $this->countReadable($viewer, self::ON_ATTENDANCE, $byPlayer);

        $groups = [];
        foreach ($this->rows('SELECT a.attendance_id, a.mundane_id, a.kingdom_id, a.park_id FROM ' . DB_PREFIX . 'attendance a' . $in) as $row) {
            if ((int) $row['mundane_id'] !== $viewer) {
                $groups[(int) $row['kingdom_id'] . ':' . (int) $row['park_id']][(int) $row['attendance_id']] = (int) $row['mundane_id'];
            }
        }
        $homes = [];
        foreach ($groups as $key => $players) {
            [$kingdomId, $parkId] = array_map('intval', explode(':', $key));
            $host = $this->hostAuthority($viewer, $this->hostPlace($kingdomId, $parkId)) > 0;
            foreach ($players as $id => $mundaneId) {
                if (!$host && $checkHome && !isset($homes[$mundaneId])) {
                    $home = $this->home($mundaneId);
                    $homes[$mundaneId] = $home !== null && $this->authority($viewer, $home['KingdomId'], $home['ParkId']) > 0;
                }
                if ($host || !empty($homes[$mundaneId])) {
                    $buttons[$id] ??= 0;
                }
            }
        }

        return $buttons;
    }

    /**
     * @param array<int, list<array{0: int, 1: int}>> $byPlayer player => [subject id, note id] pairs
     *
     * @return array<int, int> subject id => notes $viewer may read, those with none left out
     */
    private function countReadable(int $viewer, string $type, array $byPlayer): array
    {
        $counts = [];
        foreach ($byPlayer as $mundaneId => $pairs) {
            $home = $this->home($mundaneId);
            if ($home === null) {
                continue;
            }
            $readable = array_flip(array_map('intval', array_column($this->readable($viewer, $home, "n.subject_type = '$type'"), 'note_id')));
            foreach ($pairs as [$id, $noteId]) {
                if (isset($readable[$noteId])) {
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /** Every note about a player that $viewer may read, or an error response (has a 'Status' key). */
    public function forPlayer(int $viewer, int $mundaneId): array
    {
        $home = $this->home($mundaneId);
        if ($home === null) {
            return InvalidParameter('Player not found.');
        }
        $notes = $this->readable($viewer, $home);
        // The same refusal whether or not notes exist, so it says nothing about them.
        if ($notes === [] && $viewer !== $mundaneId && $this->authority($viewer, $home['KingdomId'], $home['ParkId']) <= 0) {
            return NoAuthorization();
        }

        return array_map(fn ($note) => $this->present($viewer, $note, $home), $notes);
    }

    // ---- Writing -----------------------------------------------------------

    private static function date($raw): ?string
    {
        $time = strtotime((string) $raw);

        // strtotime('') is false and date(false) is the epoch; a zero date parses as year -1.
        return ($time === false || (int) date('Y', $time) < 1000) ? null : date('Y-m-d', $time);
    }

    /** A requested level, $default when absent, or null when it is not a level. */
    private static function requestedLevel($raw, int $default): ?int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }

        return is_numeric($raw) && isset(self::LABELS[(int) $raw]) && (string) (int) $raw === trim((string) $raw) ? (int) $raw : null;
    }

    /** The audit log's view of a note; the key names match the rows ork_mundane_note left there. */
    private static function auditState(array $note): array
    {
        return [
            'note_id'       => (int) $note['note_id'],
            'mundane_id'    => (int) $note['mundane_id'],
            'about'         => self::aboutLabel($note),
            'note'          => $note['title'],
            'description'   => $note['body'],
            'given_by'      => (int) $note['author_id'] ?: $note['author_name'],
            'date'          => $note['note_date'],
            'date_complete' => $note['date_complete'],
            'level'         => self::LABELS[$note['level']],
            'origin'        => self::originLabel($note),
        ];
    }

    private function audit(string $method, array $request, array $home, $prior, $post): void
    {
        // The method is the API call for every subject; the entity says what the note is on.
        Ork3::$Lib->dangeraudit->audit('Player::' . $method, $request, ucfirst($home['Type'] ?? self::ON_PLAYER), $home['Id'] ?? $home['MundaneId'], $prior, $post);
    }

    /**
     * On the player, or on one of their awards, recommendations or attendance records when
     * SubjectType and SubjectId are sent. SubjectType park or unit is on that instead, with
     * no player.
     */
    public function add(int $viewer, array $request): array
    {
        if (in_array($request['SubjectType'] ?? '', self::PLACES, true)) {
            return $this->addToPlace($viewer, $request);
        }
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $home = $this->home($mundaneId);
        if ($home === null) {
            return InvalidParameter('Player not found.');
        }
        $type    = (string) ($request['SubjectType'] ?? '') ?: self::ON_PLAYER;
        $subject = ['subject_type' => self::ON_PLAYER, 'subject_id' => $mundaneId, 'label' => ''];
        if ($type !== self::ON_PLAYER) {
            $subject = $this->subject($type, (int) ($request['SubjectId'] ?? 0));
            if ($subject === null || (int) $subject['mundane_id'] !== $mundaneId || !$this->canSeeSubject($viewer, $subject, $home)) {
                return InvalidParameter('Cannot find what this note is about.');
            }
        }
        if ($viewer === $mundaneId) {
            return NoAuthorization(self::ABOUT_SELF);
        }
        if (Legend::blocksEdit($viewer, $mundaneId)) {
            return NoAuthorization(Legend::REFUSED);
        }
        $from      = $this->writesFrom($viewer, $subject, $home);
        $authority = $from['Level'];
        if ($authority <= 0) {
            return NoAuthorization();
        }
        // Clients that predate levels send none and expect what notes always were: shared.
        $floor = self::floor($subject);
        $level = self::requestedLevel($request['Level'] ?? null, $floor);
        if ($level === null || $level < $floor) {
            return InvalidParameter('Choose who can see this note.');
        }
        if ($level > $authority) {
            return NoAuthorization('You cannot write a note at that level.');
        }

        return $this->insert($viewer, $request, $subject, $home, $level, $from);
    }

    /** OriginParkId and OriginKingdomId pick between a unit's places; a park has only its own. */
    private function addToPlace(int $viewer, array $request): array
    {
        $place = $this->place($viewer, (string) $request['SubjectType'], (int) ($request['SubjectId'] ?? 0));
        if ($place === null) {
            return InvalidParameter('Cannot find what this note is about.');
        }
        $levels = $this->placeLevels($viewer, $place);
        if ($levels === []) {
            return NoAuthorization();
        }
        // No default: these notes have no older clients, and who can read one is a deliberate choice.
        $level = self::requestedLevel($request['Level'] ?? null, -1);
        foreach ($levels as $option) {
            if ($option['Level'] === $level && ($place['Type'] === self::ON_PARK
                || ($option['ParkId'] === (int) ($request['OriginParkId'] ?? 0) && $option['KingdomId'] === (int) ($request['OriginKingdomId'] ?? 0)))) {
                return $this->insert($viewer, $request, ['subject_type' => $place['Type'], 'subject_id' => $place['Id'], 'label' => $place['Name']], $place, $level, $option);
            }
        }

        return InvalidParameter('Choose who can see this note.');
    }

    /** Save a note whose author, level and origin have been checked. */
    private function insert(int $viewer, array $request, array $subject, array $home, int $level, array $from): array
    {
        $office = $this->office($viewer, $level, $from['KingdomId'], $from['ParkId']);
        $now    = date('Y-m-d H:i:s');
        $fields = [
            'subject_type' => $subject['subject_type'], 'subject_id' => (int) $subject['subject_id'],
            'subject_label' => mb_substr((string) $subject['label'], 0, 160), 'mundane_id' => $home['MundaneId'], 'level' => $level,
            'origin_park_id' => $from['ParkId'], 'origin_kingdom_id' => $from['KingdomId'], 'author_id' => $viewer,
            'author_office_role' => $office['role'], 'author_office_park_id' => $office['park_id'],
            'author_office_kingdom_id' => $office['kingdom_id'], 'author_office_label' => $office['label'],
            'title' => (string) ($request['Note'] ?? ''), 'body' => (string) ($request['Description'] ?? ''),
            'note_date' => self::date($request['Date'] ?? ''), 'date_complete' => self::date($request['DateComplete'] ?? ''),
            'created' => $now, 'modified' => $now,
        ];
        $noteId = $this->insertInto('note', $fields) ? (int) $this->db->GetLastInsertId() : 0;
        $note   = $noteId > 0 ? ($this->load($home, $noteId)[0] ?? null) : null;
        if ($note === null) {
            return ProcessingError('The note could not be saved.');
        }
        $this->audit('AddNote', $request, $home, null, self::auditState($note));

        return Success($noteId);
    }

    /**
     * The note a write is aimed at, or the refusal. A note $viewer may not read is
     * reported as missing, exactly like one that does not exist.
     *
     * @return array{0: ?array, 1: ?array, 2: ?array} note, home, error
     */
    private function target(int $viewer, array $request): array
    {
        $noteId = (int) ($request['NotesId'] ?? 0);
        if ($noteId <= 0) {
            return [null, null, InvalidParameter('A note must be selected.')];
        }
        $home = $this->place($viewer, (string) ($request['SubjectType'] ?? ''), (int) ($request['SubjectId'] ?? 0))
            ?? $this->home((int) ($request['MundaneId'] ?? 0));
        $note = $home !== null ? ($this->load($home, $noteId)[0] ?? null) : null;
        if ($note === null || !$this->canRead($viewer, $note, $home)) {
            return [null, null, InvalidParameter(self::NOT_FOUND)];
        }
        if ($viewer === $home['MundaneId']) {
            return [null, null, NoAuthorization(self::ABOUT_SELF)];
        }
        if (Legend::blocksEdit($viewer, $home['MundaneId'])) {
            return [null, null, NoAuthorization(Legend::REFUSED)];
        }
        if (!$this->canChange($viewer, $note, $home)) {
            return [null, null, NoAuthorization(self::NOT_ORIGIN)];
        }

        return [$note, $home, null];
    }

    public function edit(int $viewer, array $request): array
    {
        [$note, $home, $error] = $this->target($viewer, $request);
        if ($error !== null) {
            return $error;
        }
        $level = self::requestedLevel($request['Level'] ?? null, $note['level']);
        if ($level === null || $level < min($note['level'], self::floor($note))) {
            return InvalidParameter('Choose who can see this note.');
        }
        if ($level > $this->originAuthority($viewer, $note, $home)) {
            return NoAuthorization('You cannot move a note to that level.');
        }
        $origin = self::origin($note, $home);
        $office = $this->office($viewer, $level, $origin['KingdomId'], $origin['ParkId']);
        $fields = [
            'level' => $level, 'editor_id' => $viewer, 'editor_office_role' => $office['role'],
            'editor_office_park_id' => $office['park_id'], 'editor_office_kingdom_id' => $office['kingdom_id'],
            'editor_office_label' => $office['label'], 'title' => (string) ($request['Note'] ?? ''),
            'body' => (string) ($request['Description'] ?? ''), 'note_date' => self::date($request['Date'] ?? ''),
            'date_complete' => self::date($request['DateComplete'] ?? ''), 'modified' => date('Y-m-d H:i:s'),
        ];
        if (!$this->updateRow('note', $fields, 'note_id = ' . (int) $note['note_id'])) {
            return ProcessingError('The note could not be saved.');
        }
        $after = $this->load($home, (int) $note['note_id'])[0] ?? $note;
        $this->audit('EditNote', $request, $home, self::auditState($note), self::auditState($after));

        return Success((int) $note['note_id']);
    }

    private function softDelete(int $viewer, array $notes): bool
    {
        $ids = implode(',', array_map(fn ($note) => (int) $note['note_id'], $notes));

        return $ids === '' || $this->updateRow('note', ['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => $viewer], "note_id IN ($ids)");
    }

    public function remove(int $viewer, array $request): array
    {
        [$note, $home, $error] = $this->target($viewer, $request);
        if ($error !== null) {
            return $error;
        }
        if (!$this->softDelete($viewer, [$note])) {
            return ProcessingError('The note could not be deleted.');
        }
        $this->audit('RemoveNote', $request, $home, self::auditState($note), null);

        return Success();
    }

    /**
     * Delete a player's notes in bulk. Anyone closing out their OWN tab, officer or
     * not, clears only shared historical imports no officer has touched; an officer
     * clears every note on the player they may change. Notes on the player's awards,
     * recommendations and attendance stay.
     *
     * @return array Success, with the number of notes $viewer can still read as Detail
     */
    public function clear(int $viewer, array $request): array
    {
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $home = $this->home($mundaneId);
        if ($home === null) {
            return InvalidParameter('Invalid player ID.');
        }
        if (Legend::blocksEdit($viewer, $mundaneId)) {
            return NoAuthorization(Legend::REFUSED);
        }
        $self = $viewer === $mundaneId;
        if ($viewer <= 0 || (!$self && $this->authority($viewer, $home['KingdomId'], $home['ParkId']) <= 0)) {
            return NoAuthorization();
        }
        $readable = $this->readable($viewer, $home);
        $going    = array_values(array_filter($readable, fn ($note) => $self
            ? ((int) $note['is_import'] === 1 && (int) $note['editor_id'] === 0)
            : ($note['subject_type'] === self::ON_PLAYER && $this->canChange($viewer, $note, $home))));
        if (!$this->softDelete($viewer, $going)) {
            return ProcessingError('The notes could not be deleted.');
        }
        if ($going !== []) {
            $this->audit('ClearNotes', $request, $home, ['notes' => array_map([self::class, 'auditState'], $going), 'count' => count($going)], null);
        }

        return Success(count($readable) - count($going));
    }

    /**
     * SQL for the audit log, over its alias da: the rows about notes that $viewer may not
     * see, as they carry the text. Nobody sees those on notes about themselves, an ORK admin
     * included, nor about a unit they belong to or manage. A unit or player since merged away
     * is hidden too: the notes moved to the account that was kept, which may be the viewer's.
     */
    public static function hiddenAuditRows(int $viewer): string
    {
        return "da.method_call IN ('Player::AddNote', 'Player::EditNote', 'Player::RemoveNote', 'Player::ClearNotes')
                AND ((da.entity NOT IN ('Park', 'Unit') AND (da.entity_id = {$viewer}
                    OR NOT EXISTS (SELECT 1 FROM " . DB_PREFIX . "mundane nm WHERE nm.mundane_id = da.entity_id)))
                  OR (da.entity = 'Unit' AND (NOT EXISTS (SELECT 1 FROM " . DB_PREFIX . 'unit nu WHERE nu.unit_id = da.entity_id)
                    OR EXISTS (SELECT 1 FROM ' . DB_PREFIX . "unit_mundane num WHERE num.unit_id = da.entity_id AND num.mundane_id = {$viewer} AND num.active = 'Active')
                    OR EXISTS (SELECT 1 FROM " . DB_PREFIX . "authorization nua WHERE nua.unit_id = da.entity_id AND nua.mundane_id = {$viewer}))))";
    }

    /**
     * Move the notes on a park or unit when it is merged into another. Joins the caller's
     * transaction. Where they were written from is moved by mergePark(), for a park.
     */
    public function mergePlace(string $type, int $from, int $to): bool
    {
        return in_array($type, self::PLACES, true)
            && $this->write('UPDATE ' . DB_PREFIX . "note SET subject_id = $to WHERE subject_type = '$type' AND subject_id = $from");
    }

    /**
     * SQL that hands what park $from wrote to the park it was merged into, whose kingdom is
     * $kingdomId. Park-level rows and below go with the park. A kingdom-level row belongs to
     * the kingdom that wrote it, so only the park's name on it changes, and only within that
     * kingdom. $table has the origin columns and level.
     */
    public static function originSql(string $table, int $from, int $to, int $kingdomId): string
    {
        return 'UPDATE ' . DB_PREFIX . $table . " SET origin_park_id = $to, origin_kingdom_id = $kingdomId
                 WHERE origin_park_id = $from AND (level <= " . self::LEVEL_PARK . " OR origin_kingdom_id = $kingdomId)";
    }

    /** Park $from was merged into $to: move the notes on it, and hand over those written from it, wherever they are. */
    public function mergePark(int $from, int $to, int $kingdomId): bool
    {
        return $this->mergePlace(self::ON_PARK, $from, $to)
            && $this->write(self::originSql('note', $from, $to, $kingdomId));
    }

    /** Re-point every note when player $from is merged into $to. */
    public function mergePlayer(int $from, int $to): bool
    {
        $table = 'UPDATE ' . DB_PREFIX . 'note SET ';

        return $this->write($table . "subject_id = $to WHERE subject_type = 'player' AND subject_id = $from")
            && $this->write($table . "mundane_id = $to WHERE mundane_id = $from")
            && $this->write($table . "author_id = $to WHERE author_id = $from")
            && $this->write($table . "editor_id = $to WHERE editor_id = $from")
            && $this->write($table . "deleted_by = $to WHERE deleted_by = $from");
    }
}
