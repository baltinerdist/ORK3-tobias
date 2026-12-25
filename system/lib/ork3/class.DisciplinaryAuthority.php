<?php

/**
 * Who conducted a disciplinary action: any combination of these bodies, or Other in words.
 * Not who typed it in (the author) or who a suspension is recorded as being imposed by.
 * The keys are stored, so never reuse or rename one.
 */
class DisciplinaryAuthority extends Ork3
{
    public const BODIES = [
        'park'      => 'Park officers',
        'kingdom'   => 'Kingdom officers',
        'althing'   => 'Vote of the Althing',
        'board'     => 'Board of Directors',
        'committee' => 'Disciplinary Committee',
    ];

    /** @return array{Items: array<string, string>, Other: string} what a row's authority_* columns name */
    public static function cited(array $row): array
    {
        return [
            'Items' => array_intersect_key(self::BODIES, array_flip(explode(',', (string) $row['authority_bodies']))),
            'Other' => (string) $row['authority_other'],
        ];
    }

    /** @return list<string> the boxes ticked, known or not */
    private static function bodies(array $request): array
    {
        return array_values(array_filter((array) ($request['AuthorityBodies'] ?? []), 'is_string'));
    }

    public static function isBlank(array $request): bool
    {
        return self::bodies($request) === [] && trim((string) ($request['AuthorityOther'] ?? '')) === '';
    }

    /** @return array{authority_bodies: string, authority_other: string}|array{Status: int} what a form chose; blank only when not $required */
    public static function chosen(array $request, bool $required): array
    {
        $bodies = self::bodies($request);
        $other  = trim((string) ($request['AuthorityOther'] ?? ''));
        if (array_diff($bodies, array_keys(self::BODIES)) !== [] || ($required && self::isBlank($request))) {
            return InvalidParameter('Choose the Disciplinary Authority: who conducted this action. For anyone not listed, choose Other and say who.');
        }
        if (mb_strlen($other) > 400) {
            return InvalidParameter('Keep Other to 400 characters.');
        }

        return ['authority_bodies' => implode(',', array_intersect(array_keys(self::BODIES), $bodies)), 'authority_other' => $other];
    }

    /** @param array{Items: array<string, string>, Other: string} $cited */
    public static function label(array $cited): string
    {
        return implode(', ', array_merge(array_values($cited['Items']), $cited['Other'] !== '' ? [$cited['Other']] : []));
    }
}
