<?php

/**
 * The Amtgard Code of Conduct, word for word from the Rules of Play. A record keeps the
 * version it cited, so when the Circle of Monarchs changes the Code: ADD a version here
 * and point CURRENT at it. Never edit an old one; records still quote it.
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
            'Extends' => "Any Kingdom level ban placed by a player's Kingdom of residence or Kingdom of physical residence for items 1 through 5 and 7 is automatically extended to all Kingdoms and their Subgroups.",
        ],
    ];

    /** @return array{Version: string, Source: string, Intro: string, Items: array<int, string>, Extends: string} */
    public static function version(string $version = self::CURRENT): array
    {
        $version = isset(self::VERSIONS[$version]) ? $version : self::CURRENT;

        return ['Version' => $version] + self::VERSIONS[$version];
    }
}
