<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Map::GetParkPlayerCounts(), which weights the Atlas player density layer.
 */
final class AtlasPlayerCountsTest extends TestCase
{
    private ?PDO $pdo = null;

    private int $parkId = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->parkId = $this->insertPark('Active');
        $this->bust();
    }

    protected function tearDown(): void
    {
        if ($this->pdo === null) {
            return;
        }
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE note = 'ATLASTEST'");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "park WHERE abbreviation = 'ZQX' AND name LIKE 'Atlas Test %'");
        $this->bust();
    }

    public function testCountsDistinctInPersonPlayersFromTheLastYear(): void
    {
        $this->signIn($this->parkId, 900000001, '-10 days');
        $this->signIn($this->parkId, 900000001, '-3 days');   // same player, counted once
        $this->signIn($this->parkId, 900000002, '-3 days');
        $this->signIn($this->parkId, 900000003, '-3 days', online: 1);
        $this->signIn($this->parkId, 900000004, '-13 months');
        $this->signIn($this->parkId, 900000005, '-3 days', eventId: 999999999);
        $this->signIn($this->parkId, 0, '-3 days');           // guest without a record

        $this->assertSame(2, (new Map())->GetParkPlayerCounts()[$this->parkId] ?? null);
    }

    public function testRetiredParksAreLeftOut(): void
    {
        $retired = $this->insertPark('Retired');
        $this->signIn($retired, 900000001, '-3 days');

        $this->assertArrayNotHasKey($retired, (new Map())->GetParkPlayerCounts());
    }

    public function testStaysOffThePublicJsonGateway(): void
    {
        if (!class_exists('JsonServer')) {
            require_once ORK3_ROOT . '/system/lib/system/class.JsonServer.php';
        }
        $this->assertFalse(JsonServer::IsExposed('Map', 'GetParkPlayerCounts'));
    }

    private function bust(): void
    {
        Ork3::$Lib->ghettocache->bust('Map.GetParkPlayerCounts', 'all');
    }

    private function insertPark(string $active): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "park (kingdom_id, name, abbreviation, url, active, address, city, province, postal_code,
                google_geocode, latitude, longitude, location, map_url, description, directions)
             VALUES (1, ?, 'ZQX', '', ?, '', '', '', '', '', 0, 0, '', '', '', '')"
        )->execute(['Atlas Test ' . bin2hex(random_bytes(4)), $active]);

        return (int) $this->pdo->lastInsertId();
    }

    private function signIn(int $parkId, int $mundaneId, string $when, int $online = 0, int $eventId = 0): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "attendance
                (mundane_id, class_id, date, park_id, kingdom_id, event_id, event_calendardetail_id, credits, persona, flavor, note, online)
             VALUES (?, 1, ?, ?, 1, ?, 0, 1, '', '', 'ATLASTEST', ?)"
        )->execute([$mundaneId, date('Y-m-d', strtotime($when)), $parkId, $eventId, $online]);
    }
}
