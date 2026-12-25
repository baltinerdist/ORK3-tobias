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
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE mundane_id IN ($ids)");
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "event WHERE name = 'Note Test Coronation'");
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "recommendations WHERE mundane_id IN ($ids)");
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($ids) OR stripped_from IN ($ids)");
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

    // ---- Notes on awards and recommendations -------------------------------

    private function row(string $table, array $fields): int
    {
        $pdo = $this->fixture->pdo();
        $pdo->exec("SET SESSION sql_mode = ''");
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . "$table (`" . implode('`, `', array_keys($fields)) . '`) VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')')
            ->execute(array_values($fields));

        return (int) $pdo->lastInsertId();
    }

    private function award(): int
    {
        return $this->row('awards', ['mundane_id' => $this->player, 'custom_name' => 'Order of Testing', 'rank' => 3, 'date' => '2026-01-01', 'note' => '', 'revocation' => '']);
    }

    private function rec(int $monarchyOnly = 0, array $more = []): int
    {
        return $this->row('recommendations', $more + ['mundane_id' => $this->player, 'kingdomaward_id' => 990001, 'award_id' => 0, 'rank' => 4, 'recommended_by_id' => $this->uid['stranger'], 'date_recommended' => '2026-01-01', 'reason' => 'r', 'monarchy_only' => $monarchyOnly]);
    }

    private function on(string $who, string $type, int $id, ?int $level, string $title = 'n'): array
    {
        return $this->add($who, $title, $level, ['SubjectType' => $type, 'SubjectId' => $id]);
    }

    /** @return list<string>|false titles, or false when there is no panel */
    private function panel(string $who, string $type, int $id): array|false
    {
        $panel = Ork3::$Lib->note->forSubject($this->uid[$who] ?? 0, $type, $id);

        return $panel['Show'] ? array_column($panel['Notes'], 'Note') : false;
    }

    public function test_notes_on_an_award_follow_the_same_levels(): void
    {
        $award = $this->award();
        $this->assertFalse($this->panel('self', 'award', $award), 'no empty section for the player');
        foreach ([['park', self::SHARED, 'shared'], ['park', self::PARK, 'parknote'], ['king', self::KINGDOM, 'kingnote'], ['admin', self::ADMIN, 'adminnote']] as [$who, $level, $title]) {
            $this->assertSame(0, $this->on($who, 'award', $award, $level, $title)['Status']);
        }
        $this->assertSame(['shared'], $this->panel('self', 'award', $award));
        $this->assertSame(['shared', 'parknote'], $this->panel('park', 'award', $award));
        $this->assertSame(['shared', 'parknote', 'kingnote'], $this->panel('king', 'award', $award));
        $this->assertFalse($this->panel('stranger', 'award', $award));
        $this->assertFalse($this->panel('newking', 'award', $award));
        $this->assertFalse($this->panel('anonymous', 'award', $award));
        $this->assertNotSame(0, $this->on('stranger', 'award', $award, self::SHARED)['Status']);
        $this->assertNotSame(0, $this->on('park', 'award', $award, self::KINGDOM)['Status']);
        $this->assertSame(['shared', 'parknote'], $this->reads('park'), 'they are on the Notes tab too');
        $this->assertSame(['Award: Order of Testing 3'], array_unique(array_column((new Player())->GetNotes($this->request('admin')), 'About')));

        $this->move();
        $this->assertSame(['shared', 'parknote'], $this->panel('newpark', 'award', $award));
        $this->assertFalse(Ork3::$Lib->note->forSubject($this->uid['park'], 'award', $award)['CanAdd']);
    }

    public function test_an_award_note_outlives_the_award(): void
    {
        $award = $this->award();
        $this->on('park', 'award', $award, self::PARK, 'why');
        $pdo = $this->fixture->pdo();
        $pdo->exec('UPDATE ' . DB_PREFIX . "awards SET stripped_from = mundane_id, mundane_id = 0, revoked = 1 WHERE awards_id = $award");
        $this->assertSame(['why'], $this->panel('park', 'award', $award), 'revoked');
        $this->assertSame(0, $this->on('park', 'award', $award, self::PARK, 'after')['Status']);
        $pdo->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE awards_id = $award");
        $this->assertFalse($this->panel('park', 'award', $award));
        $note = (new Player())->GetNotes($this->request('park'))[0];
        $this->assertSame(['why', 'Award: Order of Testing 3', true], [$note['Note'], $note['About'], $note['CanEdit']]);
    }

    public function test_a_recommendation_note_is_never_for_the_player(): void
    {
        $rec = $this->rec();
        $this->assertNotSame(0, $this->on('park', 'recommendation', $rec, self::SHARED)['Status']);
        $this->assertSame([1], array_column(Ork3::$Lib->note->forSubject($this->uid['park'], 'recommendation', $rec)['Levels'], 'Level'));
        $r = $this->on('park', 'recommendation', $rec, null, 'hold off');
        $this->assertSame(0, $r['Status']);
        $this->assertSame(self::PARK, $this->note('park', (int) $r['Detail'])['Level'], 'no level sent takes the lowest allowed, not Shared');
        $this->assertNotSame(0, $this->edit('park', (int) $r['Detail'], ['Level' => self::SHARED])['Status']);

        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "note SET level = 0 WHERE note_id = {$r['Detail']}");
        $this->assertSame([], $this->reads('self'), 'not even if the row says shared');
        $this->assertFalse($this->panel('self', 'recommendation', $rec));
        $this->assertFalse($this->panel('stranger', 'recommendation', $rec), 'nor for who recommended them');
    }

    public function test_a_monarchy_only_recommendation_hides_its_notes(): void
    {
        $rec = $this->rec(RecommendationVisibility::LEVEL_KINGDOM);
        $missing = $this->on('park', 'recommendation', 999999999, self::PARK);
        $this->assertSame($missing, $this->on('park', 'recommendation', $rec, self::PARK), 'a hidden recommendation answers as a missing one');
        $this->assertFalse($this->panel('park', 'recommendation', $rec));
        $this->assertSame([2], array_column(Ork3::$Lib->note->forSubject($this->uid['king'], 'recommendation', $rec)['Levels'], 'Level'));

        // A park note written while the recommendation was open is hidden along with it.
        $open = $this->rec(0, ['rank' => 5]);
        $this->assertSame(0, $this->on('park', 'recommendation', $open, self::PARK, 'was open')['Status']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "recommendations SET monarchy_only = 2 WHERE recommendations_id = $open");
        $this->assertSame([], $this->reads('park'));
        $this->assertSame([], Ork3::$Lib->note->recommendationCounts($this->uid['park'], [$open]));
        $this->assertSame(['was open'], $this->reads('king'));
    }

    public function test_recommendations_for_one_honor_share_notes_and_hand_them_to_the_award(): void
    {
        $old   = $this->rec(0, ['deleted_by' => $this->uid['king'], 'resolution' => 'dismissed']);
        $new   = $this->rec();
        $other = $this->rec(0, ['rank' => 9]);
        $this->on('park', 'recommendation', $old, self::PARK, 'dismissed because');
        $this->on('king', 'recommendation', $new, self::KINGDOM, 'ready now');
        $this->assertSame(['dismissed because', 'ready now'], $this->panel('king', 'recommendation', $new));
        $this->assertSame([], $this->panel('king', 'recommendation', $other));
        $counts = fn (string $who) => Ork3::$Lib->note->recommendationCounts($this->uid[$who], [$old, $new, $other]);
        $this->assertEquals([$old => 2, $new => 2], $counts('king'));
        $this->assertEquals([$old => 1, $new => 1], $counts('park'));
        $this->assertSame([], $counts('stranger'));

        $award = $this->award();
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "recommendations SET granted_awards_id = $award, resolution = 'granted' WHERE recommendations_id = $new");
        $this->on('park', 'award', $award, self::PARK, 'given');
        $this->assertSame(['ready now', 'given'], $this->panel('king', 'award', $award));
        $this->assertSame(['given'], $this->panel('park', 'award', $award));
    }

    public function test_a_note_must_be_on_something_of_this_players(): void
    {
        $award = $this->award();
        $this->assertNotSame(0, $this->add('park', 'n', self::PARK, ['MundaneId' => $this->uid['stranger'], 'SubjectType' => 'award', 'SubjectId' => $award])['Status']);
        $this->assertNotSame(0, $this->on('park', 'attendance', 1, self::PARK)['Status']);
        $this->assertNotSame(0, $this->on('park', 'award', 0, self::PARK)['Status']);
        $this->on('park', 'award', $award, self::PARK, 'kept');
        $this->mustAdd('park', 'cleared', self::PARK);
        (new Player())->ClearNotes($this->request('park'));
        $this->assertSame(['kept'], $this->reads('park'), 'clearing the player\'s notes leaves award notes');
    }

    // ---- Notes on attendance -----------------------------------------------

    /** The player signed in at a park; the new park, in the other kingdom, unless told otherwise. */
    private function attended(?int $parkId = null, int $eventId = 0): int
    {
        $parkId ??= $this->newPark;

        return $this->row('attendance', ['mundane_id' => $this->player, 'class_id' => 1, 'date' => '2026-10-03', 'park_id' => $parkId, 'kingdom_id' => $this->fixture->kingdomIdForPark($parkId), 'event_id' => $eventId, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '']);
    }

    private function buttons(string $who, array $ids, bool $checkHome = true): array
    {
        return Ork3::$Lib->note->attendanceButtons($this->uid[$who] ?? 0, $ids, $checkHome);
    }

    public function test_a_visited_park_can_note_its_own_attendance_and_the_note_says_so(): void
    {
        $visit = $this->attended();
        $r = $this->on('newpark', 'attendance', $visit, self::PARK, 'left early');
        $this->assertSame(0, $r['Status'], (string) json_encode($r));
        $note = $this->note('park', (int) $r['Detail']);
        $park = (string) $this->fixture->value('park', 'name', 'park_id = ' . $this->newPark);
        $kingdom = (string) $this->fixture->value('kingdom', 'name', 'kingdom_id = ' . $this->newKingdom);
        $this->assertSame(["$park, $kingdom", "$park authorized editor", "Attendance: 2026-10-03 at $park", false], [$note['Origin'], $note['EnteredByOffice'], $note['About'], $note['CanEdit']]);
        $this->assertTrue($this->note('newpark', (int) $r['Detail'])['CanEdit'], 'who wrote it can change it');

        // The home reads it like any other; the player and outsiders do not.
        $this->assertSame(['left early'], $this->panel('king', 'attendance', $visit));
        $this->assertSame(['left early'], $this->panel('newking', 'attendance', $visit));
        $this->assertFalse($this->panel('self', 'attendance', $visit));
        $this->assertFalse($this->panel('stranger', 'attendance', $visit));
        $this->assertFalse($this->panel('anonymous', 'attendance', $visit));

        // Hosting covers that record only.
        $this->assertNotSame(0, $this->add('newpark', 'n', self::PARK)['Status'], 'not the player');
        $this->assertNotSame(0, $this->on('newpark', 'award', $this->award(), self::PARK)['Status'], 'not their awards');
        $this->assertNotSame(0, $this->on('newpark', 'attendance', $this->attended($this->park), self::PARK)['Status'], 'not attendance elsewhere');
        $this->assertNotSame(0, $this->on('newpark', 'attendance', $visit, self::KINGDOM)['Status'], 'nor above their level');
        $this->assertNotSame(0, $this->on('self', 'attendance', $visit, self::SHARED)['Status']);
        $this->assertNotSame(0, $this->on('stranger', 'attendance', $visit, self::SHARED)['Status']);
    }

    public function test_home_officers_write_attendance_notes_from_home(): void
    {
        $visit = $this->attended();
        $id = (int) $this->on('park', 'attendance', $visit, self::PARK, 'home note')['Detail'];
        $this->assertStringStartsWith((string) $this->fixture->value('park', 'name', 'park_id = ' . $this->park), $this->note('park', $id)['Origin']);
        $this->assertSame([], $this->panel('newpark', 'attendance', $visit), 'the host may add one, and is not shown the home officers\' note');
        $this->assertSame([$visit => 0], $this->buttons('newpark', [$visit]), 'nor told of it');
        $this->on('king', 'attendance', $visit, self::SHARED, 'thanks for travelling');
        $this->assertSame(['thanks for travelling'], $this->panel('self', 'attendance', $visit));
    }

    public function test_attendance_buttons_match_what_the_panel_allows(): void
    {
        $here  = $this->attended($this->park);
        $visit = $this->attended();
        $this->on('king', 'attendance', $here, self::KINGDOM);
        $ids = [$here, $visit];
        $this->assertEquals([$here => 1, $visit => 0], $this->buttons('king', $ids));
        $this->assertEquals([$here => 0, $visit => 0], $this->buttons('park', $ids));
        $this->assertEquals([$here => 0], $this->buttons('park', $ids, false), 'a list of many players serves the host');
        $this->assertEquals([$visit => 0], $this->buttons('newpark', $ids));
        foreach (['self', 'stranger', 'anonymous'] as $who) {
            $this->assertSame([], $this->buttons($who, $ids), $who);
        }
        $this->on('park', 'attendance', $here, self::SHARED);
        $this->assertSame([$here => 1], $this->buttons('self', $ids));
    }

    public function test_an_attendance_note_stays_with_the_player_when_its_record_changes_or_goes(): void
    {
        $event = $this->row('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => 0, 'unit_id' => 0, 'name' => 'Note Test Coronation']);
        $about = 'Attendance: 2026-10-03 at Note Test Coronation';
        $visit = $this->attended($this->park, $event);
        $id = (int) $this->on('park', 'attendance', $visit, self::PARK, 'kept')['Detail'];
        $this->assertSame($about, $this->note('park', $id)['About'], 'an event is named rather than its park');

        // Entered against the wrong person and corrected: the new person does not inherit the note.
        $pdo = $this->fixture->pdo();
        $pdo->exec('UPDATE ' . DB_PREFIX . "attendance SET mundane_id = {$this->uid['stranger']}, date = '2026-10-04' WHERE attendance_id = $visit");
        $this->assertSame([], $this->panel('park', 'attendance', $visit));
        $this->assertSame([$visit => 0], $this->buttons('park', [$visit]));
        $this->assertSame($about, $this->note('park', $id)['About']);

        $r = (new Attendance())->RemoveAttendance(['Token' => $this->tokens['park'], 'AttendanceId' => $visit, 'ParkId' => $this->park, 'EventId' => 0, 'EventCalendarDetailId' => 0]);
        $this->assertSame(0, $r['Status'], (string) json_encode($r));
        $note = $this->note('park', $id);
        $this->assertSame([$about, true], [$note['About'], $note['CanEdit']]);
        $this->assertFalse($this->panel('park', 'attendance', $visit));
    }

    public function test_a_merge_keeps_attendance_notes_even_when_it_drops_the_record(): void
    {
        $dropped = $this->attended();
        $this->on('park', 'attendance', $dropped, self::PARK, 'follows');
        $this->fixture->pdo()->exec("SET SESSION sql_mode = ''");
        $kept = $this->row('attendance', ['mundane_id' => $this->uid['stranger'], 'class_id' => 1, 'date' => '2026-10-03', 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '']);
        $r = (new Player())->MergePlayer(['Token' => $this->tokens['admin'], 'FromMundaneId' => $this->player, 'ToMundaneId' => $this->uid['stranger']]);
        $this->assertSame(0, $r['Status'] ?? null, (string) json_encode($r));
        $this->assertSame(0, $this->fixture->count('attendance', "attendance_id = $dropped"));
        $notes = (new Player())->GetNotes($this->request('park', ['MundaneId' => $this->uid['stranger']]));
        $this->assertSame(['follows'], array_column($notes, 'Note'));
        $this->assertStringStartsWith('Attendance: 2026-10-03 at ', $notes[0]['About']);
        $this->assertSame([], $this->panel('park', 'attendance', $kept), 'it is not moved onto the record that was kept');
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

    public function test_a_merge_stops_when_the_notes_cannot_be_moved(): void
    {
        $this->mustAdd('park', 'stays', self::PARK);
        $pdo = $this->fixture->pdo();
        $pdo->exec('DROP TRIGGER IF EXISTS test_refuse');
        $pdo->exec('CREATE TRIGGER test_refuse BEFORE UPDATE ON ' . DB_PREFIX . "note FOR EACH ROW
                    IF OLD.mundane_id = {$this->player} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF");
        set_error_handler(fn () => true);
        try {
            $r = (new Player())->MergePlayer(['Token' => $this->tokens['admin'], 'FromMundaneId' => $this->player, 'ToMundaneId' => $this->uid['stranger']]);
        } finally {
            restore_error_handler();
            $pdo->exec('DROP TRIGGER test_refuse');
        }
        $this->assertNotSame(0, $r['Status']);
        $this->assertSame(1, $this->fixture->count('mundane', "mundane_id = {$this->player}"), 'the player is still there');
        $this->assertSame(['stays'], $this->reads('park'));
    }

    public function test_the_audit_log_hides_a_merged_accounts_notes(): void
    {
        $this->mustAdd('king', 'about a duplicate', self::KINGDOM);
        $rows = fn () => Ork3::$Lib->dangeraudit->ListAuditLog([
            'Start' => date('Y-m-d', strtotime('-1 day')), 'End' => date('Y-m-d', strtotime('+1 day')), 'Page' => 1, 'PerPage' => 100,
            'EntityId' => $this->player, 'MethodCall' => 'Player::AddNote', 'ViewerId' => $this->uid['admin'],
        ])['rows'];
        $this->assertCount(1, $rows(), 'an admin reads it while it is about someone else');
        $r = (new Player())->MergePlayer(['Token' => $this->tokens['admin'], 'FromMundaneId' => $this->player, 'ToMundaneId' => $this->uid['admin']]);
        $this->assertSame(0, $r['Status'] ?? null, (string) json_encode($r));
        $this->assertCount(0, $rows());
    }

    public function test_the_catch_up_follows_old_notes_changed_before_the_deploy(): void
    {
        $pdo = $this->fixture->pdo();
        $old = DB_PREFIX . 'mundane_note';
        $run = function (string $file) use ($pdo): void {
            $sql = (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(ORK3_ROOT . "/db-migrations/$file.sql"));
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $pdo->exec($statement);
            }
        };
        $pdo->exec("SET SESSION sql_mode = ''");
        try {
            foreach (['deleted', 'edited', 'edited here too', 'same'] as $title) {
                $pdo->exec("INSERT INTO $old (mundane_id, note, description, given_by, date, date_complete) VALUES ({$this->player}, '$title', 'd', '', '2020-02-03', '')");
            }
            $run('2026-12-26b-officer-notes-backfill');
            $pdo->exec("DELETE FROM $old WHERE mundane_id = {$this->player} AND note = 'deleted'");
            $pdo->exec("UPDATE $old SET note = 'corrected' WHERE mundane_id = {$this->player} AND note LIKE 'edited%'");
            $pdo->exec('UPDATE ' . DB_PREFIX . "note SET editor_id = {$this->uid['park']} WHERE mundane_id = {$this->player} AND title = 'edited here too'");
            $run('2026-12-26b-officer-notes-backfill');
            $run('2026-12-31c-notes-suspensions-catch-up');
            $run('2026-12-31c-notes-suspensions-catch-up');
            $this->assertEqualsCanonicalizing(['corrected', 'edited here too', 'same'], $this->reads('park'));
        } finally {
            $pdo->exec("DELETE FROM $old WHERE mundane_id = {$this->player}");
        }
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
