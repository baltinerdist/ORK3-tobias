<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Regalia Preferences field catalog and length conversion.
 */
final class RegaliaCatalogTest extends TestCase
{
    public function testInchEighthsRoundTrip(): void
    {
        $this->assertSame('30.79750', RegaliaCatalog::toCm('12.125', 'in'));
        $this->assertSame('12.125', RegaliaCatalog::fromCm('30.79750', 'in'));
        $this->assertSame('80.5', RegaliaCatalog::fromCm(RegaliaCatalog::toCm('80.50', 'cm'), 'cm'));
    }

    public function testRefusesBadLengths(): void
    {
        foreach (['22,5', '12 1/8', '-3', '0', 'abc', '1.2345', '1000', ''] as $bad) {
            $this->assertNull(RegaliaCatalog::toCm($bad, 'in'), $bad);
        }
        $this->assertNull(RegaliaCatalog::toCm('1.234', 'cm'));
        $this->assertNull(RegaliaCatalog::toCm('10', 'ft'));
    }

    public function testLargestAndWholeLengths(): void
    {
        $this->assertSame('2539.99746', RegaliaCatalog::toCm('999.999', 'in'));
        $this->assertSame('999.999', RegaliaCatalog::fromCm('2539.99746', 'in'));
        $this->assertSame('999.99', RegaliaCatalog::fromCm(RegaliaCatalog::toCm('999.99', 'cm'), 'cm'));
        $this->assertSame('100', RegaliaCatalog::fromCm(RegaliaCatalog::toCm('100', 'cm'), 'cm'));
        $this->assertSame('100', RegaliaCatalog::fromCm(RegaliaCatalog::toCm('100', 'in'), 'in'));
    }

    public function testAssignedGarmentKeys(): void
    {
        $keys = RegaliaCatalog::keysFor(['belt']);
        foreach (['belt_circumference', 'belt_tail', 'belt_worn', 'fav_colors', 'avoid_materials'] as $k) {
            $this->assertContains($k, $keys);
        }
        foreach (['chest', 'head_circumference', 'sash_loop'] as $k) {
            $this->assertNotContains($k, $keys);
        }
    }

    public function testCatalogShape(): void
    {
        $this->assertSame(['head', 'hood', 'sash', 'belt', 'surcoat'], array_keys(RegaliaCatalog::GARMENTS));
        $this->assertSame(['tapered', 'straight', 'curved', 'full'], array_keys(RegaliaCatalog::SILHOUETTES));
        foreach (RegaliaCatalog::fields() as $key => $field) {
            $this->assertLessThanOrEqual(40, strlen($key), $key);
            $this->assertContains($field['kind'], ['length', 'text', 'choice'], $key);
            $this->assertSame([], array_diff($field['garments'], array_keys(RegaliaCatalog::GARMENTS)), $key);
            $this->assertSame($field['kind'] === 'length', !empty($field['howto']), $key);
            $this->assertSame($field['kind'] === 'choice', !empty($field['choices']), $key);
        }
    }
}
