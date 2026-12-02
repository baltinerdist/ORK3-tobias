<?php

/**
 * Thin pass-through to the Regalia domain class
 * (system/lib/ork3/class.Regalia.php): Regalia Preferences, the measurement
 * and style profile makers draw on. The only way controllers reach it.
 *
 * No SQL and no business logic here; every method forwards unchanged. The
 * domain takes the acting user's id, which the controller reads from the
 * session.
 */
class Model_Regalia extends Model
{
    /** @return array<string, string> garment key => label, in catalog order */
    public function garments(): array
    {
        return RegaliaCatalog::GARMENTS;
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
