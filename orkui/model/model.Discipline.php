<?php

/** Thin pass-through to Ork3::$Lib->discipline, which decides who may read and write. */
class Model_Discipline extends Model
{
    public function access(int $viewer, int $mundaneId): array
    {
        return Ork3::$Lib->discipline->access($viewer, $mundaneId);
    }

    public function for_player(int $viewer, int $mundaneId): ?array
    {
        return Ork3::$Lib->discipline->forPlayer($viewer, $mundaneId);
    }

    public function for_place(int $viewer, int $kingdomId, int $parkId): ?array
    {
        return Ork3::$Lib->discipline->forPlace($viewer, $kingdomId, $parkId);
    }

    public function suspension_cites(int $viewer, int $mundaneId, ?array $sent = null): ?array
    {
        return Ork3::$Lib->discipline->suspensionCites($viewer, $mundaneId, $sent);
    }

    public function player_of(int $viewer, int $id): int
    {
        return Ork3::$Lib->discipline->playerOf($viewer, $id);
    }

    /** @param string $action one of create, entry, update, involve, remove */
    public function write(string $action, string $token, array $request): array
    {
        $viewer = (int) Ork3::$Lib->authorization->IsAuthorized($token);
        if ($viewer <= 0) {
            return BadToken();
        }
        $discipline = Ork3::$Lib->discipline;

        return match ($action) {
            'create'  => $discipline->create($viewer, $request),
            'entry'   => $discipline->addEntry($viewer, $request),
            'update'  => $discipline->update($viewer, $request),
            'involve' => $discipline->involve($viewer, $request),
            'remove'  => $discipline->remove($viewer, $request),
            default   => InvalidParameter('Invalid request.'),
        };
    }
}
