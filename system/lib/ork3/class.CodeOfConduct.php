<?php

/**
 * The Amtgard Code of Conduct, word for word from the Rules of Play. A record keeps the
 * version it cited, so when the Circle of Monarchs changes the Code: ADD a version here
 * and point CURRENT at it. Never edit an old one; records still quote it.
 * 'Short' is ours, not the Code's: names to pick an item by, always beside the full wording.
 */
class CodeOfConduct extends Ork3
{
    public const CURRENT = '8.7';

    private const VERSIONS = [
        '8.7' => [
            'Source' => 'Amtgard Rules of Play V8.7, July 26, 2025',
            'Intro'  => 'Amtgard strives to maintain a fun, friendly, welcoming environment for mature players. As such the following behaviors are not acceptable and may lead to ban from combat or attending:',
            'Items'  => [
                1 => 'Speech that would cause a reasonable person to fear for their property or safety.',
                2 => 'Physical violence outside of the normal bounds of combat conduct.',
                3 => 'Sexual harassment or inappropriate sexual contact.',
                4 => "Theft or willful destruction of other peoples' property.",
                5 => 'Repeated unwillingness to follow game rules.',
                6 => 'Creating a hostile environment detrimental to the enjoyment of the group as a whole. This includes engaging in online or in person harassment.',
                7 => 'Violating the Amtgard Youth Policy, which can be found at www.amtgard.com/documents or in the Annexure at the end of this document.',
            ],
            'Short'  => [
                1 => 'Speech that threatens people or property',
                2 => 'Physical violence outside combat',
                3 => 'Sexual harassment or inappropriate contact',
                4 => 'Theft or destruction of property',
                5 => 'Repeatedly not following game rules',
                6 => 'Hostile environment or harassment',
                7 => 'Breaking the Youth Policy',
            ],
            'Extends' => "Any Kingdom level ban placed by a player's Kingdom of residence or Kingdom of physical residence for items 1 through 5 and 7 is automatically extended to all Kingdoms and their Subgroups.",
        ],
    ];

    /** @return array{Version: string, Source: string, Intro: string, Items: array<int, string>, Short: array<int, string>, Extends: string} */
    public static function version(string $version = self::CURRENT): array
    {
        $version = isset(self::VERSIONS[$version]) ? $version : self::CURRENT;

        return ['Version' => $version] + self::VERSIONS[$version];
    }

    /** @return array{Source: string, Items: array<int, string>, Short: array<int, string>, Other: string} what a row's conduct_* columns cite, in the words they were chosen from */
    public static function cited(array $row): array
    {
        $code  = self::version((string) $row['conduct_version']);
        $cited = array_flip(array_map('intval', explode(',', (string) $row['conduct_items'])));

        return [
            'Source' => $code['Source'],
            'Items'  => array_intersect_key($code['Items'], $cited),
            'Short'  => array_intersect_key($code['Short'], $cited),
            'Other'  => (string) $row['conduct_other'],
        ];
    }

    public static function isBlank(array $request): bool
    {
        return empty($request['ConductItems']) && trim((string) ($request['ConductOther'] ?? '')) === '';
    }

    /** @return array{conduct_version: string, conduct_items: string, conduct_other: string}|array{Status: int} the items a form chose, at least one or Other */
    public static function chosen(array $request): array
    {
        $items = array_values(array_unique(array_map(fn ($n) => is_scalar($n) ? (int) $n : 0, (array) ($request['ConductItems'] ?? []))));
        sort($items);
        $other = trim((string) ($request['ConductOther'] ?? ''));
        if (array_diff($items, array_keys(self::version()['Items'])) !== [] || ($items === [] && $other === '')) {
            return InvalidParameter('Choose which part of the Code of Conduct this involves, or choose Other and say what.');
        }
        if (mb_strlen($other) > 400) {
            return InvalidParameter('Keep Other to 400 characters.');
        }

        return ['conduct_version' => self::CURRENT, 'conduct_items' => implode(',', $items), 'conduct_other' => $other];
    }

    public static function label(array $row): string
    {
        return implode(' and ', array_filter([
            $row['conduct_items'] !== '' ? 'item ' . str_replace(',', ', ', (string) $row['conduct_items']) : '',
            $row['conduct_other'] !== '' ? 'other (' . $row['conduct_other'] . ')' : '',
        ]));
    }
}
