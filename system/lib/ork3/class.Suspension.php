<?php

/**
 * Suspension history (ork_suspension). The suspended columns on ork_mundane say who is
 * suspended now and are blanked when it ends; these rows are what is left. Everything
 * that sets, lifts or expires a suspension keeps them in step through here.
 * Not whitelisted in orkservice/Json: only Discipline shows these rows, to officers.
 */
class Suspension extends Ork3
{
    private const OVER = "m.suspended_until < CURDATE() AND m.suspended_until IS NOT NULL AND m.suspended_until <> '0000-00-00'";

    private function run(string $sql): bool
    {
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked($sql);
        $this->db->Clear();

        return (bool) $ok;
    }

    /** End every suspension whose last day has passed, or only $mundaneId's. */
    public function expire(int $mundaneId = 0): bool
    {
        $over = self::OVER . ($mundaneId > 0 ? " AND m.mundane_id = $mundaneId" : '');

        // Both or neither: with the player's end date gone, no later run could find the row.
        return $this->together(fn () => $this->run('UPDATE ' . DB_PREFIX . 'suspension s JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = s.mundane_id
                       SET s.ended_how = 'expired', s.ended_on = m.suspended_until
                     WHERE s.ended_how = '' AND " . $over)
            && $this->run('UPDATE ' . DB_PREFIX . 'mundane m
                       SET m.suspended = 0, m.suspended_by_id = NULL, m.suspended_at = NULL, m.suspended_until = NULL,
                           m.suspension = NULL, m.suspension_propagates = 1
                     WHERE ' . $over));
    }

    /**
     * Bring a player's history in line with ork_mundane after it changed: open a row for a
     * new suspension, update the open one for an edit, close it when lifted. False when
     * the history could not be saved.
     */
    public function sync(int $mundaneId, int $actorId): bool
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT m.suspended, s.suspension_id FROM ' . DB_PREFIX . 'mundane m
              LEFT JOIN ' . DB_PREFIX . "suspension s ON s.mundane_id = m.mundane_id AND s.ended_how = ''
             WHERE m.mundane_id = $mundaneId ORDER BY s.suspension_id DESC LIMIT 1");
        if (!$rs || !$rs->Next()) {
            return false;
        }
        $suspended = (int) $rs->suspended === 1;
        $openId    = (int) $rs->suspension_id;
        if (!$suspended) {
            return $this->run('UPDATE ' . DB_PREFIX . "suspension SET ended_how = 'lifted', ended_on = CURDATE(), ended_by_id = $actorId WHERE mundane_id = $mundaneId AND ended_how = ''");
        }
        $now = "IFNULL(m.suspension, '') AS reason, IF(YEAR(m.suspended_at) = 0, NULL, m.suspended_at) AS started_on,
                IF(YEAR(m.suspended_until) = 0, NULL, m.suspended_until) AS planned_until,
                IFNULL(m.suspension_propagates, 1) AS propagates, IFNULL(m.suspended_by_id, 0) AS imposed_by_id
                FROM " . DB_PREFIX . "mundane m WHERE m.mundane_id = $mundaneId";

        return $this->run($openId > 0
            ? 'UPDATE ' . DB_PREFIX . "suspension s JOIN (SELECT $now) n
                  SET s.reason = n.reason, s.started_on = n.started_on, s.planned_until = n.planned_until,
                      s.propagates = n.propagates, s.imposed_by_id = n.imposed_by_id
                WHERE s.suspension_id = $openId"
            : 'INSERT INTO ' . DB_PREFIX . "suspension (mundane_id, kingdom_id, created, reason, started_on, planned_until, propagates, imposed_by_id)
               SELECT m.mundane_id, m.kingdom_id, NOW(), $now");
    }

    /** The suspension a player is under now, as history() gives it, or null. */
    public function open(int $mundaneId): ?array
    {
        foreach ($this->history($mundaneId) as $row) {
            if ($row['EndedHow'] === '') {
                return $row;
            }
        }

        return null;
    }

    /**
     * Check what a suspension form sent for officers only, before anything is saved: the
     * Code of Conduct items and the Disciplinary Authority. Either may be left blank only on
     * a running suspension that has none, from before they were asked for.
     *
     * @return array the columns to set, [] to leave them as they are, or a refusal with a Status
     */
    public function citedFrom(int $mundaneId, array $request): array
    {
        $open  = $this->open($mundaneId);
        $lacks = fn (string $what) => $open !== null && $open[$what]['Items'] === [] && $open[$what]['Other'] === '';
        $set   = [];
        if (!CodeOfConduct::isBlank($request) || !$lacks('Conduct')) {
            $set = CodeOfConduct::chosen($request);
        }
        if (!isset($set['Status']) && (!DisciplinaryAuthority::isBlank($request) || !$lacks('Authority'))) {
            $authority = Ork3::$Lib->disciplinaryauthority->chosen($request, true, [Ork3::$Lib->note->home($mundaneId)], $mundaneId, $open['Authority'] ?? null);
            $set       = isset($authority['Status']) ? $authority : $set + $authority;
        }

        return $set;
    }

    /**
     * Save what citedFrom() returned on a player's running suspension. Audited on its own,
     * under the suspension, so ListAuditLog can hide it from the player, ORK Admin included.
     */
    public function cite(int $mundaneId, array $set, int $actorId): bool
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT * FROM ' . DB_PREFIX . "suspension WHERE mundane_id = $mundaneId AND ended_how = '' ORDER BY suspension_id DESC LIMIT 1");
        if (!$rs || !$rs->Next()) {
            return false;
        }
        $row   = (array) $rs->CurrentFieldSet();
        $id    = (int) $row['suspension_id'];
        $prior = array_map('strval', array_intersect_key($row, $set));
        if (array_diff_assoc($set, $prior) === []) {
            return true;
        }
        $this->db->Clear();
        foreach ($set as $name => $value) {
            $this->db->$name = $value;
        }
        $ok = $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'suspension SET ' . implode(', ', array_map(fn ($f) => "$f = :$f", array_keys($set))) . " WHERE suspension_id = $id");
        $this->db->Clear();
        if ($ok) {
            Ork3::$Lib->dangeraudit->audit('Suspension::Cite', ['by_whom_id' => $actorId, 'MundaneId' => $mundaneId], 'Suspension', $id, $prior, $set + ['mundane_id' => $mundaneId]);
        }

        return (bool) $ok;
    }

    /**
     * Before player $from is merged into $to and deleted: a suspension still running goes
     * with them, so a merge is no way out of one. $to's own suspension wins if both have one.
     */
    public function mergePlayer(int $from, int $to): bool
    {
        $m = DB_PREFIX . 'mundane';

        return $this->expire()
            && $this->run('UPDATE ' . DB_PREFIX . "suspension s JOIN $m t ON t.mundane_id = $to AND t.suspended = 1
                              SET s.ended_how = 'merged', s.ended_on = CURDATE()
                            WHERE s.mundane_id = $from AND s.ended_how = ''")
            && $this->run("UPDATE $m t JOIN $m f ON f.mundane_id = $from AND f.suspended = 1
                              SET t.suspended = 1, t.suspended_by_id = f.suspended_by_id, t.suspended_at = f.suspended_at,
                                  t.suspended_until = f.suspended_until, t.suspension = f.suspension, t.suspension_propagates = f.suspension_propagates
                            WHERE t.mundane_id = $to AND t.suspended = 0")
            && $this->run('UPDATE ' . DB_PREFIX . "suspension SET mundane_id = $to WHERE mundane_id = $from")
            && $this->run('UPDATE ' . DB_PREFIX . "suspension SET imposed_by_id = $to WHERE imposed_by_id = $from")
            && $this->run('UPDATE ' . DB_PREFIX . "suspension SET ended_by_id = $to WHERE ended_by_id = $from")
            && $this->run(DisciplinaryAuthority::mergeSql('suspension', $from, $to));
    }

    /** @return list<array<string, mixed>> newest first; callers decide who may see them */
    public function history(int $mundaneId): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT s.*, k.name AS kingdom, b.persona AS imposed_by, e.persona AS ended_by
               FROM ' . DB_PREFIX . 'suspension s
               LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = s.kingdom_id
               LEFT JOIN ' . DB_PREFIX . 'mundane b ON b.mundane_id = s.imposed_by_id
               LEFT JOIN ' . DB_PREFIX . "mundane e ON e.mundane_id = s.ended_by_id
              WHERE s.mundane_id = $mundaneId ORDER BY s.suspension_id DESC");
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = [
                'SuspensionId' => (int) $rs->suspension_id, 'Kingdom' => (string) $rs->kingdom, 'Reason' => (string) $rs->reason,
                'StartedOn' => (string) $rs->started_on, 'PlannedUntil' => (string) $rs->planned_until, 'ImposedBy' => (string) $rs->imposed_by,
                'Conduct' => CodeOfConduct::cited(['conduct_version' => $rs->conduct_version, 'conduct_items' => $rs->conduct_items, 'conduct_other' => $rs->conduct_other]),
                'Authority' => DisciplinaryAuthority::cited(['authority_bodies' => $rs->authority_bodies, 'authority_officers' => $rs->authority_officers, 'authority_other' => $rs->authority_other]),
                'EndedHow' => (string) $rs->ended_how, 'EndedOn' => (string) $rs->ended_on, 'EndedBy' => (string) $rs->ended_by,
            ];
        }

        return $out;
    }
}
