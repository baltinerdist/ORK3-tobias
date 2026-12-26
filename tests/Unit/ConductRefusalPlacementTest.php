<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * conduct-field.js puts a refusal from the server beside the field it is about, and tells
 * which field that is from the words in it. Rewording one here fails unless place() there
 * still knows it.
 */
final class ConductRefusalPlacementTest extends TestCase
{
    /** Said of more than one field, so shown beside the button instead. */
    private const UNPLACED = ['Keep Other to 400 characters.', 'Player not found.'];

    public function test_each_refusal_is_placed_beside_its_field(): void
    {
        $js = (string) file_get_contents(ORK3_ROOT . '/orkui/template/revised-frontend/script/conduct-field.js');
        preg_match_all('~(/(?:[^/\\\\\n]|\\\\.)+/)\.test\(message\)~', $js, $m);
        $this->assertCount(2, $m[1], 'place() tests the message for conduct, then for authority');
        [$conduct, $authority] = $m[1];

        $fields = ['CodeOfConduct' => [$conduct, $authority], 'DisciplinaryAuthority' => [$authority, $conduct]];
        foreach ($fields as $class => [$own, $other]) {
            $placed = array_diff($this->refusals($class), self::UNPLACED);
            $this->assertNotEmpty($placed);
            foreach ($placed as $message) {
                $this->assertMatchesRegularExpression($own, $message);
                $this->assertDoesNotMatchRegularExpression($other, $message);
            }
        }
        $linking = array_filter($this->refusals('Discipline'), fn ($message) => str_contains($message, 'Disciplinary Authority'));
        $this->assertCount(1, $linking);
        $this->assertMatchesRegularExpression($authority, implode($linking));
    }

    /** @return list<string> the messages a class refuses with, as they read once filled in */
    private function refusals(string $class): array
    {
        $php = (string) file_get_contents(ORK3_ROOT . "/system/lib/ork3/class.$class.php");
        preg_match_all('~InvalidParameter\(([\'"].+[\'"])\)~', $php, $m);

        return array_map(fn ($code) => trim(str_replace(["' . self::MAX_OFFICERS . '", '$body'], ['20', 'park'], $code), '\'"'), $m[1]);
    }
}
