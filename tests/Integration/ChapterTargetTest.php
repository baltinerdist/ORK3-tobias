<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** ChapterTarget::find(): which cities count as having no park in reach. */
final class ChapterTargetTest extends TestCase
{
    // A one-degree square around a park at 30.5, -99.5.
    private const AREA = [[[30, -100], [30, -99], [31, -99], [31, -100], [30, -100]]];
    private const PARKS = [7 => ['lat' => 30.5, 'lng' => -99.5]];

    public function testKeepsOnlyCitiesOutsideTheDriveAreas(): void
    {
        $found = ChapterTarget::find([
            ['Inside', 'TX', 30.9, -99.1, 90000],
            ['Smaller', 'TX', 32.0, -99.5, 30000],
            ['Bigger', 'TX', 33.0, -99.5, 80000],
        ], self::PARKS, [7 => self::AREA]);

        $this->assertSame(['Bigger', 'Smaller'], array_column($found, 'name'), 'largest first');
        $this->assertSame([7, 7], array_column($found, 'park_id'));
        $this->assertSame(104, $found[1]['miles']);
    }

    public function testPopulationMustBeOverTheLimit(): void
    {
        $found = ChapterTarget::find([
            ['At', 'TX', 40.0, -99.5, 25000],
            ['Over', 'TX', 40.0, -99.5, 25001],
        ], self::PARKS, [7 => self::AREA]);

        $this->assertSame(['Over'], array_column($found, 'name'));
    }

    public function testAnUnmeasuredParkCoversACircle(): void
    {
        $found = ChapterTarget::find([
            ['Near', 'TX', 30.5 + 24 / 69.1, -99.5, 50000],
            ['Far', 'TX', 30.5 + 27 / 69.1, -99.5, 50000],
        ], self::PARKS, []);

        $this->assertSame(['Far'], array_column($found, 'name'));
    }

    public function testTheCityListIsUsable(): void
    {
        $cities = json_decode(file_get_contents(ORK3_ROOT . '/system/lib/ork3/data/target-cities.json'), true);

        $this->assertGreaterThan(1000, count($cities));
        foreach ($cities as [$name, $region, $lat, $lng, $population]) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $region, $name);
            $this->assertGreaterThan(ChapterTarget::MIN_POPULATION, $population, $name);
            $this->assertTrue($lat > 15 && $lat < 75 && $lng > -180 && $lng < -50, $name);
        }
    }
}
