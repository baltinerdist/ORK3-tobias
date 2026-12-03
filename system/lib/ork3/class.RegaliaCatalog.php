<?php

/**
 * RegaliaCatalog: the Regalia Preferences field catalog and its length units.
 *
 * The catalog lives in code; ork_regalia_value stores one row per player per
 * field key. Adding or changing a field is a change here, with no migration.
 *
 * A field is a 'length' (stored as centimetres in length_cm), a 'text' or a
 * 'choice' (both stored in text_value; a choice stores its key). Its garments
 * list says which pieces draw on it. An empty list means style for all pieces.
 * A measurement shared by several garments is entered once under one key.
 *
 * Lengths are converted with integer maths in units of 0.00001 cm, so a value
 * reads back unchanged in the unit it was typed in.
 *
 * startup.php instantiates every class in this directory. Everything here is
 * static and there is no constructor.
 */
class RegaliaCatalog
{
    /** Body shapes. The silhouette changes only the drawing, never a value. */
    public const SILHOUETTES = [
        'tapered'  => 'Tapered',
        'straight' => 'Straight',
        'curved'   => 'Curved',
        'full'     => 'Full',
    ];

    public const GARMENTS = [
        'head'    => 'Hat / crown / coronet / circlet',
        'hood'    => 'Hood / cowl',
        'sash'    => 'Sash',
        'belt'    => 'Belt',
        'surcoat' => 'Surcoat / cloak',
    ];

    /** One inch is 2.54 cm, so 0.001 in is this many units of 0.00001 cm. */
    private const UNITS_PER_INCH_THOUSANDTH = 254;

    /** 0.01 cm in units of 0.00001 cm. */
    private const UNITS_PER_CM_HUNDREDTH = 1000;

    private const UNITS_PER_CM = 100000;

    /** Decimal places accepted and shown for each unit. */
    private const DECIMALS = ['in' => 3, 'cm' => 2];

    /**
     * Every field, keyed by field key, in display order.
     *
     * @return array<string, array{kind:'length'|'text'|'choice', label:string, garments:list<string>, choices?:array<string,string>, howto?:string}>
     */
    public static function fields(): array
    {
        return [
            // Measurements
            'head_circumference' => self::length(
                'Head circumference, where the piece sits',
                ['head', 'hood'],
                'Wrap the tape level around your head where the piece will rest, usually across the forehead and above the ears. Keep it snug without pulling it tight.'
            ),
            'head_over_top' => self::length(
                'Ear to ear over the top',
                ['head', 'hood'],
                'Run the tape from the top of one ear, over the crown of your head, to the top of the other ear.'
            ),
            'neck' => self::length(
                'Neck',
                ['hood', 'surcoat'],
                'Wrap the tape around the base of your neck. Leave room for one finger under the tape.'
            ),
            'head_to_shoulder' => self::length(
                'Top of head to shoulder',
                ['hood'],
                'Hold the tape at the top of your head and let it fall to the top of one shoulder. Look straight ahead while a helper reads it.'
            ),
            'shoulder_width' => self::length(
                'Shoulder width',
                ['hood', 'surcoat'],
                'Measure across your upper back from the outer edge of one shoulder to the outer edge of the other.'
            ),
            'sash_loop' => self::length(
                'Full loop, shoulder to opposite hip and back',
                ['sash'],
                'Start on top of the shoulder that carries the sash, run the tape across your chest to the opposite hip, then up your back to where you started. Wear your usual garb.'
            ),
            'belt_circumference' => self::length(
                'Around where the belt is worn, over usual garb',
                ['belt'],
                'Put on your usual garb and wrap the tape all the way around you where the belt will sit. Keep it as snug as you like to wear a belt.'
            ),
            'belt_tail' => self::length(
                'Preferred hanging tail length',
                ['belt'],
                'Measure from the buckle or knot straight down to where you want the end of the belt to hang.'
            ),
            'chest' => self::length(
                'Chest',
                ['surcoat'],
                'Wrap the tape level around the fullest part of your chest, under your arms. Breathe normally and keep the tape comfortably loose.'
            ),
            'waist' => self::length(
                'Waist',
                ['surcoat'],
                'Wrap the tape level around your natural waist, where your body bends to the side. Do not hold your breath.'
            ),
            'hip' => self::length(
                'Hip',
                ['surcoat'],
                'Stand with your feet together and wrap the tape level around the widest part of your hips and seat.'
            ),
            'hem_front' => self::length(
                'Shoulder to desired hem, front',
                ['surcoat'],
                'Measure from the top of your shoulder, beside your neck, down your front to where you want the hem to end.'
            ),
            'hem_back' => self::length(
                'Shoulder to desired hem, back',
                ['surcoat'],
                'Measure from the top of your shoulder, beside your neck, down your back to where you want the hem to end. A helper makes this much easier.'
            ),

            // Hat / crown / coronet / circlet
            'head_type'  => self::choice('Type', ['head'], [
                'hat'     => 'Hat',
                'crown'   => 'Crown',
                'coronet' => 'Coronet',
                'circlet' => 'Circlet',
            ]),
            'head_notes' => self::text('Notes', ['head']),

            // Hood / cowl
            'hood_depth'  => self::choice('Depth', ['hood'], [
                'shallow' => 'Shallow',
                'regular' => 'Regular',
                'deep'    => 'Deep',
            ]),
            'hood_mantle' => self::text('Mantle length', ['hood']),
            'hood_notes'  => self::text('Notes', ['hood']),

            // Sash
            'sash_shoulder' => self::choice('Shoulder worn on', ['sash'], [
                'left'  => 'Left',
                'right' => 'Right',
            ]),
            'sash_width'    => self::text('Width', ['sash']),
            'sash_ends'     => self::text('End shape', ['sash']),
            'sash_notes'    => self::text('Notes', ['sash']),

            // Belt
            'belt_worn'    => self::choice('Worn at', ['belt'], [
                'waist' => 'Waist',
                'hip'   => 'Hip',
            ]),
            'belt_width'   => self::text('Width', ['belt']),
            'belt_closure' => self::text('Buckle or closure', ['belt']),
            'belt_notes'   => self::text('Notes', ['belt']),

            // Surcoat / cloak
            'surcoat_type'    => self::choice('Which', ['surcoat'], [
                'surcoat' => 'Surcoat',
                'cloak'   => 'Cloak',
                'both'    => 'Both',
            ]),
            'surcoat_closure' => self::text('Closure', ['surcoat']),
            'surcoat_lining'  => self::text('Lining and sides', ['surcoat']),
            'surcoat_notes'   => self::text('Notes', ['surcoat']),

            // Style for all pieces
            'fav_colors'      => self::text('Favorite colors', []),
            'avoid_colors'    => self::text('Colors to avoid', []),
            'pref_materials'  => self::text('Preferred materials', []),
            'avoid_materials' => self::text('Materials to avoid', []),
            'overall_style'   => self::text('Overall style', []),
            'general_notes'   => self::text('General notes', []),
        ];
    }

    /**
     * The field keys a maker of these garments draws on: each garment's own
     * fields plus the style for all pieces. Unknown garment keys add nothing.
     *
     * @param list<string> $garments
     * @return list<string>
     */
    public static function keysFor(array $garments): array
    {
        $keys = [];
        foreach (self::fields() as $key => $field) {
            if (!$field['garments'] || array_intersect($field['garments'], $garments)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * A typed length as centimetres with five decimals, ready for
     * DECIMAL(10,5). Null if the unit is unknown or the input is not a plain
     * number above zero with up to 3 integer digits and up to 3 (inches) or
     * 2 (centimetres) decimals.
     */
    public static function toCm(string $raw, string $unit): ?string
    {
        if (!isset(self::DECIMALS[$unit])) {
            return null;
        }
        $places = self::DECIMALS[$unit];
        if (!preg_match('/^([0-9]{1,3})(?:\.([0-9]{1,' . $places . '}))?\z/', trim($raw), $m)) {
            return null;
        }
        // The typed value as a whole number of thousandths (in) or hundredths (cm).
        $typed = (int) ($m[1] . str_pad($m[2] ?? '', $places, '0'));
        if ($typed === 0) {
            return null;
        }
        $units = $typed * self::unitsPerStep($unit);

        return sprintf('%d.%05d', intdiv($units, self::UNITS_PER_CM), $units % self::UNITS_PER_CM);
    }

    /**
     * A stored centimetre value in the given unit, rounded to that unit's
     * decimals with trailing zeros trimmed.
     *
     * @throws InvalidArgumentException for an unknown unit or a malformed value
     */
    public static function fromCm(string $cm, string $unit): string
    {
        if (!isset(self::DECIMALS[$unit]) || !preg_match('/^([0-9]+)(?:\.([0-9]{1,5}))?\z/', $cm, $m)) {
            throw new InvalidArgumentException('Not a stored length and unit.');
        }
        $units = (int) $m[1] * self::UNITS_PER_CM + (int) str_pad($m[2] ?? '', 5, '0');
        $step = self::unitsPerStep($unit);
        $typed = intdiv($units + intdiv($step, 2), $step);

        $places = self::DECIMALS[$unit];
        $scale = 10 ** $places;
        $fraction = rtrim(sprintf('%0' . $places . 'd', $typed % $scale), '0');

        return intdiv($typed, $scale) . ($fraction === '' ? '' : '.' . $fraction);
    }

    /** Units of 0.00001 cm in the smallest step the unit accepts. */
    private static function unitsPerStep(string $unit): int
    {
        return $unit === 'in' ? self::UNITS_PER_INCH_THOUSANDTH : self::UNITS_PER_CM_HUNDREDTH;
    }

    private static function length(string $label, array $garments, string $howto): array
    {
        return ['kind' => 'length', 'label' => $label, 'garments' => $garments, 'howto' => $howto];
    }

    private static function text(string $label, array $garments): array
    {
        return ['kind' => 'text', 'label' => $label, 'garments' => $garments];
    }

    private static function choice(string $label, array $garments, array $choices): array
    {
        return ['kind' => 'choice', 'label' => $label, 'garments' => $garments, 'choices' => $choices];
    }
}
