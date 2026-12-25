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
 * recommendations. $viewer must come from a validated token. This class is not
 * whitelisted in orkservice/Json.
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
        return $viewer > 0 && (bool) Ork3::$Lib->authorization->HasAuthority($viewer, AUTH_ADMIN, 0, AUTH_EDIT);
    }

    /** The highest level $viewer reaches over a park and its kingdom: 0 none, else a LEVEL_*. */
    private function authority(int $viewer, int $kingdomId, int $parkId): int
    {
        if ($this->isAdmin($viewer)) {
            return self::LEVEL_ADMIN;
        }

        return Ork3::$Lib->recommendationvisibility->officerLevel($viewer, $kingdomId, $parkId);
    }

    /** @return array{MundaneId: int, ParkId: int, KingdomId: int}|null the player's home, read live */
    private function home(int $mundaneId): ?array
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

    /** An officer's reach over a note's origin; notes that recorded none fall back to the player's home. */
    private function originAuthority(int $viewer, array $note, array $home): int
    {
        return (int) $note['origin_kingdom_id'] > 0
            ? $this->authority($viewer, (int) $note['origin_kingdom_id'], (int) $note['origin_park_id'])
            : $this->authority($viewer, $home['KingdomId'], $home['ParkId']);
    }

    private function canRead(int $viewer, array $note, array $home): bool
    {
        if ($viewer <= 0) {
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

    private function canChange(int $viewer, array $note, array $home): bool
    {
        return $viewer > 0
            && $viewer !== $home['MundaneId']
            && $this->originAuthority($viewer, $note, $home) >= max(self::LEVEL_PARK, $note['level'])
            && !Legend::blocksEdit($viewer, $home['MundaneId']);
    }

    /** @return list<array{Level: int, Label: string}> the levels an authority may write at */
    private static function levelsUpTo(int $authority): array
    {
        $out = [];
        foreach (self::LABELS as $level => $label) {
            if ($authority > 0 && $level <= $authority) {
                $out[] = ['Level' => $level, 'Label' => $label];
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
    private function office(int $viewer, int $level, int $kingdomId, int $parkId): array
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

    /** @return list<array<string, mixed>> live notes on a player, unfiltered: callers must apply canRead */
    private function load(int $mundaneId, int $noteId = 0): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT n.*, a.persona AS author_persona, e.persona AS editor_persona, p.name AS origin_park, k.name AS origin_kingdom
               FROM ' . DB_PREFIX . 'note n
               LEFT JOIN ' . DB_PREFIX . 'mundane a ON a.mundane_id = n.author_id AND n.author_id > 0
               LEFT JOIN ' . DB_PREFIX . 'mundane e ON e.mundane_id = n.editor_id AND n.editor_id > 0
               LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = n.origin_park_id AND n.origin_park_id > 0
               LEFT JOIN ' . DB_PREFIX . "kingdom k ON k.kingdom_id = n.origin_kingdom_id AND n.origin_kingdom_id > 0
              WHERE n.subject_type = 'player' AND n.mundane_id = " . $mundaneId . ' AND n.deleted_at IS NULL'
            . ($noteId > 0 ? ' AND n.note_id = ' . $noteId : '') . '
              ORDER BY n.note_id'
        );
        $rows = [];
        while ($rs && $rs->Next()) {
            $row = (array) $rs->CurrentFieldSet();
            $row['level'] = self::storedLevel((int) $row['level']);
            $rows[] = $row;
        }

        return $rows;
    }

    private function readable(int $viewer, array $home): array
    {
        return array_values(array_filter(
            $this->load($home['MundaneId']),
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

    /** The API's shape. Note, Description, GivenBy, Date and DateComplete predate this class. */
    private function present(int $viewer, array $note, array $home): array
    {
        $canChange = $this->canChange($viewer, $note, $home);

        return [
            'NoteId'          => (int) $note['note_id'],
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
            'Levels'          => $canChange ? self::levelsUpTo($this->originAuthority($viewer, $note, $home)) : [],
        ];
    }

    /** Notes on a player that $viewer may read, or an error response (has a 'Status' key). */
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

    /** The audit log's view of a note; the key names match the rows ork_mundane_note left there. */
    private static function auditState(array $note): array
    {
        return [
            'note_id'       => (int) $note['note_id'],
            'mundane_id'    => (int) $note['mundane_id'],
            'note'          => $note['title'],
            'description'   => $note['body'],
            'given_by'      => (int) $note['author_id'] ?: $note['author_name'],
            'date'          => $note['note_date'],
            'date_complete' => $note['date_complete'],
            'level'         => self::LABELS[$note['level']],
            'origin'        => self::originLabel($note),
        ];
    }

    private function audit(string $method, array $request, int $mundaneId, $prior, $post): void
    {
        Ork3::$Lib->dangeraudit->audit('Player::' . $method, $request, 'Player', $mundaneId, $prior, $post);
    }

    public function add(int $viewer, array $request): array
    {
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $home = $this->home($mundaneId);
        if ($home === null) {
            return InvalidParameter('Player not found.');
        }
        if ($viewer === $mundaneId) {
            return NoAuthorization(self::ABOUT_SELF);
        }
        if (Legend::blocksEdit($viewer, $mundaneId)) {
            return NoAuthorization(Legend::REFUSED);
        }
        $authority = $this->authority($viewer, $home['KingdomId'], $home['ParkId']);
        if ($authority <= 0) {
            return NoAuthorization();
        }
        // Clients that predate levels send none and expect what notes always were: shared.
        $level = self::requestedLevel($request['Level'] ?? null, self::LEVEL_SHARED);
        if ($level === null) {
            return InvalidParameter('Choose who can see this note.');
        }
        if ($level > $authority) {
            return NoAuthorization('You cannot write a note at that level.');
        }
        $office = $this->office($viewer, $level, $home['KingdomId'], $home['ParkId']);
        $now    = date('Y-m-d H:i:s');
        $fields = [
            'subject_type' => 'player', 'subject_id' => $mundaneId, 'mundane_id' => $mundaneId, 'level' => $level,
            'origin_park_id' => $home['ParkId'], 'origin_kingdom_id' => $home['KingdomId'], 'author_id' => $viewer,
            'author_office_role' => $office['role'], 'author_office_park_id' => $office['park_id'],
            'author_office_kingdom_id' => $office['kingdom_id'], 'author_office_label' => $office['label'],
            'title' => (string) ($request['Note'] ?? ''), 'body' => (string) ($request['Description'] ?? ''),
            'note_date' => self::date($request['Date'] ?? ''), 'date_complete' => self::date($request['DateComplete'] ?? ''),
            'created' => $now, 'modified' => $now,
        ];
        $saved = $this->write(
            'INSERT INTO ' . DB_PREFIX . 'note (' . implode(', ', array_keys($fields)) . ') VALUES (:' . implode(', :', array_keys($fields)) . ')',
            $fields
        );
        $noteId = $saved ? (int) $this->db->GetLastInsertId() : 0;
        $note   = $noteId > 0 ? ($this->load($mundaneId, $noteId)[0] ?? null) : null;
        if ($note === null) {
            return ProcessingError('The note could not be saved.');
        }
        $this->audit('AddNote', $request, $mundaneId, null, self::auditState($note));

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
        $home = $this->home((int) ($request['MundaneId'] ?? 0));
        $note = $home !== null ? ($this->load($home['MundaneId'], $noteId)[0] ?? null) : null;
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
        if ($level === null) {
            return InvalidParameter('Choose who can see this note.');
        }
        if ($level > $this->originAuthority($viewer, $note, $home)) {
            return NoAuthorization('You cannot move a note to that level.');
        }
        $known  = (int) $note['origin_kingdom_id'] > 0;
        $office = $this->office(
            $viewer,
            $level,
            $known ? (int) $note['origin_kingdom_id'] : $home['KingdomId'],
            $known ? (int) $note['origin_park_id'] : $home['ParkId']
        );
        $fields = [
            'level' => $level, 'editor_id' => $viewer, 'editor_office_role' => $office['role'],
            'editor_office_park_id' => $office['park_id'], 'editor_office_kingdom_id' => $office['kingdom_id'],
            'editor_office_label' => $office['label'], 'title' => (string) ($request['Note'] ?? ''),
            'body' => (string) ($request['Description'] ?? ''), 'note_date' => self::date($request['Date'] ?? ''),
            'date_complete' => self::date($request['DateComplete'] ?? ''), 'modified' => date('Y-m-d H:i:s'),
        ];
        $set = implode(', ', array_map(fn ($f) => "$f = :$f", array_keys($fields)));
        if (!$this->write('UPDATE ' . DB_PREFIX . 'note SET ' . $set . ' WHERE note_id = ' . (int) $note['note_id'], $fields)) {
            return ProcessingError('The note could not be saved.');
        }
        $after = $this->load($home['MundaneId'], (int) $note['note_id'])[0] ?? $note;
        $this->audit('EditNote', $request, $home['MundaneId'], self::auditState($note), self::auditState($after));

        return Success((int) $note['note_id']);
    }

    private function softDelete(int $viewer, array $notes): bool
    {
        $ids = implode(',', array_map(fn ($note) => (int) $note['note_id'], $notes));

        return $ids === '' || $this->write(
            'UPDATE ' . DB_PREFIX . 'note SET deleted_at = :deleted_at, deleted_by = :deleted_by WHERE note_id IN (' . $ids . ')',
            ['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => $viewer]
        );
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
        $this->audit('RemoveNote', $request, $home['MundaneId'], self::auditState($note), null);

        return Success();
    }

    /**
     * Delete a player's notes in bulk. Anyone closing out their OWN tab, officer or
     * not, clears only shared historical imports no officer has touched; an officer
     * clears every note on the player they may change.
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
            : $this->canChange($viewer, $note, $home)));
        if (!$this->softDelete($viewer, $going)) {
            return ProcessingError('The notes could not be deleted.');
        }
        if ($going !== []) {
            $this->audit('ClearNotes', $request, $mundaneId, ['notes' => array_map([self::class, 'auditState'], $going), 'count' => count($going)], null);
        }

        return Success(count($readable) - count($going));
    }

    /** Re-point every note when player $from is merged into $to. */
    public function mergePlayer(int $from, int $to): bool
    {
        $table = 'UPDATE ' . DB_PREFIX . 'note SET ';

        return $this->write($table . "subject_id = $to WHERE subject_type = 'player' AND subject_id = $from", [])
            && $this->write($table . "mundane_id = $to WHERE mundane_id = $from", [])
            && $this->write($table . "author_id = $to WHERE author_id = $from", [])
            && $this->write($table . "editor_id = $to WHERE editor_id = $from", [])
            && $this->write($table . "deleted_by = $to WHERE deleted_by = $from", []);
    }
}
