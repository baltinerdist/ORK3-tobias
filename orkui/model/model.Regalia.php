<?php

/**
 * Thin pass-through to the Regalia domain class
 * (system/lib/ork3/class.Regalia.php): Regalia Preferences, the measurement
 * and style profile makers draw on. The only way controllers reach it.
 *
 * No SQL and no business logic here; every method forwards unchanged. The
 * domain takes the acting user's id, which the controller reads from the
 * session, and checks permission itself.
 *
 * Deliberately not forwarded: load(), which is unfiltered (view() is the only
 * read path), and the merge, Legend and court-line hooks, which check no
 * permission and are called from inside the domain.
 *
 * access() and everything that asks it (view, can_open, assign, renew, remove,
 * list_for_player) may write, so never call these inside a read snapshot.
 */
class Model_Regalia extends Model
{
    /**
     * The base constructor also leaves an APIModel of the domain in
     * $this->Regalia, which forwards any name just as __call would. Drop it, so
     * the declared methods below stay the only way in.
     */
    public function __construct()
    {
        parent::__construct();
        unset($this->Regalia);
    }

    /**
     * The base Model forwards any undeclared name straight to the domain, which
     * would expose load() (unfiltered) and the merge, Legend and court hooks.
     * Only the methods declared here may be called.
     *
     * @param array<int, mixed> $args
     * @throws BadMethodCallException always
     */
    public function __call($method, $args)
    {
        throw new BadMethodCallException('Model_Regalia has no method ' . $method . '.');
    }

    /** @return array<string, string> garment key => label, in catalog order */
    public function garments(): array
    {
        return RegaliaCatalog::GARMENTS;
    }

    /** @return array<string, string> silhouette key => label */
    public function silhouettes(): array
    {
        return RegaliaCatalog::SILHOUETTES;
    }

    /** @return array<string, array<string, mixed>> the field catalog, in display order */
    public function fields(): array
    {
        return RegaliaCatalog::fields();
    }

    public function max_text_chars(): int
    {
        return Regalia::MAX_TEXT_CHARS;
    }

    /** @param array<string, mixed> $input Silhouette, Unit and Fields, each optional */
    public function save(int $uid, int $playerId, array $input): array
    {
        return Regalia::save($uid, $playerId, $input);
    }

    public function access(int $viewer, int $playerId): array
    {
        return Regalia::access($viewer, $playerId);
    }

    public function view(int $viewer, int $playerId): array
    {
        return Regalia::view($viewer, $playerId);
    }

    public function can_open(int $uid, int $playerId): bool
    {
        return Regalia::canOpen($uid, $playerId);
    }

    public function is_officer_for(int $uid, int $playerId): bool
    {
        return Regalia::isOfficerFor($uid, $playerId);
    }

    public function is_coordinator_for(int $uid, int $playerId): bool
    {
        return Regalia::isCoordinatorFor($uid, $playerId);
    }

    public function add_maker(int $uid, int $makerId): array
    {
        return Regalia::addMaker($uid, $makerId);
    }

    public function remove_maker(int $uid, int $makerId): array
    {
        return Regalia::removeMaker($uid, $makerId);
    }

    /** @return list<array{MundaneId: int, Persona: string}> */
    public function makers(int $uid): array
    {
        return Regalia::makers($uid);
    }

    public function can_manage_coordinators(int $uid, int $kingdomId): bool
    {
        return Regalia::canManageCoordinators($uid, $kingdomId);
    }

    public function add_coordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        return Regalia::addCoordinator($uid, $kingdomId, $mundaneId);
    }

    public function remove_coordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        return Regalia::removeCoordinator($uid, $kingdomId, $mundaneId);
    }

    /**
     * Personas of a kingdom's coordinators: show them only to someone who
     * can_manage_coordinators() for that kingdom.
     *
     * @return list<array{MundaneId: int, Persona: string, Active: bool, Inactive: string}>
     */
    public function coordinators(int $kingdomId): array
    {
        return Regalia::coordinators($kingdomId);
    }

    public function assign(int $uid, int $playerId, int $makerId, string $garment, int $courtAwardId = 0): array
    {
        return Regalia::assign($uid, $playerId, $makerId, $garment, $courtAwardId);
    }

    public function renew(int $uid, int $assignmentId): array
    {
        return Regalia::renew($uid, $assignmentId);
    }

    public function remove(int $uid, int $assignmentId): array
    {
        return Regalia::remove($uid, $assignmentId);
    }

    public function mark_done(int $uid, int $assignmentId): array
    {
        return Regalia::markDone($uid, $assignmentId);
    }

    /** @return list<array<string, mixed>> */
    public function list_for_player(int $uid, int $playerId): array
    {
        return Regalia::listForPlayer($uid, $playerId);
    }

    /** @return array{Assigned: list<array<string, mixed>>, PickedBy: list<array<string, mixed>>} */
    public function work_for(int $uid): array
    {
        return Regalia::workFor($uid);
    }

    /** @return list<string> */
    public function suggest_garments(string $awardName, bool $isTitle = true): array
    {
        return Regalia::suggestGarments($awardName, $isTitle);
    }

    /**
     * @param list<int> $courtAwardIds
     * @return array<int, list<string>>
     */
    public function court_pieces(array $courtAwardIds): array
    {
        return Regalia::courtPieces($courtAwardIds);
    }

    /**
     * Measurement access per ticked piece, for lines the viewer may see the
     * pieces of; never the viewer's own lines.
     *
     * @param list<int> $courtAwardIds
     * @return array<int, array<string, string>>
     */
    public function court_piece_access(int $viewer, array $courtAwardIds): array
    {
        return Regalia::courtPieceAccess($viewer, $courtAwardIds);
    }

    /** @return array{MakerId: int, RecipientId: int, Garments: list<string>} */
    public function court_state(int $courtAwardId): array
    {
        return Regalia::courtState($courtAwardId);
    }

    /**
     * @param list<string>|null $garments null when the client did not send them
     * @return array{Status: int, Access?: string, Error?: string}
     */
    public function apply_court_save(int $uid, int $courtAwardId, int $previousMakerId, ?array $garments): array
    {
        return Regalia::applyCourtSave($uid, $courtAwardId, $previousMakerId, $garments);
    }
}
