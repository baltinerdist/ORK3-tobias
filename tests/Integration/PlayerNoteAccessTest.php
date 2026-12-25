<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Officer notes (class.Note.php) through Player's public methods, which the JSON
 * gateway dispatches by name: who reads each level, that notes follow the player
 * and keep their origin, that nobody sees officer notes about themselves, and that
 * the office an author held is frozen on the note.
 */
final class PlayerNoteAccessTest extends TestCase
{
    private const SHARED  = 0;
    private const PARK    = 1;
    private const KINGDOM = 2;
    private const ADMIN   = 3;

    private LegendFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private int $newPark = 0;
    private int $newKingdom = 0;
    private int $player = 0;
    /** @var array<string, int> */
    private array $uid = [];
    /** @var array<string, string> */
    private array $tokens = [];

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
        $this->player     = $this->fixture->addPlayer($this->park, 'noted')['mundane_id'];
        $this->uid        = [
            'self'     => $this->player,
            'park'     => $this->fixture->addParkOfficer($this->park),
            'king'     => $this->fixture->addKingdomOfficer($this->kingdom, $this->park),
            'admin'    => $this->fixture->addOrkAdmin($this->park),
            'stranger' => $this->fixture->addPlayer($this->park, 'stranger')['mundane_id'],
            'newpark'  => $this->fixture->addParkOfficer($this->newPark, 'newpark'),
            'newking'  => $this->fixture->addKingdomOfficer($this->newKingdom, $this->newPark, 'newking'),
        ];
        foreach ($this->uid as $who => $id) {
            $this->tokens[$who] = $this->fixture->addSession($id);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $ids = implode(',', array_map('intval', $this->uid)) ?: '0';
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "note WHERE mundane_id IN ($ids)");
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id IN ($ids)");
            $this->fixture->cleanup();
        }
    }

    // ---- Helpers -----------------------------------------------------------

    private function request(string $who, array $more = []): array
    {
        return $more + ['Token' => $this->tokens[$who] ?? '', 'MundaneId' => $this->player];
    }

    private function add(string $who, string $title, ?int $level, array $more = []): array
    {
        return (new Player())->AddNote($this->request($who, $more + ['Note' => $title, 'Description' => 'd', 'Date' => '2026-12-01', 'DateComplete' => '', 'Level' => $level]));
    }

    private function mustAdd(string $who, string $title, int $level): int
    {
        $r = $this->add($who, $title, $level);
        $this->assertSame(0, $r['Status'], (string) json_encode($r));

        return (int) $r['Detail'];
    }

    private function edit(string $who, int $id, array $more = []): array
    {
        return (new Player())->EditNote($this->request($who, $more + ['NotesId' => $id, 'Note' => 'Edited', 'Description' => 'd', 'Date' => '', 'DateComplete' => '']));
    }

    private function import(string $title, int $mundaneId = 0): int
    {
        $mundaneId = $mundaneId ?: $this->player;
        $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . 'note (subject_id, mundane_id, level, title, is_import) VALUES (?, ?, 0, ?, 1)')->execute([$mundaneId, $mundaneId, $title]);

        return (int) $this->fixture->pdo()->lastInsertId();
    }

    /** @return list<string>|int titles, or the refusal's status */
    private function reads(string $who, int $mundaneId = 0): array|int
    {
        $r = (new Player())->GetNotes($this->request($who, $mundaneId ? ['MundaneId' => $mundaneId] : []));

        return isset($r['Status']) ? (int) $r['Status'] : array_column($r, 'Note');
    }

    private function note(string $who, int $id): array
    {
        foreach ((new Player())->GetNotes($this->request($who)) as $note) {
            if ($note['NoteId'] === $id) {
                return $note;
            }
        }
        $this->fail("$who cannot read note $id");
    }

    private function move(): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET park_id = {$this->newPark}, kingdom_id = {$this->newKingdom} WHERE mundane_id = {$this->player}");
    }

    private function oneOfEach(): void
    {
        $this->mustAdd('park', 'shared', self::SHARED);
        $this->mustAdd('park', 'parknote', self::PARK);
        $this->mustAdd('king', 'kingnote', self::KINGDOM);
        $this->mustAdd('admin', 'adminnote', self::ADMIN);
    }

    /** @return array{prior: mixed, post: mixed, by: int} */
    private function lastAudit(string $method): array
    {
        $row = $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Player::$method' AND entity_id = {$this->player} ORDER BY danger_audit_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "$method leaves an audit row");

        return ['prior' => json_decode($row['prior_state'], true), 'post' => json_decode($row['post_state'], true), 'by' => (int) $row['by_whom_id']];
    }

    // ---- Reading -----------------------------------------------------------

    public function test_each_level_rolls_up_and_never_down(): void
    {
        $this->oneOfEach();
        $this->assertSame(['shared'], $this->reads('self'));
        $this->assertSame(['shared', 'parknote'], $this->reads('park'));
        $this->assertSame(['shared', 'parknote', 'kingnote'], $this->reads('king'));
        $this->assertSame(['shared', 'parknote', 'kingnote', 'adminnote'], $this->reads('admin'));
        foreach (['stranger', 'newpark', 'newking', 'anonymous'] as $who) {
            $this->assertIsInt($this->reads($who), "$who is refused");
        }
        $this->assertNotSame(0, (new Player())->GetNotes(['MundaneId' => $this->player])['Status'] ?? 0, 'no Token at all');
    }

    public function test_nothing_hints_at_a_hidden_note(): void
    {
        $empty = (new Player())->GetNotes($this->request('stranger'));
        $id = $this->mustAdd('king', 'kingnote', self::KINGDOM);
        $this->assertSame($empty, (new Player())->GetNotes($this->request('stranger')), 'the refusal is the same with and without notes');
        $this->assertSame([], $this->reads('park'));
        $this->assertSame([], $this->reads('self'));
        $this->assertFalse(Ork3::$Lib->note->access($this->player, $this->player)['Show'], 'no tab for the player');
        $missing = $this->edit('park', 999999999);
        $this->assertSame($missing, $this->edit('park', $id), 'a hidden note answers as a missing one');
        $this->assertSame(0, (new Player())->ClearNotes($this->request('park'))['Detail'], 'clearing neither counts nor removes it');
        $this->assertSame(['kingnote'], $this->reads('king'));
    }

    public function test_no_office_shows_a_player_officer_notes_about_themselves(): void
    {
        $this->oneOfEach();
        $this->fixture->addAuthorization($this->player, ['kingdom_id' => $this->kingdom], AUTH_CREATE);
        $this->assertSame(['shared'], $this->reads('self'), 'as a kingdom officer');
        $this->fixture->addAuthorization($this->player, [], AUTH_ADMIN);
        $this->assertSame(['shared'], $this->reads('self'), 'as an ORK admin');
        $this->assertNotSame(0, $this->add('self', 'mine', self::SHARED)['Status'], 'nor write one');

        $calls = fn (int $viewer) => array_column(Ork3::$Lib->dangeraudit->ListAuditLog(['EntityId' => $this->player, 'ViewerId' => $viewer, 'Start' => date('Y-m-d', time() - 86400), 'End' => date('Y-m-d', time() + 86400)])['rows'], 'MethodCall');
        $this->assertNotContains('Player::AddNote', $calls($this->player), 'nor find them in the audit log');
        $this->assertContains('Player::AddNote', $calls($this->uid['admin']));
    }

    public function test_an_unknown_level_reads_as_ork_admin(): void
    {
        $id = $this->mustAdd('park', 'odd', self::SHARED);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "note SET level = 9 WHERE note_id = $id");
        $this->assertSame([], $this->reads('king'));
        $this->assertSame(['odd'], $this->reads('admin'));
    }

    // ---- Following the player ----------------------------------------------

    public function test_notes_follow_the_player_and_show_their_origin(): void
    {
        $this->oneOfEach();
        $this->move();
        $this->assertSame(['shared', 'parknote'], $this->reads('newpark'));
        $this->assertSame(['shared', 'parknote', 'kingnote'], $this->reads('newking'));
        $this->assertSame(['shared', 'parknote'], $this->reads('park'), 'the origin park keeps its notes');
        $this->assertSame(['shared', 'parknote', 'kingnote'], $this->reads('king'), 'so does the origin kingdom');
        $this->assertSame(['shared'], $this->reads('self'));

        $park    = (string) $this->fixture->value('park', 'name', 'park_id = ' . $this->park);
        $kingdom = (string) $this->fixture->value('kingdom', 'name', 'kingdom_id = ' . $this->kingdom);
        $origins = array_column((new Player())->GetNotes($this->request('admin')), 'Origin', 'Note');
        $this->assertSame(['shared' => "$park, $kingdom", 'parknote' => "$park, $kingdom", 'kingnote' => $kingdom, 'adminnote' => 'ORK Admin'], $origins);
    }

    public function test_only_the_origin_changes_a_note_after_a_move(): void
    {
        $id = $this->mustAdd('park', 'Warning', self::PARK);
        $this->move();
        $this->assertFalse($this->note('newking', $id)['CanEdit']);
        $this->assertNotSame(0, $this->edit('newking', $id)['Status']);
        $this->assertNotSame(0, (new Player())->RemoveNote($this->request('newpark', ['NotesId' => $id]))['Status']);
        $this->assertSame(1, (new Player())->ClearNotes($this->request('newpark'))['Detail'], 'a new officer cannot bulk-clear it');
        $this->assertSame(['Warning'], $this->reads('newpark'));

        $this->assertTrue($this->note('park', $id)['CanEdit']);
        $this->assertSame(0, $this->edit('park', $id)['Status']);
        $this->assertNotSame(0, $this->add('park', 'new', self::PARK)['Status'], 'but the old park writes no new ones');
        $this->assertTrue(Ork3::$Lib->note->access($this->uid['park'], $this->player)['Show']);
        $this->assertFalse(Ork3::$Lib->note->access($this->uid['park'], $this->player)['CanAdd']);
    }

    // ---- Writing -----------------------------------------------------------

    public function test_nobody_writes_above_their_own_level(): void
    {
        $this->assertNotSame(0, $this->add('park', 'x', self::KINGDOM)['Status']);
        $this->assertNotSame(0, $this->add('king', 'x', self::ADMIN)['Status']);
        $this->assertNotSame(0, $this->add('stranger', 'x', self::SHARED)['Status']);
        $this->assertNotSame(0, $this->add('park', 'x', 7)['Status'], 'not a level');
        $id = $this->mustAdd('park', 'x', self::PARK);
        $this->assertNotSame(0, $this->edit('park', $id, ['Level' => self::KINGDOM])['Status']);
        $this->assertSame([0, 1], array_column($this->note('park', $id)['Levels'], 'Level'));
    }

    public function test_a_client_that_sends_no_level_writes_shared_and_edits_without_changing_it(): void
    {
        $this->assertSame(0, $this->add('park', 'old client', null)['Status']);
        $this->assertSame(['old client'], $this->reads('self'));
        $id = $this->mustAdd('park', 'private', self::PARK);
        $this->assertSame(0, $this->edit('park', $id)['Status']);
        $this->assertSame(self::PARK, $this->note('park', $id)['Level']);
    }

    // ---- Entered By --------------------------------------------------------

    public function test_the_office_is_frozen_when_the_note_is_written(): void
    {
        $seat = $this->fixture->addSeat($this->kingdom, 0, 'Monarch', $this->uid['king']);
        $abbr = (string) $this->fixture->value('kingdom', 'abbreviation', 'kingdom_id = ' . $this->kingdom);
        $id   = $this->mustAdd('king', 'Decree', self::KINGDOM);
        $this->assertSame("$abbr Monarch", $this->note('king', $id)['EnteredByOffice']);

        // Someone else takes the seat; the note still says what it said.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "officer SET mundane_id = {$this->uid['stranger']} WHERE kingdom_id = {$this->kingdom} AND park_id = 0 AND role = 'Monarch'");
        $note = $this->note('king', $id);
        $this->assertSame("$abbr Monarch", $note['EnteredByOffice']);
        $this->assertSame($this->uid['king'], $note['EnteredById']);
        $this->assertSame((string) $this->fixture->value('mundane', 'persona', 'mundane_id = ' . $this->uid['king']), $note['EnteredBy']);

        // An edit after leaving office names the editor as they are now, and leaves Entered By alone.
        $this->assertSame(0, $this->edit('king', $id)['Status']);
        $note = $this->note('king', $id);
        $this->assertSame("$abbr Monarch", $note['EnteredByOffice']);
        $this->assertSame("$abbr authorized editor", $note['EditedByOffice']);
        $this->assertNotEmpty($seat);
    }

    public function test_the_office_matches_the_level_and_falls_back_sensibly(): void
    {
        $parkName = (string) $this->fixture->value('park', 'name', 'park_id = ' . $this->park);
        $abbr     = (string) $this->fixture->value('kingdom', 'abbreviation', 'kingdom_id = ' . $this->kingdom);
        $this->fixture->addSeat($this->kingdom, 0, 'Regent', $this->uid['king']);
        $this->fixture->addSeat($this->kingdom, $this->park, 'Prime Minister', $this->uid['king']);
        $office = fn (string $who, int $level) => $this->note('admin', $this->mustAdd($who, 'n', $level))['EnteredByOffice'];

        $this->assertSame("$parkName Prime Minister", $office('king', self::PARK));
        $this->assertSame("$abbr Regent", $office('king', self::KINGDOM));
        $this->assertSame("$parkName authorized editor", $office('park', self::PARK));
        $this->assertSame('ORK Admin', $office('admin', self::PARK));
        $this->assertSame('ORK Admin', $office('admin', self::ADMIN));
    }

    public function test_the_author_cannot_be_claimed_by_the_client(): void
    {
        $r = $this->add('park', 'n', self::PARK, ['GivenBy' => $this->uid['king'], 'EnteredByOffice' => 'Emperor']);
        $note = $this->note('park', (int) $r['Detail']);
        $this->assertSame($this->uid['park'], $note['EnteredById']);
        $this->assertStringNotContainsString('Emperor', $note['EnteredByOffice']);
    }

    // ---- Close-out, delete, audit, merge -----------------------------------

    public function test_closing_out_your_own_tab_clears_untouched_imports_only(): void
    {
        $this->import('Imported');
        $touched = $this->import('Import an officer edited');
        $this->assertSame(0, $this->edit('park', $touched, ['Note' => 'Touched'])['Status'], 'an import with no date can be edited');
        $this->mustAdd('park', 'shared', self::SHARED);
        $this->mustAdd('park', 'hidden', self::PARK);
        $this->import('Someone else', $this->uid['stranger']);

        $r = (new Player())->ClearNotes($this->request('self'));
        $this->assertSame(0, $r['Status']);
        $this->assertSame(2, $r['Detail'], 'the count leaves out the hidden note');
        $this->assertSame(['Touched', 'shared', 'hidden'], $this->reads('park'));
        $this->assertSame(['Someone else'], $this->reads('stranger', $this->uid['stranger']));
        $this->assertSame(1, $this->lastAudit('ClearNotes')['prior']['count']);
    }

    public function test_an_officer_clears_what_they_may_change(): void
    {
        $this->import('Imported');
        $this->oneOfEach();
        $this->assertSame(0, (new Player())->ClearNotes($this->request('park'))['Detail']);
        $this->assertSame(['kingnote', 'adminnote'], $this->reads('admin'));
    }

    public function test_an_officer_cannot_change_or_delete_notes_about_themselves(): void
    {
        $about = ['MundaneId' => $this->uid['park']];
        $id = (int) $this->add('king', 'Warning', self::SHARED, $about)['Detail'];
        $this->assertNotSame(0, $this->edit('park', $id, $about)['Status']);
        $this->assertNotSame(0, (new Player())->RemoveNote($this->request('park', $about + ['NotesId' => $id]))['Status']);
        (new Player())->ClearNotes($this->request('park', $about));
        $this->assertSame(['Warning'], $this->reads('park', $this->uid['park']));
    }

    public function test_delete_is_soft_and_every_write_is_audited(): void
    {
        $id = $this->mustAdd('park', 'First', self::PARK);
        $added = $this->lastAudit('AddNote');
        $this->assertNull($added['prior']);
        $this->assertSame('First', $added['post']['note']);
        $this->assertSame($this->uid['park'], $added['by']);

        $this->assertSame(0, $this->edit('king', $id, ['Note' => 'Second'])['Status']);
        $edited = $this->lastAudit('EditNote');
        $this->assertSame(['First', 'Second', $this->uid['king']], [$edited['prior']['note'], $edited['post']['note'], $edited['by']]);

        $this->assertSame(0, (new Player())->RemoveNote($this->request('park', ['NotesId' => $id]))['Status']);
        $this->assertSame('Second', $this->lastAudit('RemoveNote')['prior']['note']);
        $this->assertSame([], $this->reads('king'));
        $this->assertSame($this->uid['park'], (int) $this->fixture->value('note', 'deleted_by', 'note_id = ' . $id), 'the row is still there');
    }

    public function test_a_merge_carries_notes_and_authorship_to_the_survivor(): void
    {
        $this->mustAdd('park', 'follows', self::PARK);
        $merged = (new Player())->MergePlayer(['Token' => $this->tokens['admin'], 'FromMundaneId' => $this->player, 'ToMundaneId' => $this->uid['stranger']]);
        $this->assertSame(0, $merged['Status'] ?? null, (string) json_encode($merged));
        $this->assertTrue(Ork3::$Lib->note->mergePlayer($this->uid['park'], $this->uid['newpark']));
        $notes = (new Player())->GetNotes($this->request('king', ['MundaneId' => $this->uid['stranger']]));
        $this->assertSame([['follows', $this->uid['newpark']]], array_map(fn ($n) => [$n['Note'], $n['EnteredById']], $notes));
    }

    public function test_the_backfill_copies_old_notes_once_and_guesses_nothing(): void
    {
        $pdo = $this->fixture->pdo();
        $old = DB_PREFIX . 'mundane_note';
        $pdo->exec("SET SESSION sql_mode = ''");
        $insert = $pdo->prepare("INSERT INTO $old (mundane_id, note, description, given_by, date, date_complete) VALUES (?, ?, 'd', ?, ?, ?)");
        $insert->execute([$this->player, 'imported', '', '1969-12-31', '0000-00-00']);
        $insert->execute([$this->player, 'by officer', (string) $this->uid['park'], '2020-02-03', '2021-02-03']);
        $insert->execute([$this->player, 'by name', 'Sir Somebody', '2020-02-03', '']);
        try {
            $sql = (string) file_get_contents(ORK3_ROOT . '/db-migrations/2026-12-26b-officer-notes-backfill.sql');
            foreach ([1, 2] as $run) {
                foreach (array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $sql)))) as $statement) {
                    $pdo->exec($statement);
                }
            }
            $notes = (new Player())->GetNotes($this->request('self'));
            $this->assertSame([
                ['imported', '', '', '', 'Imported', true, ''],
                ['by officer', '2020-02-03', '2021-02-03', (string) $this->uid['park'], 'Origin not recorded', false, ''],
                ['by name', '2020-02-03', '', 'Sir Somebody', 'Origin not recorded', false, ''],
            ], array_map(fn ($n) => [$n['Note'], $n['Date'], $n['DateComplete'], $n['GivenBy'], $n['Origin'], $n['IsImport'], $n['EnteredByOffice']], $notes));
            $this->assertTrue($this->note('park', $notes[0]['NoteId'])['CanEdit'], 'with no origin, the home park may work on it');
        } finally {
            $pdo->exec("DELETE FROM $old WHERE mundane_id = {$this->player}");
        }
    }
}
