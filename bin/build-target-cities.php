#!/usr/bin/env php
<?php

/**
 * Rebuilds system/lib/ork3/data/target-cities.json, the US and Canadian cities
 * the Chapter Targeting map checks, from GeoNames (CC BY 4.0). Run it by hand
 * when newer populations are wanted, then commit the result:
 *
 *     curl -O https://download.geonames.org/export/dump/cities15000.zip
 *     unzip cities15000.zip
 *     php bin/build-target-cities.php cities15000.txt
 */

const MIN_POPULATION = 25000;
// GeoNames numbers the Canadian provinces; US states are already letters.
const PROVINCES = [
    '01' => 'AB', '02' => 'BC', '03' => 'MB', '04' => 'NB', '05' => 'NL', '07' => 'NS', '08' => 'ON',
    '09' => 'PE', '10' => 'QC', '11' => 'SK', '12' => 'YT', '13' => 'NT', '14' => 'NU',
];
// Cities and towns. Leaves out PPLX (neighbourhoods and boroughs), PPLH and the like.
const KINDS = ['PPL', 'PPLA', 'PPLA2', 'PPLA3', 'PPLA4', 'PPLA5', 'PPLC', 'PPLG'];
// Listed by GeoNames as towns, but each is a district of a city that is listed
// too, a second entry for the same town, or not a place with a town of its own.
const NOT_CITIES = [
    'BC' => ['Fleetwood', 'Strawberry Hill', 'Victoria-Fraserview'],
    'CA' => ['Bayview-Hunters Point'],
    'CT' => ['City of Milford (balance)'],
    'DC' => ['Central 14th Street / Spring Road', 'Columbia Heights', 'Downtown DC', 'Mount Pleasant'],
    'FL' => ['Allapattah', 'Carol City', 'Flagami', 'Little Havana'],
    'HI' => ['Aliamanu / Salt Lakes / Foster Village'],
    'MA' => [
        'Allston', 'Ashmont', 'Beverly Cove', 'Brighton', 'Dorchester', 'East Boston', 'Hyde Park', 'Mattapan',
        'North Chicopee', 'Roslindale', 'West Roxbury',
    ],
    'MD' => ['Suitland-Silver Hill'],
    'MN' => ['Longfellow Community'],
    'NJ' => ['Sayreville Junction'],
    'NS' => ['Dartmouth'],
    'NY' => ['Brooklyn', 'Manhattan', 'Queens', 'Staten Island', 'The Bronx'],
    'OH' => ['Collinwood'],
    'ON' => [
        'Ancaster', 'Etobicoke', 'Georgetown', 'Gloucester', 'Kanata', 'Nepean', 'Orléans', 'Ottawa South',
        'Stittsville', 'Stoney Creek', 'Stouffville', 'Thornhill',
    ],
    'QC' => [
        'Aylmer', 'Cartierville', 'Laval-des-Rapides', 'Le Plateau-Mont-Royal', 'Le Sud-Ouest',
        'Mercier–Hochelaga-Maisonneuve', 'Montréal-Nord', 'Neufchâtel-Est–Lebourgneuf', 'Pierrefonds',
        'Pierrefonds-Roxboro', 'Rivière-des-Prairies–Pointe-aux-Trembles', 'Rosemont–La Petite-Patrie',
        'Saint-Louis-de-Terrebonne', 'Saint-Michel', 'Val-des-Arbres', 'Ville-Marie',
        'Villeray–Saint-Michel–Parc-Extension',
    ],
    'TX' => ['The Trails of Frisco'],
    'WA' => ['City of Sammamish', 'West Lake Sammamish'],
];

$in = @fopen($argv[1] ?? '', 'r') ?: exit("usage: build-target-cities.php cities15000.txt\n");
$cities = [];
$skipped = [];
while (($line = fgets($in)) !== false) {
    $f = explode("\t", rtrim($line, "\n"));
    if (!in_array($f[8], ['US', 'CA'], true) || !in_array($f[7], KINDS, true) || (int) $f[14] <= MIN_POPULATION) {
        continue;
    }
    $region = $f[8] === 'CA' ? (PROVINCES[$f[10]] ?? '') : $f[10];
    if (in_array($f[1], NOT_CITIES[$region] ?? [], true)) {
        $skipped[] = $f[1];
        continue;
    }
    $cities[] = [$f[1], $region, round((float) $f[4], 4), round((float) $f[5], 4), (int) $f[14]];
}
usort($cities, static fn (array $a, array $b): int => $b[4] <=> $a[4] ?: strcmp($a[0], $b[0]));

// One city a line, so a later rebuild gives a readable diff.
$rows = array_map(static fn (array $c): string => json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $cities);
file_put_contents(dirname(__DIR__) . '/system/lib/ork3/data/target-cities.json', "[\n" . implode(",\n", $rows) . "\n]\n");
echo count($cities), " cities written, ", count($skipped), ' of ', count(array_merge(...array_values(NOT_CITIES))), " listed exceptions left out\n";
