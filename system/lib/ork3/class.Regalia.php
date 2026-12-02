<?php

/**
 * Regalia: Regalia Preferences, the measurement and style profile a player
 * keeps for regalia makers. This class holds all of the feature's SQL; the
 * fields and length units are in RegaliaCatalog.
 *
 * save() is the only way a profile is written, and only its owner may call it.
 * It returns ['Status' => 0], or Status 1 for a bad request (with the offending
 * input in 'Field' when one value is at fault) and 3 for not authorized, with
 * the reason in 'Error'.
 *
 * A measurement is stored in centimetres and shown in the profile's unit.
 * Changing the unit rewrites no value. Text is stored as typed, so whoever
 * prints it escapes it.
 *
 * startup.php instantiates every class in this directory, so Ork3::$Lib->regalia
 * exists. What keeps these methods, which take a caller uid and not a token, off
 * the JSON gateway is the explicit class list in orkservice/Json/index.php, where
 * Regalia must never be added. Callers reach it through Model_Regalia.
 */
class Regalia
{
    /** The longest text value, in characters. */
    public const MAX_TEXT_CHARS = 500;

    private const DEFAULT_SILHOUETTE = 'straight';

    private const DEFAULT_UNIT = 'in';

    private const UNITS = ['in', 'cm'];

    /** An assignment that still grants: not ended and not expired. */
    private const OPEN = 'ended_at IS NULL AND expires_at > NOW()';

    /**
     * Save the owner's profile. Only the keys present are touched; a field sent
     * as '' is deleted. Lengths parse in 'Unit' when it is sent, else in the
     * stored unit. A value that matches the stored one is left alone, so its
     * "updated" date holds. One bad value and nothing is written.
     *
     * @param array{Silhouette?: string, Unit?: string, Fields?: array<string, string>} $input
     * @return array{Status: int, Error?: string, Field?: string}
     */
    public static function save(int $uid, int $playerId, array $input): array
    {
        if ($uid <= 0 || $uid !== $playerId) {
            return self::refuse(3, 'Only the player can change their regalia profile.');
        }

        return self::transaction($playerId, function () use ($playerId, $input): array {
            return self::asUtf8mb4(function () use ($playerId, $input): array {
                $profile = self::profileRow($playerId);
                $silhouette = $profile['silhouette'] ?? self::DEFAULT_SILHOUETTE;
                $unit = $profile['unit'] ?? self::DEFAULT_UNIT;

                if (array_key_exists('Silhouette', $input)) {
                    $silhouette = $input['Silhouette'];
                    if (!is_string($silhouette) || !isset(RegaliaCatalog::SILHOUETTES[$silhouette])) {
                        return self::invalid('Silhouette', 'Please choose a silhouette.');
                    }
                }
                if (array_key_exists('Unit', $input)) {
                    $unit = $input['Unit'];
                    if (!in_array($unit, self::UNITS, true)) {
                        return self::invalid('Unit', 'Please choose inches or centimetres.');
                    }
                }
                $fields = $input['Fields'] ?? [];
                if (!is_array($fields)) {
                    return self::invalid('Fields', 'Those values could not be read.');
                }

                // Check every value before the first write.
                $catalog = RegaliaCatalog::fields();
                $parsed = [];
                foreach ($fields as $key => $raw) {
                    $key = (string) $key;
                    if (!isset($catalog[$key])) {
                        return self::invalid($key, 'That is not a regalia field.');
                    }
                    $value = self::parse($catalog[$key], $raw, $unit);
                    if (isset($value['Error'])) {
                        return self::invalid($key, $value['Error']);
                    }
                    $parsed[$key] = $value;
                }

                if (array_key_exists('Silhouette', $input) || array_key_exists('Unit', $input)) {
                    self::writeProfile($playerId, $profile, $silhouette, $unit);
                }
                self::writeValues($playerId, $catalog, $parsed);

                return ['Status' => 0];
            });
        });
    }

    /**
     * A player's whole profile. UNFILTERED: it answers for any player and
     * checks nothing, so only the access gate in this class (and tests) may call
     * it. Never forward it from a model, page or endpoint.
     *
     * Values holds only the fields the player has filled in, in catalog order.
     * Value is in the profile's unit for a length, the choice key for a choice
     * and the text as typed otherwise; Cm is set for lengths only. A failed read
     * throws.
     *
     * @return array{Silhouette: string, Unit: string, Values: array<string, array{Value: string, Cm: ?string, UpdatedAt: string}>}
     */
    public static function load(int $playerId): array
    {
        return self::asUtf8mb4(function () use ($playerId): array {
            $profile = self::profileRow($playerId);
            $unit = $profile['unit'] ?? self::DEFAULT_UNIT;
            $rows = self::valueRows($playerId);

            $values = [];
            foreach (RegaliaCatalog::fields() as $key => $field) {
                if (!isset($rows[$key])) {
                    continue;
                }
                $isLength = $field['kind'] === 'length';
                $stored = $rows[$key][$isLength ? 'length_cm' : 'text_value'];
                if ($stored === null) {
                    continue;
                }
                $values[$key] = [
                    'Value' => $isLength ? RegaliaCatalog::fromCm((string) $stored, $unit) : (string) $stored,
                    'Cm' => $isLength ? (string) $stored : null,
                    'UpdatedAt' => (string) $rows[$key]['updated_at'],
                ];
            }

            return [
                'Silhouette' => $profile['silhouette'] ?? self::DEFAULT_SILHOUETTE,
                'Unit' => $unit,
                'Values' => $values,
            ];
        });
    }

    /**
     * What $viewer may see of $playerId's profile (spec §6), evaluated against
     * the player's current park and kingdom on every call. The first that
     * applies wins:
     *
     * - a Legend player: 'none' for everyone, the player included;
     * - the player: 'owner', the only level with CanEdit;
     * - an officer over the player (isOfficerFor): 'full';
     * - a regalia coordinator of the player's kingdom or its parent
     *   (isCoordinatorFor): 'full';
     * - a maker the player picked: 'full';
     * - a maker with an open assignment for the player: 'assigned', for the
     *   assigned garments only;
     * - otherwise 'none'.
     *
     * Coordinator, picked-maker and assignment rows count only while the viewer
     * is neither penalty-boxed nor suspended. Garments lists the garments whose
     * fields the viewer may read (every garment for 'owner' and 'full', the
     * union of open assignments for 'assigned'). CanAssign is for
     * officers and coordinators, never over their own profile. A failed read
     * throws; it never grants.
     *
     * @return array{Level: 'owner'|'full'|'assigned'|'none', Via: string, Garments: list<string>, CanEdit: bool, CanAssign: bool}
     */
    public static function access(int $viewer, int $playerId): array
    {
        $none = ['Level' => 'none', 'Via' => '', 'Garments' => [], 'CanEdit' => false, 'CanAssign' => false];
        if ($viewer <= 0 || $playerId <= 0) {
            return $none;
        }
        $player = self::mundaneRow($playerId);
        if ($player === null || (int) $player['is_legend'] !== 0) {
            return $none;
        }
        $all = array_keys(RegaliaCatalog::GARMENTS);
        if ($viewer === $playerId) {
            return ['Level' => 'owner', 'Via' => 'owner', 'Garments' => $all, 'CanEdit' => true, 'CanAssign' => false];
        }
        if (self::officerOver($viewer, $player)) {
            return ['Level' => 'full', 'Via' => 'officer', 'Garments' => $all, 'CanEdit' => false, 'CanAssign' => true];
        }
        $viewerRow = self::mundaneRow($viewer);
        if (!self::inGoodStanding($viewerRow)) {
            return $none;
        }
        if (self::coordinatorOver($viewer, $player)) {
            return ['Level' => 'full', 'Via' => 'coordinator', 'Garments' => $all, 'CanEdit' => false, 'CanAssign' => true];
        }
        if (self::rows('SELECT 1 FROM ' . DB_PREFIX . "regalia_maker WHERE mundane_id = {$playerId} AND maker_id = {$viewer}")) {
            return ['Level' => 'full', 'Via' => 'maker', 'Garments' => $all, 'CanEdit' => false, 'CanAssign' => false];
        }
        $open = array_column(self::rows(
            'SELECT DISTINCT garment FROM ' . DB_PREFIX . "regalia_assignment
             WHERE mundane_id = {$playerId} AND maker_id = {$viewer} AND " . self::OPEN
        ), 'garment');
        $garments = array_values(array_intersect($all, $open));
        if ($garments) {
            return ['Level' => 'assigned', 'Via' => 'assignment', 'Garments' => $garments, 'CanEdit' => false, 'CanAssign' => false];
        }

        return $none;
    }

    /**
     * The profile as $viewer may see it. THE ONLY READ PATH any page or
     * endpoint may use: it asks access() and returns only the permitted
     * fields. Status 3 when the viewer may see nothing.
     *
     * @return array{Status: int, Error?: string, Access?: array, Player?: array{MundaneId: int, Persona: string}, Silhouette?: string, Unit?: string, Values?: array<string, array{Value: string, Cm: ?string, UpdatedAt: string}>}
     */
    public static function view(int $viewer, int $playerId): array
    {
        $access = self::access($viewer, $playerId);
        if ($access['Level'] === 'none') {
            return self::refuse(3, 'You do not have access to this regalia profile.');
        }
        $player = self::mundaneRow($playerId);
        if ($player === null) {
            return self::refuse(3, 'You do not have access to this regalia profile.');
        }
        $profile = self::load($playerId);
        $values = $profile['Values'];
        if ($access['Level'] === 'assigned') {
            $values = array_intersect_key($values, array_flip(RegaliaCatalog::keysFor($access['Garments'])));
        }

        return [
            'Status' => 0,
            'Access' => $access,
            'Player' => ['MundaneId' => $playerId, 'Persona' => (string) $player['persona']],
            'Silhouette' => $profile['Silhouette'],
            'Unit' => $profile['Unit'],
            'Values' => $values,
        ];
    }

    /**
     * Does $uid hold EDIT over the player's current park (which HasAuthority
     * walks up to its kingdom, a principality's parent and ORK admins), or over
     * the player's kingdom when the player has no park? Authority only: Legend
     * status is access()'s concern.
     */
    public static function isOfficerFor(int $uid, int $playerId): bool
    {
        if ($uid <= 0 || $playerId <= 0) {
            return false;
        }
        $player = self::mundaneRow($playerId);

        return $player !== null && self::officerOver($uid, $player);
    }

    /**
     * Is $uid, in good standing, a regalia coordinator of the player's current
     * kingdom or of that kingdom's parent, and still a player of the kingdom
     * they coordinate (or of one of its principalities)? A principality's own
     * coordinators cover only the principality.
     */
    public static function isCoordinatorFor(int $uid, int $playerId): bool
    {
        if ($uid <= 0 || $playerId <= 0) {
            return false;
        }
        $player = self::mundaneRow($playerId);

        return $player !== null && self::inGoodStanding(self::mundaneRow($uid)) && self::coordinatorOver($uid, $player);
    }

    /**
     * Let $makerId read the owner's whole profile. Only the owner calls this.
     * Status 1 for themself, a Legend or an unknown player; adding a maker
     * already picked changes nothing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function addMaker(int $uid, int $makerId): array
    {
        $owner = $uid > 0 ? self::mundaneRow($uid) : null;
        if ($owner === null || (int) $owner['is_legend'] !== 0) {
            return self::refuse(3, 'Only the player can choose their regalia makers.');
        }
        if ($makerId === $uid) {
            return self::refuse(1, 'You can already see your own profile.');
        }
        $maker = $makerId > 0 ? self::mundaneRow($makerId) : null;
        if ($maker === null || (int) $maker['is_legend'] !== 0) {
            return self::refuse(1, 'That player cannot be added as a maker.');
        }
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_maker (mundane_id, maker_id, created_at)
             VALUES ({$uid}, {$makerId}, NOW())
             ON DUPLICATE KEY UPDATE maker_id = maker_id"
        );

        return ['Status' => 0];
    }

    /**
     * Take a maker off the owner's list. Removing one not on it changes nothing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function removeMaker(int $uid, int $makerId): array
    {
        if ($uid <= 0) {
            return self::refuse(3, 'Only the player can choose their regalia makers.');
        }
        self::write('DELETE FROM ' . DB_PREFIX . "regalia_maker WHERE mundane_id = {$uid} AND maker_id = " . $makerId);

        return ['Status' => 0];
    }

    /**
     * The makers $uid picked. Callers pass the session's own uid.
     *
     * @return list<array{MundaneId: int, Persona: string}>
     */
    public static function makers(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }

        return self::people(
            'SELECT m.mundane_id, m.persona FROM ' . DB_PREFIX . 'regalia_maker r
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = r.maker_id
             WHERE r.mundane_id = {$uid} ORDER BY m.persona, m.mundane_id"
        );
    }

    /** May $uid appoint and remove this kingdom's regalia coordinators? */
    public static function canManageCoordinators(int $uid, int $kingdomId): bool
    {
        return $uid > 0 && $kingdomId > 0
            && (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $kingdomId, AUTH_EDIT);
    }

    /**
     * Appoint a regalia coordinator for $kingdomId. The appointee must be a
     * player of that kingdom or of one of its principalities, and not a Legend
     * (Status 1). Appointing one already appointed changes nothing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function addCoordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        if (!self::canManageCoordinators($uid, $kingdomId)) {
            return self::refuse(3, "Only the kingdom's officers can appoint regalia coordinators.");
        }
        $appointee = $mundaneId > 0 ? self::mundaneRow($mundaneId) : null;
        if ($appointee === null || (int) $appointee['is_legend'] !== 0) {
            return self::refuse(1, 'That player cannot be appointed.');
        }
        $home = (int) $appointee['kingdom_id'];
        $inKingdom = $home === $kingdomId || ($home > 0 && self::rows(
            'SELECT 1 FROM ' . DB_PREFIX . "kingdom WHERE kingdom_id = {$home} AND parent_kingdom_id = {$kingdomId}"
        ));
        if (!$inKingdom) {
            return self::refuse(1, 'A regalia coordinator must be a player of this kingdom or one of its principalities.');
        }
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_coordinator (kingdom_id, mundane_id, appointed_by, created_at)
             VALUES ({$kingdomId}, {$mundaneId}, {$uid}, NOW())
             ON DUPLICATE KEY UPDATE mundane_id = mundane_id"
        );

        return ['Status' => 0];
    }

    /**
     * Remove a regalia coordinator. Removing one not appointed changes nothing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function removeCoordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        if (!self::canManageCoordinators($uid, $kingdomId)) {
            return self::refuse(3, "Only the kingdom's officers can remove regalia coordinators.");
        }
        self::write('DELETE FROM ' . DB_PREFIX . "regalia_coordinator WHERE kingdom_id = {$kingdomId} AND mundane_id = " . $mundaneId);

        return ['Status' => 0];
    }

    /**
     * A kingdom's own regalia coordinators (not its principalities').
     *
     * @return list<array{MundaneId: int, Persona: string}>
     */
    public static function coordinators(int $kingdomId): array
    {
        if ($kingdomId <= 0) {
            return [];
        }

        return self::people(
            'SELECT m.mundane_id, m.persona FROM ' . DB_PREFIX . 'regalia_coordinator c
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = c.mundane_id
             WHERE c.kingdom_id = {$kingdomId} ORDER BY m.persona, m.mundane_id"
        );
    }

    /**
     * Assign $makerId to make one garment for $playerId (spec §7). Only an
     * officer or coordinator over the recipient (access() CanAssign) may, so
     * never the recipient. Status 1 for an unknown garment, the recipient as
     * their own maker, or a Legend or unknown maker. An open assignment for the
     * same player, maker and garment is returned as it is, not extended.
     * Otherwise it expires six months from now and the maker, and only the
     * maker, is notified.
     *
     * @return array{Status: int, Error?: string, AssignmentId?: int}
     */
    public static function assign(int $uid, int $playerId, int $makerId, string $garment, int $courtAwardId = 0): array
    {
        if (!self::access($uid, $playerId)['CanAssign']) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can assign a maker.');
        }
        if (!isset(RegaliaCatalog::GARMENTS[$garment])) {
            return self::refuse(1, 'Please choose a garment.');
        }
        $maker = $makerId > 0 && $makerId !== $playerId ? self::mundaneRow($makerId) : null;
        if ($maker === null || (int) $maker['is_legend'] !== 0) {
            return self::refuse(1, 'That player cannot be assigned as the maker.');
        }
        $courtAwardId = max(0, $courtAwardId);
        $quoted = self::quote($garment);
        $openId = static fn (): int => (int) (self::rows(
            'SELECT MAX(assignment_id) AS id FROM ' . DB_PREFIX . "regalia_assignment
             WHERE mundane_id = {$playerId} AND maker_id = {$makerId} AND garment = {$quoted} AND " . self::OPEN
        )[0]['id'] ?? 0);

        $created = false;
        $result = self::transaction($playerId, function () use ($uid, $playerId, $makerId, $quoted, $courtAwardId, $openId, &$created): array {
            $id = $openId();
            if ($id > 0) {
                return ['Status' => 0, 'AssignmentId' => $id];
            }
            self::write(
                'INSERT INTO ' . DB_PREFIX . "regalia_assignment
                 (mundane_id, maker_id, garment, court_award_id, created_by, created_at, expires_at)
                 VALUES ({$playerId}, {$makerId}, {$quoted}, {$courtAwardId}, {$uid}, NOW(), NOW() + INTERVAL 6 MONTH)"
            );
            // Read back by value: lastInsertId() is not trusted here.
            $id = $openId();
            if ($id <= 0) {
                throw new RuntimeException('assignment not stored');
            }
            $created = true;

            return ['Status' => 0, 'AssignmentId' => $id];
        });

        if ($created) {
            $persona = (string) (self::mundaneRow($playerId)['persona'] ?? '');
            Ork3::$Lib->notification->Add(
                $makerId,
                'regalia_assigned',
                'You have been assigned to make a ' . RegaliaCatalog::GARMENTS[$garment] . ' for ' . $persona . '.',
                (defined('UIR') ? UIR : '') . 'Regalia/work'
            );
        }

        return $result;
    }

    /**
     * Give a not-ended assignment, expired or not, six more months from now.
     * Only an officer or coordinator over the recipient; the maker cannot.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function renew(int $uid, int $assignmentId): array
    {
        $row = self::managedAssignment($uid, $assignmentId);
        if ($row === null) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can renew this.');
        }
        if ($row['ended_at'] !== null) {
            return self::refuse(1, 'That assignment has already ended.');
        }
        self::write(
            'UPDATE ' . DB_PREFIX . "regalia_assignment SET expires_at = NOW() + INTERVAL 6 MONTH
             WHERE assignment_id = {$assignmentId} AND ended_at IS NULL"
        );

        return ['Status' => 0];
    }

    /**
     * End a not-ended assignment, expired or not, as 'removed'. Only an officer
     * or coordinator over the recipient.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function remove(int $uid, int $assignmentId): array
    {
        $row = self::managedAssignment($uid, $assignmentId);
        if ($row === null) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can remove this.');
        }

        return self::endAssignment($row, $uid, 'removed');
    }

    /**
     * The maker says the piece is finished: end the assignment as 'done'. Only
     * the assigned maker may.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function markDone(int $uid, int $assignmentId): array
    {
        $row = $uid > 0 && $assignmentId > 0 ? self::assignmentRow($assignmentId) : null;
        if ($row === null || (int) $row['maker_id'] !== $uid) {
            return self::refuse(3, 'Only the assigned maker can mark this done.');
        }

        return self::endAssignment($row, $uid, 'done');
    }

    /**
     * The player's not-ended assignments, expired ones included and flagged,
     * for an officer or coordinator over the player. Empty for anyone else,
     * the player above all: the recipient never sees their assignments.
     *
     * @return list<array{AssignmentId: int, MakerId: int, MakerPersona: string, Garment: string, ExpiresAt: string, Expired: bool}>
     */
    public static function listForPlayer(int $uid, int $playerId): array
    {
        if (!self::access($uid, $playerId)['CanAssign']) {
            return [];
        }
        $rows = self::rows(
            'SELECT a.assignment_id, a.maker_id, m.persona, a.garment, a.expires_at, a.expires_at <= NOW() AS expired
             FROM ' . DB_PREFIX . 'regalia_assignment a
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = a.maker_id
             WHERE a.mundane_id = {$playerId} AND a.ended_at IS NULL AND m.is_legend = 0
             ORDER BY a.expires_at, a.assignment_id"
        );

        return array_map(static fn (array $row): array => [
            'AssignmentId' => (int) $row['assignment_id'],
            'MakerId' => (int) $row['maker_id'],
            'MakerPersona' => (string) $row['persona'],
            'Garment' => (string) $row['garment'],
            'ExpiresAt' => (string) $row['expires_at'],
            'Expired' => (int) $row['expired'] === 1,
        ], $rows);
    }

    /**
     * A maker's work list: open assignments and the players who picked them,
     * Legends left out. Empty for a penalty-boxed or suspended maker.
     *
     * @return array{Assigned: list<array{AssignmentId: int, MundaneId: int, Persona: string, Garment: string, ExpiresAt: string}>, PickedBy: list<array{MundaneId: int, Persona: string}>}
     */
    public static function workFor(int $uid): array
    {
        $empty = ['Assigned' => [], 'PickedBy' => []];
        $me = $uid > 0 ? self::mundaneRow($uid) : null;
        if (!self::inGoodStanding($me) || (int) $me['is_legend'] !== 0) {
            return $empty;
        }
        $rows = self::rows(
            'SELECT a.assignment_id, a.mundane_id, m.persona, a.garment, a.expires_at
             FROM ' . DB_PREFIX . 'regalia_assignment a
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = a.mundane_id
             WHERE a.maker_id = {$uid} AND a.ended_at IS NULL AND a.expires_at > NOW() AND m.is_legend = 0
             ORDER BY m.persona, a.assignment_id"
        );

        return [
            'Assigned' => array_map(static fn (array $row): array => [
                'AssignmentId' => (int) $row['assignment_id'],
                'MundaneId' => (int) $row['mundane_id'],
                'Persona' => (string) $row['persona'],
                'Garment' => (string) $row['garment'],
                'ExpiresAt' => (string) $row['expires_at'],
            ], $rows),
            'PickedBy' => self::people(
                'SELECT m.mundane_id, m.persona FROM ' . DB_PREFIX . 'regalia_maker r
                 JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = r.mundane_id
                 WHERE r.maker_id = {$uid} AND m.is_legend = 0 ORDER BY m.persona, m.mundane_id"
            ),
        ];
    }

    /** @return array<string, mixed>|null an assignment row, ended or not */
    private static function assignmentRow(int $assignmentId): ?array
    {
        return self::rows(
            'SELECT assignment_id, mundane_id, maker_id, garment, court_award_id, ended_at FROM '
            . DB_PREFIX . 'regalia_assignment WHERE assignment_id = ' . $assignmentId
        )[0] ?? null;
    }

    /**
     * The assignment, when $uid may renew or remove it (CanAssign over its
     * recipient); null otherwise, including when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    private static function managedAssignment(int $uid, int $assignmentId): ?array
    {
        $row = $uid > 0 && $assignmentId > 0 ? self::assignmentRow($assignmentId) : null;

        return $row !== null && self::access($uid, (int) $row['mundane_id'])['CanAssign'] ? $row : null;
    }

    /**
     * End a not-ended assignment, keeping who and why. Status 1 if it had
     * already ended.
     *
     * @param array<string, mixed> $row an assignmentRow()
     * @return array{Status: int, Error?: string}
     */
    private static function endAssignment(array $row, int $uid, string $reason): array
    {
        if ($row['ended_at'] !== null) {
            return self::refuse(1, 'That assignment has already ended.');
        }
        self::write(
            'UPDATE ' . DB_PREFIX . "regalia_assignment
             SET ended_at = NOW(), ended_by = {$uid}, end_reason = " . self::quote($reason) . '
             WHERE assignment_id = ' . (int) $row['assignment_id'] . ' AND ended_at IS NULL'
        );

        return ['Status' => 0];
    }

    /** @param array<string, mixed> $player a mundaneRow() */
    private static function officerOver(int $uid, array $player): bool
    {
        $auth = Ork3::$Lib->authorization;
        $parkId = (int) $player['park_id'];
        $kingdomId = (int) $player['kingdom_id'];
        if ($parkId > 0) {
            return (bool) $auth->HasAuthority($uid, AUTH_PARK, $parkId, AUTH_EDIT);
        }

        return $kingdomId > 0 && (bool) $auth->HasAuthority($uid, AUTH_KINGDOM, $kingdomId, AUTH_EDIT);
    }

    /**
     * A coordinator row for the player's kingdom or its parent, held by a
     * coordinator who is still a player of the row's kingdom or of one of its
     * principalities. A coordinator who moves away keeps the row but it grants
     * nothing until they return. Standing is the caller's check.
     *
     * @param array<string, mixed> $player a mundaneRow()
     */
    private static function coordinatorOver(int $uid, array $player): bool
    {
        $kingdomId = (int) $player['kingdom_id'];
        if ($kingdomId <= 0) {
            return false;
        }

        return (bool) self::rows(
            'SELECT 1 FROM ' . DB_PREFIX . 'regalia_coordinator c
             JOIN ' . DB_PREFIX . 'mundane cm ON cm.mundane_id = c.mundane_id
             LEFT JOIN ' . DB_PREFIX . "kingdom ck ON ck.kingdom_id = cm.kingdom_id
             WHERE c.mundane_id = {$uid}
               AND (c.kingdom_id = {$kingdomId}
                    OR c.kingdom_id = (SELECT k.parent_kingdom_id FROM " . DB_PREFIX . "kingdom k
                                       WHERE k.kingdom_id = {$kingdomId} AND k.parent_kingdom_id > 0))
               AND (cm.kingdom_id = c.kingdom_id OR ck.parent_kingdom_id = c.kingdom_id)
             LIMIT 1"
        );
    }

    /** @param array<string, mixed>|null $row a mundaneRow() */
    private static function inGoodStanding(?array $row): bool
    {
        return $row !== null && (int) $row['penalty_box'] === 0 && (int) $row['suspended'] === 0;
    }

    /** @return array<string, mixed>|null the player's current home and standing */
    private static function mundaneRow(int $mundaneId): ?array
    {
        return self::rows(
            'SELECT mundane_id, persona, park_id, kingdom_id, is_legend, penalty_box, suspended FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId
        )[0] ?? null;
    }

    /** @return list<array{MundaneId: int, Persona: string}> */
    private static function people(string $sql): array
    {
        return array_map(
            static fn (array $row): array => ['MundaneId' => (int) $row['mundane_id'], 'Persona' => (string) $row['persona']],
            self::rows($sql)
        );
    }

    /**
     * One typed value as the columns it stores. 'delete' for a blank; 'Error'
     * for a value the field can't take.
     *
     * @param array<string, mixed> $field a RegaliaCatalog field
     * @return array{delete?: true, length_cm?: ?string, text_value?: ?string, Error?: string}
     */
    private static function parse(array $field, mixed $raw, string $unit): array
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return ['Error' => $field['label'] . ': that value could not be read.'];
        }
        // A browser posts a line break as two characters and counts it as one.
        $raw = trim(str_replace("\r\n", "\n", $raw));
        if ($raw === '') {
            return ['delete' => true];
        }
        if ($field['kind'] === 'length') {
            $cm = RegaliaCatalog::toCm($raw, $unit);
            if ($cm === null) {
                $places = $unit === 'in' ? 'three' : 'two';
                return ['Error' => $field['label'] . ": enter a number above zero and below 1000, with up to {$places} decimal places."];
            }
            return ['length_cm' => $cm, 'text_value' => null];
        }
        if ($field['kind'] === 'choice') {
            if (!isset($field['choices'][$raw])) {
                return ['Error' => $field['label'] . ': please pick one of the choices.'];
            }
        } elseif (mb_strlen($raw, 'UTF-8') > self::MAX_TEXT_CHARS) {
            return ['Error' => $field['label'] . ': at most ' . self::MAX_TEXT_CHARS . ' characters.'];
        }

        return ['length_cm' => null, 'text_value' => $raw];
    }

    /**
     * Write the profile row if it is new or differs.
     *
     * @param array<string, mixed>|null $stored the row as it is now
     */
    private static function writeProfile(int $playerId, ?array $stored, string $silhouette, string $unit): void
    {
        if ($stored !== null && $stored['silhouette'] === $silhouette && $stored['unit'] === $unit) {
            return;
        }
        $silhouette = self::quote($silhouette);
        $unit = self::quote($unit);
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_profile (mundane_id, silhouette, unit, updated_at)
             VALUES ({$playerId}, {$silhouette}, {$unit}, NOW())
             ON DUPLICATE KEY UPDATE silhouette = {$silhouette}, unit = {$unit}, updated_at = NOW()"
        );
    }

    /**
     * Apply parsed values, skipping any that match what is stored.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, array<string, mixed>> $parsed field key => parse() result
     */
    private static function writeValues(int $playerId, array $catalog, array $parsed): void
    {
        $rows = self::valueRows($playerId);
        foreach ($parsed as $key => $value) {
            $stored = $rows[$key] ?? null;
            $where = "mundane_id = {$playerId} AND field_key = " . self::quote($key);
            if (isset($value['delete'])) {
                if ($stored !== null) {
                    self::write('DELETE FROM ' . DB_PREFIX . "regalia_value WHERE {$where}");
                }
                continue;
            }
            $column = $catalog[$key]['kind'] === 'length' ? 'length_cm' : 'text_value';
            if ($stored !== null && $stored[$column] !== null && (string) $stored[$column] === $value[$column]) {
                continue;
            }
            $cm = $value['length_cm'] === null ? 'NULL' : self::quote($value['length_cm']);
            $text = $value['text_value'] === null ? 'NULL' : self::quote($value['text_value']);
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'regalia_value (mundane_id, field_key, length_cm, text_value, updated_at)
                 VALUES (' . $playerId . ', ' . self::quote($key) . ", {$cm}, {$text}, NOW())
                 ON DUPLICATE KEY UPDATE length_cm = {$cm}, text_value = {$text}, updated_at = NOW()"
            );
        }
    }

    /** @return array<string, mixed>|null */
    private static function profileRow(int $playerId): ?array
    {
        return self::rows('SELECT silhouette, unit FROM ' . DB_PREFIX . 'regalia_profile WHERE mundane_id = ' . $playerId)[0] ?? null;
    }

    /** @return array<string, array<string, mixed>> stored rows by field key */
    private static function valueRows(int $playerId): array
    {
        $rows = self::rows(
            'SELECT field_key, length_cm, text_value, updated_at FROM ' . DB_PREFIX . 'regalia_value WHERE mundane_id = ' . $playerId
        );

        return array_column($rows, null, 'field_key');
    }

    /**
     * Run $work with the connection speaking utf8mb4, then put the charset back
     * exactly as it was, even when $work throws. The app's connection is `utf8`
     * (three bytes a character), which turns an emoji into question marks; the
     * regalia tables are utf8mb4. As in Legend::asUtf8mb4().
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function asUtf8mb4(callable $work)
    {
        global $DB;
        $prior = (string) (self::rows('SELECT @@character_set_client AS cs')[0]['cs'] ?? '');
        if (!preg_match('/^[a-z0-9_]+$/', $prior)) {
            throw new RuntimeException('unknown connection charset');
        }
        $prior = $prior === 'utf8mb3' ? 'utf8' : $prior;
        self::write("SET NAMES 'utf8mb4'");
        try {
            return $work();
        } finally {
            $DB->Clear();
            $DB->Execute("SET NAMES '{$prior}'");
            $DB->Clear();
        }
    }

    /**
     * Run $work in a transaction holding the player's row, so two saves of one
     * profile take turns. Anything but Status 0 rolls back, and so does a
     * failure anywhere.
     *
     * @param callable(): array $work
     */
    private static function transaction(int $playerId, callable $work): array
    {
        global $DB;
        $DB->BeginTrans();
        try {
            $player = self::rows('SELECT 1 FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $playerId . ' FOR UPDATE');
            $result = $player ? $work() : self::refuse(1, 'Player not found.');
            if ($result['Status'] !== 0) {
                $DB->RollbackTrans();
                return $result;
            }
            if (!$DB->CommitTrans()) {
                throw new RuntimeException('commit failed');
            }
        } catch (Throwable $e) {
            $DB->RollbackTrans();
            // The message can carry what the player typed, so only the player is logged.
            error_log('Regalia: rolled back for player ' . $playerId . ' (' . get_class($e) . ')');
            return self::refuse(1, 'That could not be saved, so nothing was changed. Please try again.');
        }
        return $result;
    }

    /**
     * A SELECT as rows. A failed read throws rather than reading as empty.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(string $sql): array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet($sql);
        if (!$rs || !in_array($rs->__ERROR[0][1], ['00000', null], true)) {
            throw new RuntimeException('read failed: ' . $sql);
        }
        $rows = [];
        while ($rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /** Run a write, throwing if it fails. Execute() would swallow the failure. */
    private static function write(string $sql): void
    {
        global $DB;
        $DB->Clear();
        if (!$DB->ExecuteChecked($sql)) {
            throw new RuntimeException('write failed: ' . $sql);
        }
    }

    /** A string as a quoted SQL literal. */
    private static function quote(string $value): string
    {
        return "'" . str_replace(["'", '\\'], ["''", '\\\\'], $value) . "'";
    }

    /** @return array{Status: int, Error: string} */
    private static function refuse(int $status, string $error): array
    {
        return ['Status' => $status, 'Error' => $error];
    }

    /** @return array{Status: int, Error: string, Field: string} */
    private static function invalid(string $field, string $error): array
    {
        return self::refuse(1, $error) + ['Field' => $field];
    }
}
