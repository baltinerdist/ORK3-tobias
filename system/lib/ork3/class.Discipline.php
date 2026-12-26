<?php

/**
 * Disciplinary records: the single owner of who may read, write and remove one.
 * Design: docs/superpowers/specs/2026-12-25-disciplinary-records-design.md
 *
 * For officers only. The player a record is about, and anyone named on it as involved,
 * is blocked whatever office they hold, ORK Admin included, and is answered exactly as if
 * the record did not exist. Readers are measured against the player's HOME (now) or the
 * record's ORIGIN (when it was opened), whichever gives more, so a record follows the
 * player and its origin keeps it. Changing it takes authority over the ORIGIN; removing it
 * takes kingdom authority there. Entries are only ever added.
 *
 * $viewer must come from a validated token. Not whitelisted in orkservice/Json.
 */
class Discipline extends Ork3
{
    public const LEVEL_PARK    = 1;
    public const LEVEL_KINGDOM = 2;

    public const LEVELS = [
        self::LEVEL_PARK    => 'Park and kingdom officers',
        self::LEVEL_KINGDOM => 'Kingdom officers only',
    ];

    /** What an officer may add. 'change' is written only by this class. */
    public const KINDS = [
        'incident'     => 'Incident',
        'conversation' => 'Conversation',
        'warning'      => 'Warning',
        'decision'     => 'Decision',
        'correction'   => 'Correction',
    ];

    private const NOT_FOUND = 'Cannot find that record.';

    // ---- Authority ---------------------------------------------------------

    private function authority(int $viewer, int $kingdomId, int $parkId): int
    {
        return $viewer > 0 ? Ork3::$Lib->note->authority($viewer, $kingdomId, $parkId) : 0;
    }

    private function homeAuthority(int $viewer, array $home): int
    {
        return $viewer === $home['MundaneId'] ? 0 : $this->authority($viewer, $home['KingdomId'], $home['ParkId']);
    }

    private function originAuthority(int $viewer, array $row): int
    {
        return $this->authority($viewer, (int) $row['origin_kingdom_id'], (int) $row['origin_park_id']);
    }

    /** An unknown level reads as kingdom only: bad data may only hide a record. */
    private static function level(array $row): int
    {
        return (int) $row['level'] === self::LEVEL_PARK ? self::LEVEL_PARK : self::LEVEL_KINGDOM;
    }

    /** Checked before any office: the subject and those involved never see a record. */
    private static function blocked(int $viewer, array $row): bool
    {
        return $viewer <= 0 || $viewer === (int) $row['mundane_id'] || isset($row['involved'][$viewer]);
    }

    private function canRead(int $viewer, array $row): bool
    {
        return !self::blocked($viewer, $row)
            && max($this->authority($viewer, (int) $row['home_kingdom_id'], (int) $row['home_park_id']), $this->originAuthority($viewer, $row)) >= self::level($row);
    }

    private function canManage(int $viewer, array $row): bool
    {
        return $this->canRead($viewer, $row) && $this->originAuthority($viewer, $row) >= self::level($row);
    }

    private function canRemove(int $viewer, array $row): bool
    {
        return $this->canRead($viewer, $row) && $this->originAuthority($viewer, $row) >= self::LEVEL_KINGDOM;
    }

    // ---- Reading -----------------------------------------------------------

    private function rows(string $sql): array
    {
        $this->db->Clear();
        $rs   = $this->db->DataSet($sql);
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = (array) $rs->CurrentFieldSet();
        }

        return $rows;
    }

    /**
     * @param string $where SQL over d (record) and m (its player), built from ints only
     *
     * @return list<array<string, mixed>> live records $viewer may read, newest first
     */
    private function readable(int $viewer, string $where): array
    {
        if ($viewer <= 0) {
            return [];
        }
        $rows = $this->rows('SELECT d.*, m.persona, m.park_id AS home_park_id, m.kingdom_id AS home_kingdom_id, p.name AS origin_park, k.name AS origin_kingdom,
                    hp.name AS home_park, hk.name AS home_kingdom
               FROM ' . DB_PREFIX . 'discipline d
               JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = d.mundane_id
               LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = d.origin_park_id
               LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = d.origin_kingdom_id
               LEFT JOIN ' . DB_PREFIX . 'park hp ON hp.park_id = m.park_id
               LEFT JOIN ' . DB_PREFIX . "kingdom hk ON hk.kingdom_id = m.kingdom_id
              WHERE d.removed_at IS NULL AND ($where) ORDER BY d.status, d.discipline_id DESC");
        if ($rows === []) {
            return [];
        }
        $involved = [];
        foreach ($this->rows('SELECT i.discipline_id, i.mundane_id, m.persona FROM ' . DB_PREFIX . 'discipline_involved i
                LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = i.mundane_id
               WHERE i.discipline_id IN (' . implode(',', array_map(fn ($r) => (int) $r['discipline_id'], $rows)) . ')') as $i) {
            $involved[(int) $i['discipline_id']][(int) $i['mundane_id']] = (string) $i['persona'];
        }
        $out = [];
        foreach ($rows as $row) {
            $row['involved'] = $involved[(int) $row['discipline_id']] ?? [];
            if ($this->canRead($viewer, $row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private function find(int $viewer, int $id): ?array
    {
        return $id > 0 ? ($this->readable($viewer, "d.discipline_id = $id")[0] ?? null) : null;
    }

    private function present(int $viewer, array $row): array
    {
        $manage = $this->canManage($viewer, $row);
        $remove = $this->canRemove($viewer, $row);

        return [
            'DisciplineId' => (int) $row['discipline_id'],
            'MundaneId'    => (int) $row['mundane_id'],
            'Persona'      => (string) $row['persona'],
            'Home'         => implode(', ', array_filter([(string) $row['home_park'], (string) $row['home_kingdom']])),
            'Title'        => (string) $row['title'],
            'Status'       => (string) $row['status'],
            'Level'        => self::level($row),
            'LevelLabel'   => self::LEVELS[self::level($row)],
            'Origin'       => implode(', ', array_filter([(string) $row['origin_park'], (string) $row['origin_kingdom']])),
            'SuspensionId' => (int) $row['suspension_id'],
            'Conduct'      => CodeOfConduct::cited($row),
            'Authority'    => DisciplinaryAuthority::cited($row),
            'Involved'     => $row['involved'],
            'Created'      => substr((string) $row['created'], 0, 10),
            'Modified'     => substr((string) $row['modified'], 0, 10),
            'CanManage'    => $manage,
            'CanRemove'    => $remove,
        ];
    }

    /**
     * Whether a profile links to the player's records for $viewer. Their officers always get
     * the link, so it says nothing about whether there are any; others only when there is
     * one they may read. The player never does.
     *
     * @return array{Show: bool, Count: int}
     */
    public function access(int $viewer, int $mundaneId): array
    {
        $home = $viewer > 0 ? Ork3::$Lib->note->home($mundaneId) : null;
        if ($home === null || $viewer === $mundaneId) {
            return ['Show' => false, 'Count' => 0];
        }
        $count = count($this->readable($viewer, "d.mundane_id = $mundaneId"));

        return ['Show' => $count > 0 || $this->homeAuthority($viewer, $home) > 0, 'Count' => $count];
    }

    /** Everything $viewer may see on a player, or null when that is nothing at all. */
    public function forPlayer(int $viewer, int $mundaneId): ?array
    {
        $home = $viewer > 0 ? Ork3::$Lib->note->home($mundaneId) : null;
        if ($home === null || $viewer === $mundaneId) {
            return null;
        }
        $authority = $this->homeAuthority($viewer, $home);
        $rows      = $this->readable($viewer, "d.mundane_id = $mundaneId");
        if ($authority <= 0 && $rows === []) {
            return null;
        }
        $entries = [];
        if ($rows !== []) {
            foreach ($this->rows('SELECT e.*, a.persona FROM ' . DB_PREFIX . 'discipline_entry e
                    LEFT JOIN ' . DB_PREFIX . 'mundane a ON a.mundane_id = e.author_id
                   WHERE e.discipline_id IN (' . implode(',', array_map(fn ($r) => (int) $r['discipline_id'], $rows)) . ')
                   ORDER BY IFNULL(e.happened_on, DATE(e.created)), e.discipline_entry_id') as $e) {
                $entries[(int) $e['discipline_id']][] = [
                    'Kind' => (string) $e['kind'], 'KindLabel' => self::KINDS[$e['kind']] ?? 'Change', 'HappenedOn' => (string) $e['happened_on'],
                    'Body' => (string) $e['body'], 'AuthorId' => (int) $e['author_id'], 'Author' => (string) $e['persona'],
                    'Office' => (string) $e['author_office_label'], 'Created' => substr((string) $e['created'], 0, 10),
                ];
            }
        }
        // One that has run out must not be shown as active.
        Ork3::$Lib->suspension->expire($mundaneId);
        $writable = !Legend::blocksEdit($viewer, $mundaneId);
        $player   = $this->rows('SELECT persona FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $mundaneId")[0];
        $history  = Ork3::$Lib->suspension->history($mundaneId);
        $linked   = array_map(fn ($r) => (int) $r['suspension_id'], $rows);

        // A log, newest first, by when it happened and not when it was typed in. Open ones lead.
        $dateOf  = fn ($r) => ($entries[(int) $r['discipline_id']][0]['HappenedOn'] ?? '') ?: substr((string) $r['created'], 0, 10);
        usort($rows, fn ($a, $b) => [$a['status'] === 'closed', $dateOf($b), (int) $b['discipline_id']] <=> [$b['status'] === 'closed', $dateOf($a), (int) $a['discipline_id']]);

        return [
            'MundaneId'   => $mundaneId,
            'Persona'     => (string) $player['persona'],
            'ParkId'      => $home['ParkId'],
            'KingdomId'   => $home['KingdomId'],
            'CanCreate'   => $authority > 0 && $writable,
            'CanAdd'      => $writable,
            'Code'        => CodeOfConduct::version(),
            'NewForm'     => Ork3::$Lib->disciplinaryauthority->form([$home], $mundaneId, null),
            'Levels'      => array_filter(self::LEVELS, fn ($level) => $level <= $authority, ARRAY_FILTER_USE_KEY),
            // An officer here only for a record from elsewhere sees just the suspensions it links to.
            'Suspensions' => $authority > 0 ? $history : array_values(array_filter($history, fn ($s) => in_array($s['SuspensionId'], $linked, true))),
            'Records'     => array_map(fn ($r) => $this->present($viewer, $r) + [
                'Date'    => $dateOf($r),
                'Entries' => $entries[(int) $r['discipline_id']] ?? [],
                'Form'    => $this->canManage($viewer, $r) ? Ork3::$Lib->disciplinaryauthority->form(self::homes($r), $mundaneId, DisciplinaryAuthority::cited($r)) : null,
            ], $rows),
        ];
    }

    /** Records on a park's or kingdom's players, or opened there. Null when $viewer is no officer of it. */
    public function forPlace(int $viewer, int $kingdomId, int $parkId): ?array
    {
        $park      = $parkId > 0;
        $kingdomId = $park ? (int) Ork3::$Lib->recommendationvisibility->kingdomOfPark($parkId) : $kingdomId;
        if ($kingdomId <= 0 || $this->authority($viewer, $kingdomId, $parkId) < ($park ? self::LEVEL_PARK : self::LEVEL_KINGDOM)) {
            return null;
        }
        $in   = 'IN (SELECT kingdom_id FROM ' . DB_PREFIX . "kingdom WHERE kingdom_id = $kingdomId OR parent_kingdom_id = $kingdomId)";
        $rows = $this->readable($viewer, $park
            ? "m.park_id = $parkId OR d.origin_park_id = $parkId"
            : "m.kingdom_id $in OR d.origin_kingdom_id $in");
        $name = $this->rows($park
            ? 'SELECT name FROM ' . DB_PREFIX . "park WHERE park_id = $parkId"
            : 'SELECT name FROM ' . DB_PREFIX . "kingdom WHERE kingdom_id = $kingdomId")[0]['name'] ?? '';

        // As on the player's page: a record with no authority of its own shows its suspension's.
        $theirs = [];
        $ids    = array_filter(array_unique(array_map(fn ($r) => (int) $r['suspension_id'], $rows)));
        if ($ids !== []) {
            foreach ($this->rows('SELECT suspension_id, authority_bodies, authority_officers, authority_other FROM ' . DB_PREFIX . 'suspension WHERE suspension_id IN (' . implode(',', $ids) . ')') as $s) {
                $theirs[(int) $s['suspension_id']] = DisciplinaryAuthority::label(DisciplinaryAuthority::cited($s));
            }
        }

        return ['Name' => (string) $name, 'KingdomId' => $kingdomId, 'ParkId' => $parkId, 'Records' => array_map(fn ($r) => $this->present($viewer, $r) + [
            'AuthorityLabel' => DisciplinaryAuthority::label(DisciplinaryAuthority::cited($r)) ?: ($theirs[(int) $r['suspension_id']] ?? ''),
        ], $rows)];
    }

    /**
     * The Code of Conduct items and Disciplinary Authority on a player's running suspension,
     * for the suspension form. Null unless $viewer may set suspensions there, and always for
     * the player: they are never shown them. $sent is a form that was refused, to show its
     * choices again in place of what is saved.
     *
     * @return array{running: bool, conduct: array, authority: array}|null each with items and other; running is whether they are suspended now
     */
    public function suspensionCites(int $viewer, int $mundaneId, ?array $sent = null): ?array
    {
        $home = $viewer > 0 ? Ork3::$Lib->note->home($mundaneId) : null;
        if ($home === null || $this->homeAuthority($viewer, $home) < self::LEVEL_KINGDOM) {
            return null;
        }
        Ork3::$Lib->suspension->expire($mundaneId);
        $open = Ork3::$Lib->suspension->open($mundaneId);
        $by   = $open['Authority'] ?? null;
        if ($sent !== null) {
            $chosen = Ork3::$Lib->disciplinaryauthority->chosen($sent, false, [$home], $mundaneId, $by);
            $by     = isset($chosen['Status']) ? null : DisciplinaryAuthority::cited($chosen);
        }

        return [
            'running'   => $open !== null,
            'conduct'   => ['items' => array_map('strval', array_keys($open['Conduct']['Items'] ?? [])), 'other' => $open['Conduct']['Other'] ?? ''],
            'authority' => Ork3::$Lib->disciplinaryauthority->form([$home], $mundaneId, $by),
        ];
    }

    /** The player a record is on, for a link that has only the record; 0 when $viewer may not read it. */
    public function playerOf(int $viewer, int $id): int
    {
        return (int) ($this->find($viewer, $id)['mundane_id'] ?? 0);
    }

    // ---- Writing -----------------------------------------------------------

    private function write(string $sql, array $fields): bool
    {
        $this->db->Clear();
        foreach ($fields as $name => $value) {
            $this->db->$name = $value;
        }
        $ok = $this->db->ExecuteChecked($sql);
        $this->db->Clear();

        return (bool) $ok;
    }

    private function insert(string $table, array $fields): bool
    {
        $names = array_keys($fields);

        return $this->write('INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', $names) . ') VALUES (:' . implode(', :', $names) . ')', $fields);
    }

    /** Rows are filed under the record, not the player, so ListAuditLog can hide them from its subject and those involved. */
    private function audit(int $viewer, string $method, array $request, int $id, $prior, $post): void
    {
        Ork3::$Lib->dangeraudit->audit('Discipline::' . $method, ['by_whom_id' => $viewer] + $request, 'Discipline', $id, $prior, $post);
    }

    /** The office an entry is written under: from the player's home if they have authority there, else the origin. */
    private function office(int $viewer, array $row): string
    {
        $home = $this->authority($viewer, (int) $row['home_kingdom_id'], (int) $row['home_park_id']) > 0;

        return Ork3::$Lib->note->office(
            $viewer,
            self::LEVEL_PARK,
            (int) $row[$home ? 'home_kingdom_id' : 'origin_kingdom_id'],
            (int) $row[$home ? 'home_park_id' : 'origin_park_id']
        )['label'];
    }

    private function addEntryRow(int $viewer, array $row, string $kind, ?string $date, string $body): bool
    {
        $now = date('Y-m-d H:i:s');

        return $this->insert('discipline_entry', [
            'discipline_id' => (int) $row['discipline_id'], 'kind' => $kind, 'happened_on' => $date, 'body' => $body,
            'author_id' => $viewer, 'author_office_label' => mb_substr($this->office($viewer, $row), 0, 160), 'created' => $now,
        ]) && $this->write('UPDATE ' . DB_PREFIX . 'discipline SET modified = :modified WHERE discipline_id = ' . (int) $row['discipline_id'], ['modified' => $now]);
    }

    /** @return array{0: string, 1: ?string, 2: string}|array{Status: int} kind, date and text, or the refusal */
    private static function entryFrom(array $request): array
    {
        $kind = (string) ($request['Kind'] ?? '');
        $body = trim((string) ($request['Body'] ?? ''));
        $date = DateTime::createFromFormat('!Y-m-d', trim((string) ($request['HappenedOn'] ?? '')));
        if (!isset(self::KINDS[$kind])) {
            return InvalidParameter('Choose what kind of entry this is.');
        }
        if ($body === '' || mb_strlen($body) > 10000) {
            return InvalidParameter('Describe what happened, in up to 10,000 characters.');
        }
        // A day's grace: the server's date can be behind the officer's.
        if (!$date || $date->format('Y-m-d') !== trim((string) $request['HappenedOn']) || $date > new DateTime('+1 day')) {
            return InvalidParameter('Enter the date it happened. It cannot be in the future.');
        }

        return [$kind, $date->format('Y-m-d'), $body];
    }

    private function suspensionOf(int $mundaneId, int $suspensionId): ?array
    {
        foreach (Ork3::$Lib->suspension->history($mundaneId) as $s) {
            if ($s['SuspensionId'] === $suspensionId) {
                return $s;
            }
        }

        return null;
    }

    /** Whose officers may be named on a record: the player's home now, and where it was opened. */
    private static function homes(array $row): array
    {
        return [
            ['ParkId' => (int) $row['home_park_id'], 'KingdomId' => (int) $row['home_kingdom_id']],
            ['ParkId' => (int) $row['origin_park_id'], 'KingdomId' => (int) $row['origin_kingdom_id']],
        ];
    }

    /** A record that comes with a suspension must say who conducted it, unless the suspension already does. */
    private function needsAuthority(int $mundaneId, int $suspensionId): bool
    {
        $suspension = $suspensionId > 0 ? $this->suspensionOf($mundaneId, $suspensionId) : null;

        return $suspension !== null && DisciplinaryAuthority::label($suspension['Authority']) === '';
    }

    /** The people to name as involved, or a refusal. An officer who is involved asks another to write the record. */
    private function involvedFrom(int $viewer, int $mundaneId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        if (in_array($viewer, $ids, true)) {
            return InvalidParameter('You cannot name yourself. If you are involved, ask another officer to write this record.');
        }
        if (in_array($mundaneId, $ids, true)) {
            return InvalidParameter('The player this record is about is already blocked from it.');
        }
        $found = $ids === [] ? 0 : (int) $this->rows('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'mundane WHERE mundane_id IN (' . implode(',', $ids) . ')')[0]['n'];

        return $found === count($ids) ? $ids : InvalidParameter('Player not found.');
    }

    /** Open a record with its first entry. Everything is saved, or nothing is. */
    public function create(int $viewer, array $request): array
    {
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $home      = Ork3::$Lib->note->home($mundaneId);
        $authority = $home !== null ? $this->homeAuthority($viewer, $home) : 0;
        if ($authority <= 0) {
            return NoAuthorization();
        }
        if (Legend::blocksEdit($viewer, $mundaneId)) {
            return NoAuthorization(Legend::REFUSED);
        }
        $title = trim((string) ($request['Title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            return InvalidParameter('Give the record a short title.');
        }
        $level = (int) ($request['Level'] ?? 0);
        if (!isset(self::LEVELS[$level]) || $level > $authority) {
            return InvalidParameter('Choose who can see this record.');
        }
        $entry = self::entryFrom($request);
        if (isset($entry['Status'])) {
            return $entry;
        }
        $conduct = CodeOfConduct::chosen($request);
        if (isset($conduct['Status'])) {
            return $conduct;
        }
        $involved = $this->involvedFrom($viewer, $mundaneId, (array) ($request['Involved'] ?? []));
        if (isset($involved['Status'])) {
            return $involved;
        }
        $suspensionId = (int) ($request['SuspensionId'] ?? 0);
        if ($suspensionId > 0 && $this->suspensionOf($mundaneId, $suspensionId) === null) {
            return InvalidParameter('Cannot find that suspension.');
        }
        $by = Ork3::$Lib->disciplinaryauthority->chosen($request, $this->needsAuthority($mundaneId, $suspensionId), [$home], $mundaneId);
        if (isset($by['Status'])) {
            return $by;
        }
        $now = date('Y-m-d H:i:s');
        $row = [
            'mundane_id' => $mundaneId, 'title' => $title, 'status' => 'open', 'level' => $level, 'origin_park_id' => $home['ParkId'],
            'origin_kingdom_id' => $home['KingdomId'], 'suspension_id' => $suspensionId, 'created' => $now, 'modified' => $now,
        ] + $conduct + $by;
        $id    = 0;
        $saved = $this->together(function () use ($viewer, $row, $home, $entry, $involved, $now, &$id): bool {
            $id = $this->insert('discipline', $row) ? (int) $this->db->GetLastInsertId() : 0;
            $ok = $id > 0 && $this->addEntryRow($viewer, $row + ['discipline_id' => $id, 'home_park_id' => $home['ParkId'], 'home_kingdom_id' => $home['KingdomId']], ...$entry);
            foreach ($involved as $who) {
                $ok = $ok && $this->insert('discipline_involved', ['discipline_id' => $id, 'mundane_id' => $who, 'added_by' => $viewer, 'created' => $now]);
            }

            return $ok;
        });
        if (!$saved) {
            return ProcessingError('The record could not be saved.');
        }
        $this->audit($viewer, 'Create', $request, $id, null, $row + ['involved' => $involved]);

        return Success($id);
    }

    public function addEntry(int $viewer, array $request): array
    {
        $row = $this->find($viewer, (int) ($request['DisciplineId'] ?? 0));
        if ($row === null) {
            return InvalidParameter(self::NOT_FOUND);
        }
        if (Legend::blocksEdit($viewer, (int) $row['mundane_id'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $entry = self::entryFrom($request);
        if (isset($entry['Status'])) {
            return $entry;
        }
        if (!$this->together(fn () => $this->addEntryRow($viewer, $row, ...$entry))) {
            return ProcessingError('The entry could not be saved.');
        }
        $this->audit($viewer, 'AddEntry', $request, (int) $row['discipline_id'], null, ['kind' => $entry[0], 'happened_on' => $entry[1], 'body' => $entry[2]]);

        return Success();
    }

    /**
     * Close or reopen a record, change who can see it or which Code of Conduct items or
     * Disciplinary Authority it names, or link a suspension. Each change is written into the record as an entry.
     */
    public function update(int $viewer, array $request): array
    {
        $row = $this->find($viewer, (int) ($request['DisciplineId'] ?? 0));
        if ($row === null) {
            return InvalidParameter(self::NOT_FOUND);
        }
        if (Legend::blocksEdit($viewer, (int) $row['mundane_id'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        if (!$this->canManage($viewer, $row)) {
            return NoAuthorization('Only officers of the park or kingdom that opened this record, or an ORK admin, may change it.');
        }
        $set  = [];
        $said = [];
        if (isset($request['RecordStatus']) && $request['RecordStatus'] !== $row['status']) {
            if (!in_array($request['RecordStatus'], ['open', 'closed'], true)) {
                return InvalidParameter('A record is open or closed.');
            }
            $set['status'] = $request['RecordStatus'];
            $said[] = $set['status'] === 'closed' ? 'Closed the record.' : 'Reopened the record.';
        }
        if (isset($request['Level']) && (int) $request['Level'] !== self::level($row)) {
            if (!isset(self::LEVELS[(int) $request['Level']])) {
                return InvalidParameter('Choose who can see this record.');
            }
            if (!$this->canRemove($viewer, $row)) {
                return NoAuthorization('Only kingdom officers may change who can see a record.');
            }
            $set['level'] = (int) $request['Level'];
            $said[] = 'Changed who can see this to: ' . self::LEVELS[$set['level']] . '.';
        }
        if (isset($request['SuspensionId']) && (int) $request['SuspensionId'] !== (int) $row['suspension_id']) {
            $id         = (int) $request['SuspensionId'];
            $suspension = $id > 0 ? $this->suspensionOf((int) $row['mundane_id'], $id) : null;
            if ($id > 0 && $suspension === null) {
                return InvalidParameter('Cannot find that suspension.');
            }
            $set['suspension_id'] = $id;
            $said[] = $suspension === null ? 'Unlinked the suspension.' : 'Linked the suspension from ' . ($suspension['StartedOn'] ?: 'an unrecorded date') . '.';
        }
        if (isset($request['ConductItems']) || isset($request['ConductOther'])) {
            $conduct = CodeOfConduct::chosen($request);
            if (isset($conduct['Status'])) {
                return $conduct;
            }
            if (array_diff_assoc($conduct, $row) !== []) {
                $was  = CodeOfConduct::label($row);
                $set += $conduct;
                $said[] = "Changed the Code of Conduct items from $was to " . CodeOfConduct::label($conduct) . '.';
            }
        }
        $needed = $this->needsAuthority((int) $row['mundane_id'], (int) ($set['suspension_id'] ?? $row['suspension_id']));
        if (isset($request['AuthorityBodies']) || isset($request['AuthorityOther'])) {
            $was = DisciplinaryAuthority::cited($row);
            $by  = Ork3::$Lib->disciplinaryauthority->chosen($request, $needed, self::homes($row), (int) $row['mundane_id'], $was);
            if (isset($by['Status'])) {
                return $by;
            }
            if (array_diff_assoc($by, $row) !== []) {
                $set   += $by;
                $said[] = 'Changed the Disciplinary Authority from ' . (DisciplinaryAuthority::label($was) ?: 'none') . ' to ' . (DisciplinaryAuthority::label(DisciplinaryAuthority::cited($by)) ?: 'none') . '.';
            }
        } elseif (isset($set['suspension_id']) && $needed && DisciplinaryAuthority::label(DisciplinaryAuthority::cited($row)) === '') {
            return InvalidParameter('Choose the Disciplinary Authority: that suspension does not say who conducted it.');
        }
        if ($set === []) {
            return Success();
        }
        $sql = implode(', ', array_map(fn ($f) => "$f = :$f", array_keys($set)));
        if (!$this->together(fn () => $this->write('UPDATE ' . DB_PREFIX . 'discipline SET ' . $sql . ' WHERE discipline_id = ' . (int) $row['discipline_id'], $set)
            && $this->addEntryRow($viewer, $row, 'change', null, implode(' ', $said)))) {
            return ProcessingError('The change could not be saved.');
        }
        $this->audit($viewer, 'Update', $request, (int) $row['discipline_id'], array_intersect_key($row, $set), $set);

        return Success();
    }

    /** Name someone as involved, which blocks them, or undo that ($request['Remove']), which takes kingdom authority. */
    public function involve(int $viewer, array $request): array
    {
        $row = $this->find($viewer, (int) ($request['DisciplineId'] ?? 0));
        if ($row === null) {
            return InvalidParameter(self::NOT_FOUND);
        }
        if (Legend::blocksEdit($viewer, (int) $row['mundane_id'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $undo = !empty($request['Remove']);
        if (!($undo ? $this->canRemove($viewer, $row) : $this->canManage($viewer, $row))) {
            return NoAuthorization($undo ? 'Only kingdom officers may unblock someone.' : 'Only officers of the park or kingdom that opened this record, or an ORK admin, may change it.');
        }
        $who = (int) ($request['InvolvedId'] ?? 0);
        $id  = (int) $row['discipline_id'];
        if ($undo) {
            if (!isset($row['involved'][$who])) {
                return InvalidParameter('They are not named on this record.');
            }
            $name = $row['involved'][$who];
            $save = fn () => $this->write('DELETE FROM ' . DB_PREFIX . "discipline_involved WHERE discipline_id = $id AND mundane_id = $who", []);
        } else {
            $ids = $this->involvedFrom($viewer, (int) $row['mundane_id'], [$who]);
            if (isset($ids['Status'])) {
                return $ids;
            }
            if ($ids === []) {
                return InvalidParameter('Choose a player.');
            }
            if (isset($row['involved'][$who])) {
                return Success();
            }
            $name = (string) $this->rows('SELECT persona FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $who")[0]['persona'];
            $save = fn () => $this->insert('discipline_involved', ['discipline_id' => $id, 'mundane_id' => $who, 'added_by' => $viewer, 'created' => date('Y-m-d H:i:s')]);
        }
        $said = $undo ? "Removed $name from those involved. They may see this record if their office allows." : "Named $name as involved. They cannot see this record.";
        if (!$this->together(fn () => $save() && $this->addEntryRow($viewer, $row, 'change', null, $said))) {
            return ProcessingError('The change could not be saved.');
        }
        $this->audit($viewer, $undo ? 'Uninvolve' : 'Involve', $request, $id, null, ['mundane_id' => $who, 'persona' => $name]);

        return Success();
    }

    /** Take a record off every page. The row stays, and the audit log keeps the text and the reason. */
    public function remove(int $viewer, array $request): array
    {
        $row = $this->find($viewer, (int) ($request['DisciplineId'] ?? 0));
        if ($row === null) {
            return InvalidParameter(self::NOT_FOUND);
        }
        if (Legend::blocksEdit($viewer, (int) $row['mundane_id'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        if (!$this->canRemove($viewer, $row)) {
            return NoAuthorization('Only officers of the kingdom that opened this record, or an ORK admin, may remove it.');
        }
        $reason = trim((string) ($request['Reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 400) {
            return InvalidParameter('Say why this record is being removed.');
        }
        $id    = (int) $row['discipline_id'];
        $prior = array_diff_key($row, ['involved' => 1]) + [
            'involved' => $row['involved'],
            'entries'  => $this->rows('SELECT kind, happened_on, body, author_id, author_office_label, created FROM ' . DB_PREFIX . "discipline_entry WHERE discipline_id = $id ORDER BY discipline_entry_id"),
        ];
        if (!$this->write(
            'UPDATE ' . DB_PREFIX . "discipline SET removed_at = :removed_at, removed_by = :removed_by, removed_reason = :removed_reason WHERE discipline_id = $id",
            ['removed_at' => date('Y-m-d H:i:s'), 'removed_by' => $viewer, 'removed_reason' => $reason]
        )) {
            return ProcessingError('The record could not be removed.');
        }
        $this->audit($viewer, 'Remove', $request, $id, $prior, ['removed_reason' => $reason]);

        return Success();
    }

    /** SQL for the audit log: records $viewer is the subject of or involved in, removed ones too. */
    public static function hiddenFrom(int $viewer): string
    {
        return 'SELECT dh.discipline_id FROM ' . DB_PREFIX . "discipline dh WHERE dh.mundane_id = $viewer
                UNION SELECT dhi.discipline_id FROM " . DB_PREFIX . "discipline_involved dhi WHERE dhi.mundane_id = $viewer";
    }

    /**
     * Park $from was merged into $to, now in $kingdomId: its park officers' records become
     * the surviving park's to manage. Those of a kingdom stay that kingdom's.
     */
    public function mergePark(int $from, int $to, int $kingdomId): bool
    {
        return $this->write(Note::originSql('discipline', $from, $to, $kingdomId), []);
    }

    /** Records, and any block for being involved, follow a player who is merged into another. */
    public function mergePlayer(int $from, int $to): bool
    {
        $p = DB_PREFIX . 'discipline';

        return $this->write("UPDATE $p SET mundane_id = $to WHERE mundane_id = $from", [])
            && $this->write("UPDATE $p SET removed_by = $to WHERE removed_by = $from", [])
            && $this->write(DisciplinaryAuthority::mergeSql('discipline', $from, $to), [])
            && $this->write("UPDATE {$p}_entry SET author_id = $to WHERE author_id = $from", [])
            && $this->write("INSERT IGNORE INTO {$p}_involved (discipline_id, mundane_id, added_by, created) SELECT discipline_id, $to, added_by, created FROM {$p}_involved WHERE mundane_id = $from", [])
            && $this->write("DELETE FROM {$p}_involved WHERE mundane_id = $from", [])
            && $this->write("UPDATE {$p}_involved SET added_by = $to WHERE added_by = $from", []);
    }
}
