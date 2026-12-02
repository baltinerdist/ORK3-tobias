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
