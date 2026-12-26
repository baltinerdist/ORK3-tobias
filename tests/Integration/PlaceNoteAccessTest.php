<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Officer notes on parks and on units (class.Note.php): who reads each level, that a
 * unit's notes are read only from where they were written and never by its own people,
 * and that notes survive a transfer or merge.
 */
final class PlaceNoteAccessTest extends TestCase
{
    private const PARK    = 1;
    private const KINGDOM = 2;
    private const ADMIN   = 3;

    private LegendFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private int $newPark = 0;
    private int $newKingdom = 0;
    private int $unit = 0;
    /** @var array<string, int> */
    private array $uid = [];
    /** @var array<string, string> */
    private array $tokens = [];
    /** @var list<int> parks made by a test */
    private array $parks = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture    = LegendFixture::create();
        $this->park       = $this->fixture->firstParkId();
        $this->kingdom    = $this->fixture->kingdomIdForPark($this->park);
        $this->newPark    = $this->fixture->parkOutsideKingdom($this->kingdom);
        $this->newKingdom = $this->fixture->kingdomIdForPark($this->newPark);
        $this->unit       = $this->fixture->addUnit('Note Test Company');
        $this->uid        = [
            'member'  => $this->fixture->addPlayer($this->park, 'member')['mundane_id'],
            'player'  => $this->fixture->addPlayer($this->park, 'plain')['mundane_id'],
            'park'    => $this->fixture->addParkOfficer($this->park),
            'king'    => $this->fixture->addKingdomOfficer($this->kingdom, $this->park),
            'admin'   => $this->fixture->addOrkAdmin($this->park),
            'newpark' => $this->fixture->addParkOfficer($this->newPark, 'newpark'),
            'newking' => $this->fixture->addKingdomOfficer($this->newKingdom, $this->newPark, 'newking'),
        ];
        $this->fixture->addUnitMember($this->unit, $this->uid['member']);
        foreach ($this->uid as $who => $id) {
            $this->tokens[$who] = $this->fixture->addSession($id);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $pdo  = $this->fixture->pdo();
            $ids  = implode(',', array_map('intval', $this->uid)) ?: '0';
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "note WHERE author_id IN ($ids)");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE by_whom_id IN ($ids)");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "unit_mundane WHERE mundane_id IN ($ids)");
            foreach ($this->parks as $parkId) {
                $pdo->exec('DELETE FROM ' . DB_PREFIX . "park WHERE park_id = $parkId");
            }
            $this->fixture->cleanup();
        }
    }

    // ---- Helpers -----------------------------------------------------------

    private function request(string $who, string $type, int $id, array $more = []): array
    {
        return $more + ['Token' => $this->tokens[$who] ?? '', 'SubjectType' => $type, 'SubjectId' => $id, 'Description' => 'd', 'Date' => '2026-12-01', 'DateComplete' => ''];
    }

    private function add(string $who, string $type, int $id, ?int $level, string $title = 'n', array $more = []): array
    {
        return (new Player())->AddNote($this->request($who, $type, $id, $more + ['Note' => $title, 'Level' => $level]));
    }

    private function mustAdd(string $who, string $type, int $id, int $level, string $title, array $more = []): int
    {
        $r = $this->add($who, $type, $id, $level, $title, $more);
        $this->assertSame(0, $r['Status'], (string) json_encode($r));

        return (int) $r['Detail'];
    }

    private function from(int $parkId, int $kingdomId): array
    {
        return ['OriginParkId' => $parkId, 'OriginKingdomId' => $kingdomId];
    }

    private function open(string $who, string $type, int $id): array
    {
        return Ork3::$Lib->note->forSubject($this->uid[$who] ?? 0, $type, $id);
    }

    /** @return list<string>|false note titles, or false when nothing at all is shown */
    private function panel(string $who, string $type, int $id): array|false
    {
        $panel = $this->open($who, $type, $id);

        return $panel['Show'] ? array_column($panel['Notes'], 'Note') : false;
    }

    /** @return list<string> "level:park:kingdom" */
    private function options(string $who, int $unitId): array
    {
        return array_map(fn ($l) => $l['Level'] . ':' . $l['ParkId'] . ':' . $l['KingdomId'], $this->open($who, 'unit', $unitId)['Levels']);
    }

    private function forget(): void
    {
        $memo = new ReflectionProperty(RecommendationVisibility::class, 'officerMemo');
        $memo->setValue(Ork3::$Lib->recommendationvisibility, []);
    }

    private function tempPark(int $kingdomId): int
    {
        $pdo = $this->fixture->pdo();
        $pdo->exec("SET SESSION sql_mode = ''");
        $pdo->exec('INSERT INTO ' . DB_PREFIX . "park (kingdom_id, name, abbreviation, active) VALUES ($kingdomId, 'Note Test Park', 'NT', 'Active')");

        return $this->parks[] = (int) $pdo->lastInsertId();
    }

    // ---- Parks -------------------------------------------------------------

    public function test_park_notes_are_for_officers_and_roll_up(): void
    {
        $this->mustAdd('park', 'park', $this->park, self::PARK, 'handover');
        $this->mustAdd('king', 'park', $this->park, self::KINGDOM, 'status watch');
        $this->mustAdd('admin', 'park', $this->park, self::ADMIN, 'ork only');

        $this->assertSame(['handover'], $this->panel('park', 'park', $this->park));
        $this->assertSame(['handover', 'status watch'], $this->panel('king', 'park', $this->park));
        $this->assertSame(['handover', 'status watch', 'ork only'], $this->panel('admin', 'park', $this->park));
        foreach (['player', 'newpark', 'newking', 'anonymous'] as $who) {
            $this->assertFalse($this->panel($who, 'park', $this->park), $who);
        }
        $this->assertSame([self::PARK], array_column($this->open('park', 'park', $this->park)['Levels'], 'Level'), 'never Shared');
        $this->assertStringNotContainsString('layer', implode(' ', array_column($this->open('admin', 'park', $this->park)['Levels'], 'Hint')));

        $note = $this->open('king', 'park', $this->park)['Notes'][0];
        $name = (string) $this->fixture->value('park', 'name', 'park_id = ' . $this->park);
        $this->assertSame("$name authorized editor", $note['EnteredByOffice']);
        $this->assertStringStartsWith($name, $note['Origin']);
        $this->assertSame([], array_filter(array_column($note['Levels'], 'Level'), fn ($l) => $l === 0));
    }

    public function test_park_notes_refuse_the_wrong_writer_or_level(): void
    {
        foreach ([['player', self::PARK], ['newking', self::PARK], ['anonymous', self::PARK], ['park', self::KINGDOM], ['king', self::ADMIN], ['park', 0], ['park', null], ['park', 9]] as [$who, $level]) {
            $this->assertNotSame(0, $this->add($who, 'park', $this->park, $level)['Status'], "$who $level");
        }
        $this->assertNotSame(0, $this->add('admin', 'park', 999999999, self::PARK)['Status']);
        $this->assertSame(0, $this->fixture->count('note', "subject_type = 'park' AND author_id IN (" . implode(',', $this->uid) . ')'));
    }

    public function test_park_notes_can_be_changed_by_the_next_officer_but_not_seen_through_an_id(): void
    {
        $id     = $this->mustAdd('park', 'park', $this->park, self::PARK, 'first');
        $hidden = $this->mustAdd('king', 'park', $this->park, self::KINGDOM, 'hidden');
        $next   = $this->fixture->addParkOfficer($this->park, 'next');
        $this->uid['next'] = $next;
        $this->tokens['next'] = $this->fixture->addSession($next);
        $edit = fn (string $who, int $note, array $more = []) => (new Player())->EditNote($this->request($who, 'park', $this->park, $more + ['NotesId' => $note, 'Note' => 'changed']));

        $this->assertSame(0, $edit('next', $id)['Status']);
        $this->assertSame(['changed'], $this->panel('park', 'park', $this->park));
        $this->assertNotSame(0, $edit('next', $id, ['Level' => 0])['Status'], 'cannot become Shared');
        $this->assertSame($edit('park', 999999999), $edit('park', $hidden), 'a hidden note looks missing');
        $this->assertNotSame(0, (new Player())->RemoveNote($this->request('park', 'park', $this->park, ['NotesId' => $hidden]))['Status']);
        $this->assertNotSame(0, (new Player())->RemoveNote($this->request('king', 'park', $this->newPark, ['NotesId' => $id]))['Status'], 'wrong park');
        $this->assertSame(0, (new Player())->RemoveNote($this->request('king', 'park', $this->park, ['NotesId' => $id]))['Status']);
        $this->assertSame(['hidden'], $this->panel('king', 'park', $this->park));
    }

    public function test_park_notes_follow_a_transfer_and_a_merge(): void
    {
        $moving = $this->tempPark($this->kingdom);
        $this->mustAdd('king', 'park', $moving, self::PARK, 'local');
        $this->mustAdd('king', 'park', $moving, self::KINGDOM, 'watch');
        $this->assertFalse($this->panel('newking', 'park', $moving));

        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "park SET kingdom_id = {$this->newKingdom} WHERE park_id = $moving");
        $this->forget();
        $this->assertSame(['local', 'watch'], $this->panel('newking', 'park', $moving));
        // The park wrote 'local' and now answers to the new kingdom; 'watch' is the old kingdom's.
        $this->assertSame([true, false], array_column($this->open('newking', 'park', $moving)['Notes'], 'CanEdit'));
        $this->assertSame(['local', 'watch'], $this->panel('king', 'park', $moving), 'the old kingdom keeps what it wrote');

        $r = (new Park())->MergeParks(['Token' => $this->tokens['admin'], 'FromParkId' => $moving, 'ToParkId' => $this->newPark]);
        $this->assertSame(0, $r['Status'], (string) json_encode($r));
        $this->forget();
        $this->assertSame(['local'], $this->panel('newpark', 'park', $this->newPark));
        $this->assertSame(['local', 'watch'], $this->panel('newking', 'park', $this->newPark));
    }

    // ---- Units -------------------------------------------------------------

    public function test_unit_notes_are_read_only_from_where_they_were_written(): void
    {
        $abroad = $this->fixture->addPlayer($this->newPark, 'abroad')['mundane_id'];
        $this->uid['abroad'] = $abroad;
        $this->fixture->addUnitMember($this->unit, $abroad);
        $here  = $this->from($this->park, $this->kingdom);
        $there = $this->from($this->newPark, $this->newKingdom);
        $this->mustAdd('park', 'unit', $this->unit, self::PARK, 'park note', $here);
        $this->mustAdd('king', 'unit', $this->unit, self::KINGDOM, 'kingdom note', $this->from(0, $this->kingdom));
        $this->mustAdd('newpark', 'unit', $this->unit, self::PARK, 'abroad note', $there);
        $this->mustAdd('admin', 'unit', $this->unit, self::ADMIN, 'ork note');

        $this->assertSame(['park note'], $this->panel('park', 'unit', $this->unit));
        $this->assertSame(['park note', 'kingdom note'], $this->panel('king', 'unit', $this->unit));
        $this->assertSame(['abroad note'], $this->panel('newpark', 'unit', $this->unit));
        $this->assertSame(['abroad note'], $this->panel('newking', 'unit', $this->unit));
        $this->assertCount(4, $this->panel('admin', 'unit', $this->unit));
        foreach (['member', 'player', 'anonymous'] as $who) {
            $this->assertFalse($this->panel($who, 'unit', $this->unit), $who);
        }
    }

    public function test_unit_levels_offer_only_places_the_roster_sits_in(): void
    {
        $here = self::PARK . ":{$this->park}:{$this->kingdom}";
        $king = self::KINGDOM . ":0:{$this->kingdom}";
        $this->assertSame([$here], $this->options('park', $this->unit));
        $this->assertSame([$here, $king], $this->options('king', $this->unit));
        $this->assertSame([$here, $king, self::ADMIN . ':0:0'], $this->options('admin', $this->unit));
        $this->assertSame([], $this->options('newking', $this->unit), 'nobody on the roster is theirs');

        // The origin comes from the request, so it is checked rather than trusted.
        $this->assertNotSame(0, $this->add('newking', 'unit', $this->unit, self::PARK, 'n', $this->from($this->newPark, $this->newKingdom))['Status']);
        $this->assertNotSame(0, $this->add('park', 'unit', $this->unit, self::PARK, 'n', $this->from($this->newPark, $this->newKingdom))['Status']);
        $this->assertNotSame(0, $this->add('park', 'unit', $this->unit, self::PARK)['Status']);
        $this->assertNotSame(0, $this->add('park', 'unit', $this->unit, self::KINGDOM, 'n', $this->from(0, $this->kingdom))['Status']);

        // Everyone has left: whoever was on it still places the unit.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "unit_mundane SET active = 'Retired' WHERE unit_id = {$this->unit}");
        $this->assertSame([$here], $this->options('park', $this->unit));
    }

    public function test_a_kingdom_note_on_a_unit_cannot_be_lowered_to_a_park_it_never_had(): void
    {
        $id = $this->mustAdd('king', 'unit', $this->unit, self::KINGDOM, 'k', $this->from(0, $this->kingdom));
        $this->assertSame([self::KINGDOM], array_column($this->open('king', 'unit', $this->unit)['Notes'][0]['Levels'], 'Level'));
        $r = (new Player())->EditNote($this->request('king', 'unit', $this->unit, ['NotesId' => $id, 'Note' => 'k', 'Level' => self::PARK]));
        $this->assertNotSame(0, $r['Status']);
    }

    public function test_nobody_in_a_unit_sees_or_writes_its_notes_whatever_office_they_hold(): void
    {
        $here = $this->from($this->park, $this->kingdom);
        $id   = $this->mustAdd('park', 'unit', $this->unit, self::PARK, 'private', $here);
        $this->fixture->addUnitMember($this->unit, $this->uid['king']);
        // A manager who is not on the roster, and an ORK admin at that.
        $this->fixture->addAuthorization($this->uid['admin'], ['unit_id' => $this->unit], AUTH_CREATE);
        foreach (['king', 'admin'] as $who) {
            $this->assertFalse($this->panel($who, 'unit', $this->unit), $who);
            $this->assertNotSame(0, $this->add($who, 'unit', $this->unit, self::PARK, 'n', $here)['Status'], $who);
            foreach (['EditNote', 'RemoveNote'] as $method) {
                $this->assertSame(
                    (new Player())->$method($this->request($who, 'unit', $this->unit, ['NotesId' => 999999999, 'Note' => 'x'])),
                    (new Player())->$method($this->request($who, 'unit', $this->unit, ['NotesId' => $id, 'Note' => 'x'])),
                    "$who $method"
                );
            }
        }
        $this->assertSame(['private'], $this->panel('park', 'unit', $this->unit));
    }

    public function test_the_audit_log_names_the_place_and_hides_a_units_rows_from_its_people(): void
    {
        $this->mustAdd('park', 'unit', $this->unit, self::PARK, 'audited', $this->from($this->park, $this->kingdom));
        $this->mustAdd('park', 'park', $this->park, self::PARK, 'audited');
        $seen = function (): array {
            $rows = Ork3::$Lib->dangeraudit->ListAuditLog(['ViewerId' => $this->uid['admin'], 'ByWhomId' => $this->uid['park']])['rows'];
            $rows = $this->fixture->pdo()->query('SELECT entity FROM ' . DB_PREFIX . 'danger_audit WHERE danger_audit_id IN (' . (implode(',', array_map(fn ($r) => (int) ($r['danger_audit_id'] ?? $r['DangerAuditId'] ?? $r['Id'] ?? 0), $rows)) ?: '0') . ') ORDER BY entity')->fetchAll(PDO::FETCH_COLUMN);

            return $rows;
        };
        $this->assertSame(['Park', 'Unit'], $seen());
        $this->fixture->addUnitMember($this->unit, $this->uid['admin']);
        $this->assertSame(['Park'], $seen());
    }

    public function test_unit_notes_survive_a_merge_and_stay_hidden_from_the_merged_roster(): void
    {
        $to    = $this->fixture->addUnit('Note Test Survivor');
        $other = $this->fixture->addPlayer($this->park, 'other')['mundane_id'];
        $this->uid['other'] = $other;
        $this->fixture->addUnitMember($to, $other);
        // Both hold an office that reads such notes, so only being in the unit keeps them out.
        foreach (['member', 'other'] as $who) {
            $this->fixture->addAuthorization($this->uid[$who], ['kingdom_id' => $this->kingdom], AUTH_CREATE);
        }
        $this->mustAdd('park', 'unit', $this->unit, self::PARK, 'carried', $this->from($this->park, $this->kingdom));
        $r = (new Unit())->MergeUnits(['Token' => $this->tokens['admin'], 'FromUnitId' => $this->unit, 'ToUnitId' => $to]);
        $this->assertSame(0, $r['Status'], (string) json_encode($r));
        $this->assertSame(['carried'], $this->panel('park', 'unit', $to));
        $this->assertFalse($this->panel('park', 'unit', $this->unit));
        $this->assertFalse($this->panel('member', 'unit', $to));
        $this->assertFalse($this->panel('other', 'unit', $to));
    }

    public function test_place_notes_stay_out_of_player_notes(): void
    {
        $this->mustAdd('park', 'unit', $this->unit, self::PARK, 'about the company', $this->from($this->park, $this->kingdom));
        $r = (new Player())->GetNotes(['Token' => $this->tokens['park'], 'MundaneId' => $this->uid['member']]);
        $this->assertSame([], $r);
        $r = (new Player())->GetNotes(['Token' => $this->tokens['admin'], 'MundaneId' => 0]);
        $this->assertNotSame(0, $r['Status']);
    }
}
