<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * DriveTime: which parks get measured, how replies are stored, and how the
 * refresh behaves when openrouteservice refuses. No test makes a real request.
 */
final class DriveTimeTest extends TestCase
{
    private const IDS = [990000001, 990000002, 990000003];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->wipe();
    }

    protected function tearDown(): void
    {
        if (ork3_test_db_available()) {
            $this->wipe();
        }
    }

    public function testMeasuresStoresAndThenHasNothingToDo(): void
    {
        $service = $this->service([$this->reply(3)]);

        $this->assertSame(['due' => 3, 'measured' => 3, 'unroutable' => 0], $service->refresh_due_parks());
        $this->assertCount(3, $service->areas());
        // GeoJSON is [lng, lat]; stored rings are [lat, lng].
        $this->assertSame([30.0, -100.0], array_map('floatval', $service->areas()[self::IDS[0]][0][0]));

        $this->assertSame(0, $service->refresh_due_parks()['due']);
        $this->assertTrue($service->has_areas());
        $this->assertCount(3, (array) json_decode($service->areas_json()));
        $this->assertCount(1, $service->requests);
        $this->assertSame([DriveTime::limit_seconds()], $service->requests[0]['range']);
        $this->assertLessThanOrEqual(3600, DriveTime::limit_seconds(), 'openrouteservice refuses more');
        $this->assertSame([-100.0, 30.0], $service->requests[0]['locations'][0]);
    }

    public function testAnUnroutablePinDoesNotSinkItsBatch(): void
    {
        $fail = [500, '{"error":{"code":3099,"message":"Unable to build an isochrone map."}}'];
        $service = $this->service([$fail, $this->reply(1), $fail, $this->reply(1)]);

        $this->assertSame(['due' => 3, 'measured' => 2, 'unroutable' => 1], $service->refresh_due_parks());
        $this->assertSame([self::IDS[0], self::IDS[2]], array_keys($service->areas()));
        $this->assertSame(0, $service->refresh_due_parks()['due'], 'the unroutable park waits before a retry');
    }

    public function testStopsAtTheRateLimitWithoutMarkingParks(): void
    {
        $service = $this->service([[429, '{"error":"Rate Limit Exceeded"}']]);

        $this->assertSame(['due' => 3, 'measured' => 0, 'unroutable' => 0], $service->refresh_due_parks());
        $this->assertStringContainsString('429', $service->last_error);
        $this->assertCount(1, $service->requests);
    }

    public function testAMovedParkIsHiddenUntilMeasuredAgain(): void
    {
        $service = $this->service([$this->reply(3)]);
        $service->refresh_due_parks();
        $service->parks[self::IDS[0]]['lat'] += 1;

        $this->assertArrayNotHasKey(self::IDS[0], $service->areas());
        $this->assertCount(2, $service->areas());
    }

    public function testDueDates(): void
    {
        $park = ['lat' => 30.0, 'lng' => -100.0];
        $row = static fn (?string $rings, int $days): array => $park + [
            'seconds' => DriveTime::limit_seconds(), 'rings' => $rings, 'fetched_at' => date('Y-m-d H:i:s', time() - $days * 86400),
        ];

        $this->assertTrue(DriveTime::is_due(null, $park));
        $this->assertFalse(DriveTime::is_due($row('[]', 300), $park));
        $this->assertTrue(DriveTime::is_due($row('[]', 366), $park));
        $this->assertFalse(DriveTime::is_due($row(null, 20), $park));
        $this->assertTrue(DriveTime::is_due($row(null, 31), $park));
        $this->assertTrue(DriveTime::is_due(['seconds' => DriveTime::MINUTES * 60] + $row('[]', 1), $park), 'limit changed');
        $this->assertTrue(DriveTime::is_due($row('[]', 1), ['lat' => 30.1, 'lng' => -100.0]));
    }

    public function testSimplifyDropsDetailButKeepsCorners(): void
    {
        $ring = [[0, 0], [0.5, 0.0001], [1, 0], [1, 1], [0.5, 1.0001], [0, 1], [0, 0]];

        $this->assertSame([[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]], DriveTime::simplify($ring, 0.002));
    }

    public function testReadsThePinTheAtlasDraws(): void
    {
        $this->assertSame(['lat' => 1.5, 'lng' => -2.5], DriveTime::parse_location('{\"location\":{\"lat\":1.5,\"lng\":-2.5}}'));
        $this->assertSame(['lat' => 3.0, 'lng' => 4.0], DriveTime::parse_location('{"bounds":{"northeast":{"lat":3,"lng":4}}}'));
        $this->assertNull(DriveTime::parse_location(''));
    }

    private function reply(int $parks): array
    {
        $square = [[-100, 30], [-99, 30], [-99, 31], [-100, 31], [-100, 30]];
        $features = [];
        for ($i = 0; $i < $parks; $i++) {
            $features[] = ['properties' => ['group_index' => $i], 'geometry' => ['type' => 'Polygon', 'coordinates' => [$square]]];
        }

        return [200, json_encode(['features' => $features])];
    }

    private function service(array $replies): DriveTime
    {
        $service = new class () extends DriveTime {
            public array $replies = [];
            public array $requests = [];
            public array $parks = [];

            protected function post(array $request): array
            {
                $this->requests[] = $request;

                return array_shift($this->replies);
            }

            protected function pause(float $seconds): void
            {
            }

            protected function active_parks(): array
            {
                return $this->parks;
            }
        };
        $service->replies = $replies;
        $service->parks = array_fill_keys(self::IDS, ['lat' => 30.0, 'lng' => -100.0]);

        return $service;
    }

    private function wipe(): void
    {
        global $DB;
        $DB->Clear();
        $DB->Execute('DELETE FROM ' . DB_PREFIX . 'park_drivetime WHERE park_id IN (' . implode(',', self::IDS) . ')');
        Ork3::$Lib->ghettocache->bust('DriveTime.areas_json', 'all');
    }
}
