<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Disciplinary records (class.Discipline.php) and suspension history
 * (class.Suspension.php): officers only, never the subject or anyone involved whatever
 * office they hold, and no way out by moving or merging.
 */
final class DisciplineTest extends TestCase
{
    private const PARK    = Discipline::LEVEL_PARK;
    private const KINGDOM = Discipline::LEVEL_KINGDOM;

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
        $this->player     = $this->fixture->addPlayer($this->park, 'subject')['mundane_id'];
        $this->uid        = [
            'subject' => $this->player,
            'other'   => $this->fixture->addPlayer($this->park, 'other')['mundane_id'],
            'park'    => $this->fixture->addParkOfficer($this->park),
            'king'    => $this->fixture->addKingdomOfficer($this->kingdom, $this->park),
            'admin'   => $this->fixture->addOrkAdmin($this->park),
            'newpark' => $this->fixture->addParkOfficer($this->newPark, 'newpark'),
            'newking' => $this->fixture->addKingdomOfficer($this->newKingdom, $this->newPark, 'newking'),
        ];
        foreach ($this->uid as $who => $id) {
            $this->tokens[$who] = $this->fixture->addSession($id);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $pdo = $this->fixture->pdo();
            $p   = DB_PREFIX;
            $ids = implode(',', array_map('intval', $this->uid)) ?: '0';
            foreach (['discipline_entry', 'discipline_involved'] as $table) {
                $pdo->exec("DELETE FROM {$p}$table WHERE discipline_id IN (SELECT discipline_id FROM {$p}discipline WHERE mundane_id IN ($ids))");
            }
            $pdo->exec("DELETE FROM {$p}discipline WHERE mundane_id IN ($ids)");
            $pdo->exec("DELETE FROM {$p}suspension WHERE mundane_id IN ($ids)");
            $pdo->exec("DELETE FROM {$p}danger_audit WHERE by_whom_id IN ($ids)");
            $this->fixture->cleanup();
        }
    }

    // ---- Helpers -----------------------------------------------------------

    private function d(): Discipline
    {
        return Ork3::$Lib->discipline;
    }

    private function fields(array $more = []): array
    {
        return $more + [
            'MundaneId' => $this->player, 'Title' => 'Matter', 'Level' => self::PARK, 'ConductItems' => [6], 'ConductOther' => '',
            'Kind' => 'incident', 'HappenedOn' => '2026-12-01', 'Body' => 'What happened',
        ];
    }

    private function mustCreate(string $who = 'park', array $more = []): int
    {
        $r = $this->d()->create($this->uid[$who], $this->fields($more));
        $this->assertSame(0, $r['Status'], (string) json_encode($r));

        return (int) $r['Detail'];
    }

    /** @return list<string>|null titles, or null when the page is refused */
    private function titles(string $who, ?int $player = null): ?array
    {
        $page = $this->d()->forPlayer($this->uid[$who] ?? 0, $player ?? $this->player);

        return $page === null ? null : array_column($page['Records'], 'Title');
    }

    private function record(string $who): array
    {
        return $this->d()->forPlayer($this->uid[$who], $this->player)['Records'][0];
    }

    private function move(int $park, int $kingdom): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET park_id = $park, kingdom_id = $kingdom WHERE mundane_id = {$this->player}");
    }

    private function suspend(array $more = [], ?int $player = null): void
    {
        (new Player())->SetPlayerSuspension($more + [
            'Token' => $this->tokens['king'], 'MundaneId' => $player ?? $this->player, 'Suspended' => 1, 'SuspendedById' => $this->uid['king'],
            'SuspendedAt' => '2026-12-01', 'SuspendedUntil' => '2099-01-01', 'Suspension' => 'Public words', 'SuspensionPropagates' => 1,
        ]);
    }

    private function history(?int $player = null): array
    {
        return Ork3::$Lib->suspension->history($player ?? $this->player);
    }

    // ---- Who sees it -------------------------------------------------------

    public function test_each_level_is_read_by_its_officers_and_no_one_else(): void
    {
        $this->mustCreate('park', ['Title' => 'p']);
        $this->mustCreate('king', ['Title' => 'k', 'Level' => self::KINGDOM]);
        $this->assertSame(['p'], $this->titles('park'));
        foreach (['king', 'admin'] as $who) {
            $this->assertSame(['k', 'p'], $this->titles($who), $who);
        }
        foreach (['subject', 'other', 'newpark', 'newking', 'nobody'] as $who) {
            $this->assertNull($this->titles($who), $who);
            $this->assertSame(['Show' => false, 'Count' => 0], $this->d()->access($this->uid[$who] ?? 0, $this->player), $who);
        }
        $this->assertNotSame(0, $this->d()->create($this->uid['park'], $this->fields(['Level' => self::KINGDOM]))['Status']);
        $this->assertNotSame(0, $this->d()->create($this->uid['newking'], $this->fields())['Status']);
    }

    public function test_the_subject_never_sees_it_whatever_office_they_hold(): void
    {
        foreach (['king', 'admin'] as $who) {
            $id = $this->mustCreate($who === 'king' ? 'admin' : 'king', ['MundaneId' => $this->uid[$who]]);
            $this->assertNull($this->titles($who, $this->uid[$who]), $who);
            $this->assertSame(['Show' => false, 'Count' => 0], $this->d()->access($this->uid[$who], $this->uid[$who]));
            $this->assertSame(0, $this->d()->playerOf($this->uid[$who], $id));
            $this->assertNotContains($id, array_column($this->d()->forPlace($this->uid[$who], $this->kingdom, 0)['Records'], 'DisciplineId'));
            $missing = $this->d()->remove($this->uid[$who], ['DisciplineId' => 2147480000, 'Reason' => 'x']);
            $this->assertSame($missing, $this->d()->remove($this->uid[$who], ['DisciplineId' => $id, 'Reason' => 'x']), 'answered as if it did not exist');
        }
        $this->assertNotSame(0, $this->d()->create($this->uid['king'], $this->fields(['MundaneId' => $this->uid['king']]))['Status']);
    }

    public function test_someone_involved_stays_blocked_when_reading_who_is_involved_fails(): void
    {
        $id = $this->mustCreate('king', ['Involved' => [$this->uid['park']]]);
        $d  = $this->d();
        $db = $d->db;
        $d->db = new class ($db) {
            public int $failed = 0;

            public function __construct(private readonly object $real)
            {
            }

            public function DataSet(string $sql): object|false
            {
                if (str_starts_with($sql, 'SELECT i.discipline_id')) {
                    $this->failed++;

                    return false;
                }

                return $this->real->DataSet($sql);
            }

            public function __call(string $name, array $args): mixed
            {
                return $this->real->$name(...$args);
            }

            public function __set(string $name, mixed $value): void
            {
                $this->real->$name = $value;
            }
        };
        try {
            $this->assertSame(['Matter'], $this->titles('king'), 'control: others still see it');
            $this->assertSame(1, $d->db->failed);
            $this->assertSame([], $this->titles('park'));
            $this->assertNotSame(0, $d->addEntry($this->uid['park'], ['DisciplineId' => $id, 'Kind' => 'note', 'Body' => 'x'])['Status']);
        } finally {
            $d->db = $db;
        }
    }

    public function test_someone_involved_is_blocked_whatever_office_they_hold(): void
    {
        $id = $this->mustCreate('park', ['Involved' => [$this->uid['king'], $this->uid['admin']]]);
        foreach (['king', 'admin'] as $who) {
            $this->assertSame([], $this->titles($who), 'the same page as for a player with no records');
            $this->assertSame(['Show' => true, 'Count' => 0], $this->d()->access($this->uid[$who], $this->player));
            $this->assertSame([], $this->d()->forPlace($this->uid[$who], $this->kingdom, 0)['Records']);
            foreach (['addEntry', 'update', 'involve', 'remove'] as $write) {
                $request = $this->fields(['DisciplineId' => $id, 'Reason' => 'x', 'InvolvedId' => $this->uid[$who], 'Remove' => 1, 'RecordStatus' => 'closed']);
                $this->assertSame($this->d()->$write($this->uid[$who], ['DisciplineId' => 2147480000] + $request), $this->d()->$write($this->uid[$who], $request), "$who $write");
            }
        }
        $this->assertSame(['Matter'], $this->titles('park'));
    }

    public function test_naming_someone_later_blocks_them_and_only_a_kingdom_undoes_it(): void
    {
        $id = $this->mustCreate('king');
        $this->assertNotSame(0, $this->d()->involve($this->uid['king'], ['DisciplineId' => $id, 'InvolvedId' => $this->uid['king']])['Status'], 'not yourself');
        $this->assertNotSame(0, $this->d()->involve($this->uid['king'], ['DisciplineId' => $id, 'InvolvedId' => $this->player])['Status'], 'not the subject');
        $this->assertSame(0, $this->d()->involve($this->uid['king'], ['DisciplineId' => $id, 'InvolvedId' => $this->uid['park']])['Status']);
        $this->assertSame([], $this->titles('park'));
        $this->assertSame(0, $this->d()->involve($this->uid['king'], ['DisciplineId' => $id, 'InvolvedId' => $this->uid['other']])['Status']);
        $undo = ['DisciplineId' => $id, 'InvolvedId' => $this->uid['park'], 'Remove' => 1];
        $this->assertSame(0, $this->d()->involve($this->uid['king'], $undo)['Status']);
        $this->assertSame(['Matter'], $this->titles('park'));
        $this->assertNotSame(0, $this->d()->involve($this->uid['park'], ['InvolvedId' => $this->uid['other']] + $undo)['Status']);
        $this->assertSame(['incident', 'change', 'change', 'change'], array_column($this->record('king')['Entries'], 'Kind'));
    }

    // ---- Moving, writing, removing -----------------------------------------

    public function test_it_follows_a_move_in_full_and_the_old_officers_keep_it(): void
    {
        $id = $this->mustCreate('park', ['Title' => 'p']);
        $this->mustCreate('king', ['Title' => 'k', 'Level' => self::KINGDOM]);
        $this->move($this->newPark, $this->newKingdom);
        $this->assertSame(['p'], $this->titles('newpark'));
        $this->assertSame(['p'], $this->titles('park'));
        $this->assertSame(['k', 'p'], $this->titles('newking'));
        $this->assertSame(['k', 'p'], $this->titles('king'));
        $this->assertSame(['p'], array_column($this->d()->forPlace($this->uid['newpark'], 0, $this->newPark)['Records'], 'Title'));
        $this->assertSame(0, $this->d()->addEntry($this->uid['newpark'], $this->fields(['DisciplineId' => $id]))['Status']);
        foreach (['newpark', 'newking'] as $who) {
            $this->assertNotSame(0, $this->d()->update($this->uid[$who], ['DisciplineId' => $id, 'RecordStatus' => 'closed'])['Status'], $who);
            $this->assertNotSame(0, $this->d()->remove($this->uid[$who], ['DisciplineId' => $id, 'Reason' => 'x'])['Status'], $who);
        }
        $this->assertNotSame(0, $this->d()->create($this->uid['king'], $this->fields())['Status'], 'no longer their player');
        $this->assertSame(0, $this->d()->remove($this->uid['king'], ['DisciplineId' => $id, 'Reason' => 'x'])['Status']);
    }

    public function test_only_the_kingdom_removes_with_a_reason_and_the_log_keeps_the_text(): void
    {
        $id = $this->mustCreate('park', ['Involved' => [$this->uid['other']]]);
        $this->assertNotSame(0, $this->d()->remove($this->uid['park'], ['DisciplineId' => $id, 'Reason' => 'x'])['Status']);
        $this->assertNotSame(0, $this->d()->remove($this->uid['king'], ['DisciplineId' => $id, 'Reason' => ' '])['Status']);
        $this->assertSame(0, $this->d()->remove($this->uid['king'], ['DisciplineId' => $id, 'Reason' => 'Unfounded'])['Status']);
        $this->assertSame([], $this->titles('king'));
        $log = $this->fixture->value('danger_audit', 'prior_state', "method_call = 'Discipline::Remove' AND entity_id = $id");
        $this->assertStringContainsString('What happened', (string) $log);
        $this->assertSame($this->uid['king'], (int) $this->fixture->value('danger_audit', 'by_whom_id', "method_call = 'Discipline::Remove' AND entity_id = $id"), 'who removed it');

        $seen = fn (int $viewer) => Ork3::$Lib->dangeraudit->ListAuditLog(['ViewerId' => $viewer, 'EntityType' => 'Discipline', 'EntityId' => $id])['rows'];
        $this->assertCount(2, $seen($this->uid['admin']));
        $this->assertCount(0, $seen($this->player), 'the subject');
        $this->assertCount(0, $seen($this->uid['other']), 'someone involved');
    }

    public function test_changes_are_written_into_the_record_under_the_office_held(): void
    {
        $id = $this->mustCreate('park');
        $this->assertSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $id, 'RecordStatus' => 'closed'])['Status']);
        $this->assertNotSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $id, 'Level' => self::KINGDOM])['Status']);
        $this->assertSame(0, $this->d()->update($this->uid['king'], ['DisciplineId' => $id, 'Level' => self::KINGDOM])['Status']);
        $this->assertSame([], $this->titles('park'));
        $record = $this->record('king');
        $this->assertSame(['What happened', 'Closed the record.', 'Changed who can see this to: Kingdom officers only.'], array_column($record['Entries'], 'Body'));
        $this->assertSame('closed', $record['Status']);
        $this->assertNotSame('', $record['Entries'][0]['Office']);
    }

    // ---- Code of Conduct ---------------------------------------------------

    public function test_a_record_cites_the_code_or_says_what_else(): void
    {
        foreach ([[], ['ConductItems' => [8]], ['ConductItems' => [1, 0]], ['ConductOther' => '  ']] as $bad) {
            $this->assertNotSame(0, $this->d()->create($this->uid['park'], $this->fields($bad + ['ConductItems' => []]))['Status'], (string) json_encode($bad));
        }
        $id   = $this->mustCreate('park', ['ConductItems' => ['6', '1'], 'ConductOther' => 'Kingdom alcohol policy']);
        $code = CodeOfConduct::version();
        $this->assertCount(7, $code['Items']);
        $this->assertSame(
            ['Source' => $code['Source'], 'Items' => [1 => $code['Items'][1], 6 => $code['Items'][6]], 'Short' => [1 => $code['Short'][1], 6 => $code['Short'][6]], 'Other' => 'Kingdom alcohol policy'],
            $this->record('park')['Conduct']
        );
        $this->assertSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $id, 'ConductItems' => [3], 'ConductOther' => ''])['Status']);
        $record = $this->record('park');
        $this->assertSame([3], array_keys($record['Conduct']['Items']));
        $this->assertSame('Changed the Code of Conduct items from item 1, 6 and other (Kingdom alcohol policy) to item 3.', end($record['Entries'])['Body']);
        $this->assertNotSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $id, 'ConductOther' => ''])['Status'], 'cannot end up citing nothing');
    }

    // ---- Suspensions -------------------------------------------------------

    public function test_a_suspension_keeps_its_history_when_edited_lifted_and_expired(): void
    {
        $this->suspend();
        $this->suspend(['Suspension' => 'Reworded']);
        $this->assertCount(1, $this->history(), 'an edit is the same suspension');
        $this->assertSame(['Reworded', '2026-12-01', '2099-01-01', ''], array_map(fn ($k) => $this->history()[0][$k], ['Reason', 'StartedOn', 'PlannedUntil', 'EndedHow']));
        $this->suspend(['Suspended' => 0]);
        $this->assertSame(['Reworded', 'lifted'], [$this->history()[0]['Reason'], $this->history()[0]['EndedHow']]);
        $this->suspend(['Suspension' => 'Second']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET suspended_until = '2026-12-02' WHERE mundane_id = {$this->player}");
        Ork3::$Lib->suspension->expire();
        $this->assertSame([['Second', 'expired', '2026-12-02'], ['Reworded', 'lifted']], [array_map(fn ($k) => $this->history()[0][$k], ['Reason', 'EndedHow', 'EndedOn']), [$this->history()[1]['Reason'], $this->history()[1]['EndedHow']]]);
        $this->assertSame(0, (int) $this->fixture->value('mundane', 'suspended', "mundane_id = {$this->player}"));
    }

    private function cites(string $who = 'king', ?int $player = null): ?array
    {
        return $this->d()->suspensionCites($this->uid[$who] ?? 0, $player ?? $this->player);
    }

    private function said(array $cites): array
    {
        return array_map(fn ($c) => ['items' => $c['items'], 'other' => $c['other']], array_diff_key($cites, ['running' => 1]));
    }

    /** How the form names an officer. */
    private function seat(string $who, string $role, string $body = 'kingdom'): string
    {
        return $body . ':' . ($body === 'park' ? $this->park : $this->kingdom) . ":$role:" . $this->uid[$who];
    }

    private function setSuspension(string $who, int $player, ?array $conduct, array $more = []): ?array
    {
        return (new Player())->SetPlayerSuspension($more + [
            'Token' => $this->tokens[$who], 'MundaneId' => $player, 'Suspended' => 1, 'SuspendedById' => $this->uid['king'],
            'SuspendedAt' => '2026-12-01', 'SuspendedUntil' => '2099-01-01', 'Suspension' => 'Public words',
        ] + ($conduct === null ? [] : ['Cites' => $conduct + ['AuthorityBodies' => ['board']]]));
    }

    public function test_an_indefinite_suspension_saves_whatever_the_database_mode(): void
    {
        global $DB;
        foreach (['', 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE'] as $sql) {
            $DB->Clear();
            $DB->Execute("SET SESSION sql_mode = '$sql'");
            try {
                foreach (['2099-01-01', ''] as $until) {
                    $this->assertNull($this->setSuspension('king', $this->player, ['ConductItems' => ['1']], ['SuspendedUntil' => $until, 'Suspension' => '']), "mode '$sql', until '$until'");
                    $this->assertSame($until, (string) $this->fixture->value('mundane', 'suspended_until', "mundane_id = {$this->player}"));
                    $this->assertSame($until, $this->history()[0]['PlannedUntil']);
                }
                $this->assertNull($this->setSuspension('king', $this->player, null, ['Suspended' => 0]));
            } finally {
                $DB->Clear();
                $DB->Execute("SET SESSION sql_mode = ''");
                $DB->Clear();
            }
        }
    }

    public function test_the_suspension_form_must_cite_the_code_and_edits_keep_or_change_it(): void
    {
        $none = ['ConductItems' => [], 'ConductOther' => ''];
        $this->assertNotSame(0, $this->setSuspension('king', $this->player, $none)['Status']);
        $this->assertSame(0, (int) $this->fixture->value('mundane', 'suspended', "mundane_id = {$this->player}"), 'a refusal saves nothing');
        $this->assertNull($this->setSuspension('king', $this->player, ['ConductItems' => ['3', '1'], 'ConductOther' => 'SECRET-RULE']));
        $this->assertSame(['conduct' => ['items' => ['1', '3'], 'other' => 'SECRET-RULE'], 'authority' => ['items' => ['board'], 'other' => '']], $this->said($this->cites()));
        $this->assertNotSame(0, $this->setSuspension('king', $this->player, $none)['Status'], 'cannot be blanked');
        $this->assertNull($this->setSuspension('king', $this->player, null), 'a caller that does not send them leaves them');
        $this->assertSame(['1', '3'], $this->cites()['conduct']['items']);
        $this->assertNull($this->setSuspension('king', $this->player, ['ConductItems' => [6], 'ConductOther' => '']));
        $this->assertSame(['items' => ['6'], 'other' => ''], $this->cites()['conduct']);
        $this->suspend(['Suspended' => 0, 'Cites' => $none]);
        $this->assertSame(['lifted', [6]], [$this->history()[0]['EndedHow'], array_keys($this->history()[0]['Conduct']['Items'])], 'kept in the history');

        $this->suspend(['Suspension' => 'from before items were asked for']);
        $this->assertNull($this->setSuspension('king', $this->player, $none), 'an old one can be edited without inventing a reason');
    }

    public function test_suspension_items_are_never_shown_to_the_player_or_the_public(): void
    {
        foreach (['king', 'admin'] as $subject) {
            $by = $subject === 'king' ? 'admin' : 'king';
            $id = $this->uid[$subject];
            $this->assertNull($this->setSuspension($by, $id, ['ConductItems' => [3], 'ConductOther' => 'SECRET-RULE', 'AuthorityOther' => 'SECRET-BODY']));
            $this->assertNull($this->cites($subject, $id));
            $this->assertNull($this->setSuspension($subject, $id, ['ConductItems' => [5], 'ConductOther' => '']), 'saved as if there were no such field');
            $this->assertSame(['items' => ['3'], 'other' => 'SECRET-RULE'], $this->cites($by, $id)['conduct']);
            $this->assertSame(['items' => ['board'], 'other' => 'SECRET-BODY'], $this->said($this->cites($by, $id))['authority']);
        }
        foreach (['park', 'other', 'newking', 'nobody'] as $who) {
            $this->assertNull($this->cites($who, $this->uid['king']), $who);
        }
        $log = fn (string $who) => (string) json_encode(Ork3::$Lib->dangeraudit->ListAuditLog(['ViewerId' => $this->uid[$who], 'PerPage' => 500])['rows']);
        $pdo = $this->fixture->pdo();
        $this->assertStringContainsString('SECRET-RULE', $log('other'));
        $pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Suspension' AND by_whom_id IN (" . implode(',', $this->uid) . ") AND entity_id NOT IN (SELECT suspension_id FROM " . DB_PREFIX . "suspension WHERE mundane_id = {$this->uid['admin']})");
        $this->assertStringNotContainsString('SECRET', $log('admin'));
        $public = [(new Player())->GetPlayer(['Token' => $this->tokens['admin'], 'MundaneId' => $this->uid['admin']]),
            (new Report())->GetPlayerRoster(['Token' => $this->tokens['admin'], 'Type' => AUTH_KINGDOM, 'Id' => $this->kingdom, 'Suspended' => true])];
        $this->assertStringContainsString('Public words', (string) json_encode($public));
        $this->assertDoesNotMatchRegularExpression('/SECRET|uthority_|Cites/', (string) json_encode($public));
    }

    public function test_a_suspension_must_say_who_conducted_it(): void
    {
        $code = ['ConductItems' => [1], 'ConductOther' => ''];
        foreach ([[], ['mob'], [['park']]] as $bad) {
            $this->assertNotSame(0, $this->setSuspension('king', $this->player, ['AuthorityBodies' => $bad] + $code)['Status'], (string) json_encode($bad));
        }
        $this->assertSame(0, (int) $this->fixture->value('mundane', 'suspended', "mundane_id = {$this->player}"));
        $this->assertNull($this->setSuspension('king', $this->player, ['AuthorityBodies' => ['board', 'committee', 'althing'], 'AuthorityOther' => 'Event staff'] + $code));
        $this->assertSame('Vote of the Althing; Board of Directors; Disciplinary Committee; Event staff', DisciplinaryAuthority::label($this->history()[0]['Authority']));
        $this->assertNotSame(0, $this->setSuspension('king', $this->player, ['AuthorityBodies' => []] + $code)['Status'], 'cannot be blanked');

        $old = $this->uid['other'];
        $this->suspend([], $old);
        $this->assertNull($this->setSuspension('king', $old, ['AuthorityBodies' => []] + $code), 'one from before it was asked for');
        $this->assertSame([[1], ''], [array_keys($this->history($old)[0]['Conduct']['Items']), DisciplinaryAuthority::label($this->history($old)[0]['Authority'])]);
    }

    public function test_a_record_needs_an_authority_only_when_its_suspension_has_none(): void
    {
        $this->mustCreate('park', ['Title' => 'no suspension']);
        $this->suspend();
        $link = ['SuspensionId' => $this->history()[0]['SuspensionId']];
        $this->assertNotSame(0, $this->d()->create($this->uid['park'], $this->fields($link))['Status']);
        $id = $this->mustCreate('park', $link + ['AuthorityBodies' => ['committee']]);
        $this->assertSame('Disciplinary Committee', DisciplinaryAuthority::label($this->record('park')['Authority']));
        $this->assertNotSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $id, 'AuthorityOther' => ''])['Status']);
        $this->assertSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $id, 'AuthorityBodies' => ['althing', 'board']])['Status']);
        $this->assertSame('Changed the Disciplinary Authority from Disciplinary Committee to Vote of the Althing; Board of Directors.', array_slice($this->record('park')['Entries'], -1)[0]['Body']);
        $this->assertSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $id, 'RecordStatus' => 'closed'])['Status']);

        $bare = $this->mustCreate('park', ['Title' => 'linked later']);
        $this->assertNotSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $bare] + $link)['Status']);
        $this->assertNull($this->setSuspension('king', $this->player, ['ConductItems' => [1]]));
        $this->assertSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $bare] + $link)['Status'], 'the suspension says it');
    }

    public function test_the_officers_who_acted_are_kept_as_they_were(): void
    {
        $code  = ['ConductItems' => [1], 'ConductOther' => ''];
        $picks = [$this->seat('king', 'Monarch'), $this->seat('other', 'Prime Minister')];
        $abbr  = (string) ($this->fixture->value('kingdom', 'abbreviation', "kingdom_id = {$this->kingdom}") ?: $this->fixture->value('kingdom', 'name', "kingdom_id = {$this->kingdom}"));
        $name  = fn (string $who) => (string) $this->fixture->value('mundane', 'persona', "mundane_id = {$this->uid[$who]}");
        $bad   = [
            'nobody' => [], 'the player' => [$this->seat('subject', 'Monarch')], 'no such office' => [$this->seat('king', 'Emperor')],
            'elsewhere' => ["kingdom:{$this->newKingdom}:Monarch:{$this->uid['king']}"], 'no such player' => ["kingdom:{$this->kingdom}:Monarch:2000000000"],
            'junk' => ['kingdom'], 'another body' => [$this->seat('park', 'Monarch', 'park')],
        ];
        foreach ($bad as $why => $officers) {
            $this->assertNotSame(0, $this->setSuspension('king', $this->player, ['AuthorityBodies' => ['kingdom'], 'AuthorityOfficers' => $officers] + $code)['Status'], $why);
        }
        $this->assertNull($this->setSuspension('king', $this->player, ['AuthorityBodies' => ['kingdom'], 'AuthorityOfficers' => $picks] + $code));
        $was = "Kingdom officers: {$name('king')} ($abbr Monarch), {$name('other')} ($abbr Prime Minister)";
        $now = fn () => DisciplinaryAuthority::label($this->history()[0]['Authority']);
        $this->assertSame($was, $now());

        // They take new names and leave office, and someone edits the suspension afterwards.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET persona = 'Renamed' WHERE mundane_id IN ({$this->uid['king']}, {$this->uid['other']})");
        $form = $this->cites()['authority'];
        $this->assertSame($picks, array_column($form['officers'], 'value'));
        $this->assertStringNotContainsString('Renamed', (string) json_encode($form['officers']));
        $this->assertNull($this->setSuspension('king', $this->player, ['AuthorityBodies' => ['kingdom', 'althing'], 'AuthorityOfficers' => $picks] + $code));
        $this->assertSame("$was; Vote of the Althing", $now());

        // A merged account keeps its place in the list, and the name it had.
        $this->assertTrue(Ork3::$Lib->suspension->mergePlayer($this->uid['other'], $this->uid['admin']));
        $this->assertSame([$this->uid['king'], $this->uid['admin']], array_column($this->history()[0]['Authority']['Officers'], 'MundaneId'));
        $this->assertSame("$was; Vote of the Althing", $now());
    }

    public function test_the_form_offers_who_is_in_office_but_never_the_player(): void
    {
        $offered = fn () => array_column($this->cites()['authority']['seats'], 'value');
        $seat    = 'INSERT INTO ' . DB_PREFIX . 'officer (kingdom_id, park_id, mundane_id, role, `system`, authorization_id) VALUES ';
        $this->fixture->pdo()->exec($seat . "({$this->kingdom}, 0, {$this->uid['king']}, 'Regent', 0, 0), ({$this->kingdom}, {$this->park}, {$this->uid['park']}, 'GMR', 0, 0), ({$this->kingdom}, 0, {$this->player}, 'Champion', 0, 0)");
        try {
            $this->assertContains($this->seat('king', 'Regent'), $offered());
            $this->assertContains($this->seat('park', 'GMR', 'park'), $offered());
            $this->assertStringNotContainsString(":{$this->player}\"", (string) json_encode($offered()));
            $this->assertNull($this->cites('subject'));
        } finally {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'officer WHERE mundane_id IN (' . implode(',', $this->uid) . ')');
        }
        $id = $this->mustCreate('park', ['AuthorityBodies' => ['park'], 'AuthorityOfficers' => [$this->seat('park', 'GMR', 'park')]]);
        $this->move($this->newPark, $this->newKingdom);
        $places = array_column($this->record('king')['Form']['places'], 'value');
        $this->assertContains("park:{$this->park}", $places, 'where the record was opened');
        $this->assertContains("park:{$this->newPark}", $places);
        $this->assertSame(0, $this->d()->update($this->uid['king'], ['DisciplineId' => $id, 'AuthorityBodies' => ['park', 'kingdom'],
            'AuthorityOfficers' => [$this->seat('park', 'GMR', 'park'), $this->seat('king', 'Monarch')]])['Status']);
    }

    public function test_a_record_links_only_to_its_own_players_suspension(): void
    {
        $this->suspend();
        $this->suspend([], $this->uid['other']);
        $theirs = $this->history($this->uid['other'])[0]['SuspensionId'];
        $this->assertNotSame(0, $this->d()->create($this->uid['park'], $this->fields(['SuspensionId' => $theirs]))['Status']);
        $own = $this->history()[0]['SuspensionId'];
        $this->mustCreate('park', ['SuspensionId' => $own, 'AuthorityBodies' => ['board']]);
        $this->assertSame($own, $this->record('park')['SuspensionId']);
        $this->suspend(['Suspended' => 0]);
        $this->assertSame($own, $this->record('park')['SuspensionId'], 'the link outlives the suspension');
    }

    public function test_a_merge_is_no_way_out_of_a_record_or_a_suspension(): void
    {
        $this->mustCreate('park');
        $elsewhere = $this->mustCreate('king', ['Title' => 'about another', 'MundaneId' => $this->uid['park'], 'Involved' => [$this->player]]);
        $this->suspend();
        $to = $this->uid['other'];
        $r  = (new Player())->MergePlayer(['Token' => $this->tokens['admin'], 'FromMundaneId' => $this->player, 'ToMundaneId' => $to]);
        $this->assertSame(0, $r['Status'] ?? null, (string) json_encode($r));
        $this->assertSame(['Matter'], $this->titles('park', $to));
        $this->assertSame(1, $this->fixture->count('discipline_involved', "discipline_id = $elsewhere AND mundane_id = $to"));
        $this->assertSame(1, (int) $this->fixture->value('mundane', 'suspended', "mundane_id = $to"));
        $this->assertSame('Public words', $this->fixture->value('mundane', 'suspension', "mundane_id = $to"));
        $this->assertSame([''], array_column($this->history($to), 'EndedHow'), 'still running');
    }

    public function test_the_backfill_opens_one_row_for_each_current_suspension(): void
    {
        $this->suspend();
        $pdo = $this->fixture->pdo();
        $sql = (string) file_get_contents(__DIR__ . '/../../db-migrations/2026-12-29b-suspension-history-backfill.sql');
        $pdo->exec('DELETE FROM ' . DB_PREFIX . "suspension WHERE mundane_id = {$this->player}");
        $pdo->exec($sql);
        $pdo->exec($sql);
        $this->assertSame(['Public words'], array_column($this->history(), 'Reason'));
    }

    /** Refuse writes to rows of $table that match $when for as long as $work runs. */
    private function refusing(string $event, string $table, string $when, callable $work): mixed
    {
        $pdo = $this->fixture->pdo();
        $pdo->exec('DROP TRIGGER IF EXISTS test_refuse');
        $pdo->exec("CREATE TRIGGER test_refuse BEFORE $event ON " . DB_PREFIX . "$table FOR EACH ROW
                    IF $when THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF");
        set_error_handler(fn () => true);
        try {
            return $work();
        } finally {
            restore_error_handler();
            $pdo->exec('DROP TRIGGER test_refuse');
        }
    }

    public function test_a_change_is_saved_with_its_history_entry_or_not_at_all(): void
    {
        $id = $this->mustCreate('king', ['Level' => self::KINGDOM, 'Involved' => [$this->uid['other']]]);
        $this->refusing('INSERT', 'discipline_entry', "NEW.discipline_id = $id", function () use ($id) {
            $this->assertNotSame(0, $this->d()->update($this->uid['king'], ['DisciplineId' => $id, 'RecordStatus' => 'closed'])['Status']);
            $this->assertNotSame(0, $this->d()->involve($this->uid['king'], ['DisciplineId' => $id, 'InvolvedId' => $this->uid['other'], 'Remove' => 1])['Status']);
            $this->assertNotSame(0, $this->d()->involve($this->uid['king'], ['DisciplineId' => $id, 'InvolvedId' => $this->uid['newpark']])['Status']);
        });
        $this->assertSame('open', $this->record('king')['Status']);
        $this->assertSame([$this->uid['other']], array_keys($this->record('king')['Involved']));
        $this->assertCount(1, $this->record('king')['Entries']);
        $this->assertSame(0, $this->d()->update($this->uid['king'], ['DisciplineId' => $id, 'RecordStatus' => 'closed'])['Status'], 'and works again after');
        $this->assertSame('closed', $this->record('king')['Status']);
    }

    public function test_a_suspension_and_its_history_are_saved_together_or_not_at_all(): void
    {
        $suspended = fn () => (int) $this->fixture->value('mundane', 'suspended', "mundane_id = {$this->player}");
        $mine      = "NEW.mundane_id = {$this->player}";
        $cites     = ['ConductItems' => [1]];

        $r = $this->refusing('INSERT', 'suspension', $mine, fn () => $this->setSuspension('king', $this->player, $cites));
        $this->assertNotSame(0, $r['Status']);
        $this->assertSame([0, []], [$suspended(), $this->history()]);

        $this->assertNull($this->setSuspension('king', $this->player, $cites));
        $r = $this->refusing('UPDATE', 'suspension', $mine, fn () => $this->setSuspension('king', $this->player, null, ['Suspended' => 0]));
        $this->assertNotSame(0, $r['Status'], 'a lift that is not in the history is not reported as done');
        $this->assertSame([1, ''], [$suspended(), $this->history()[0]['EndedHow']]);

        // One that runs out keeps its end date until the history is written, so a later run can finish.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET suspended_until = '2026-12-02' WHERE mundane_id = {$this->player}");
        $this->assertFalse($this->refusing('UPDATE', 'suspension', $mine, fn () => Ork3::$Lib->suspension->expire()));
        $this->assertSame([1, ''], [$suspended(), $this->history()[0]['EndedHow']]);
        $this->assertTrue(Ork3::$Lib->suspension->expire());
        $this->assertSame([0, 'expired'], [$suspended(), $this->history()[0]['EndedHow']]);
    }

    public function test_a_suspension_that_ran_out_is_not_shown_as_active_or_offered_again(): void
    {
        $this->assertNull($this->setSuspension('king', $this->player, ['ConductItems' => [1]]));
        $this->assertTrue($this->cites()['running']);
        $over = fn () => $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET suspended_until = '2026-12-02' WHERE mundane_id = {$this->player}");
        $over();
        $this->assertSame(['expired', '2026-12-02'], array_map(fn ($k) => $this->d()->forPlayer($this->uid['king'], $this->player)['Suspensions'][0][$k], ['EndedHow', 'EndedOn']));

        $this->assertNull($this->setSuspension('king', $this->player, ['ConductItems' => [2]]));
        $over();
        $cites = $this->cites();
        $this->assertSame([false, [], []], [$cites['running'], $cites['conduct']['items'], $cites['authority']['items']]);
    }

    public function test_a_players_page_is_a_log_by_date_with_open_records_first(): void
    {
        $this->mustCreate('park', ['Title' => 'newer', 'HappenedOn' => '2026-11-20']);
        $older = $this->mustCreate('park', ['Title' => 'older', 'HappenedOn' => '2026-10-05', 'Body' => 'second']);
        $done  = $this->mustCreate('park', ['Title' => 'done', 'HappenedOn' => '2026-12-01']);
        $this->assertSame(0, $this->d()->update($this->uid['park'], ['DisciplineId' => $done, 'RecordStatus' => 'closed'])['Status']);
        $this->assertSame(0, $this->d()->addEntry($this->uid['park'], ['DisciplineId' => $older, 'Kind' => 'incident', 'HappenedOn' => '2026-10-01', 'Body' => 'first'])['Status']);
        $records = $this->d()->forPlayer($this->uid['park'], $this->player)['Records'];
        $this->assertSame(['newer' => '2026-11-20', 'older' => '2026-10-01', 'done' => '2026-12-01'], array_column($records, 'Date', 'Title'));
        $this->assertSame(['first', 'second'], array_column($records[1]['Entries'], 'Body'));
    }

    public function test_who_conducted_it_comes_from_the_suspension_if_need_be(): void
    {
        $this->assertNull($this->setSuspension('king', $this->player, ['ConductItems' => [1]]));
        $this->mustCreate('park', ['Title' => 'linked', 'SuspensionId' => $this->history()[0]['SuspensionId']]);
        $this->mustCreate('park', ['Title' => 'its own', 'AuthorityBodies' => ['althing']]);
        $this->mustCreate('park', ['Title' => 'neither']);
        foreach ([$this->d()->forPlace($this->uid['park'], 0, $this->park), $this->d()->forPlayer($this->uid['park'], $this->player)] as $seen) {
            $labels = array_column($seen['Records'], 'AuthorityLabel', 'Title');
            $this->assertSame(['Board of Directors', 'Vote of the Althing', ''], [$labels['linked'], $labels['its own'], $labels['neither']]);
        }
    }

    public function test_a_legends_records_are_locked_to_officers_who_may_not_manage_them(): void
    {
        $legend = $this->fixture->addPlayer($this->newPark, 'legend', 2020)['mundane_id'];
        $this->uid['legend'] = $legend;
        $id = $this->mustCreate('newking', ['MundaneId' => $legend, 'Level' => self::KINGDOM]);
        // Opened by the old kingdom, before the player moved and became a Legend.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "discipline SET origin_park_id = {$this->park}, origin_kingdom_id = {$this->kingdom} WHERE discipline_id = $id");
        foreach ([
            'update'  => ['RecordStatus' => 'closed'],
            'involve' => ['InvolvedId' => $this->uid['other']],
            'remove'  => ['Reason' => 'x'],
        ] as $action => $request) {
            $r = $this->d()->$action($this->uid['king'], $request + ['DisciplineId' => $id]);
            $this->assertSame(Legend::REFUSED, $r['Detail'], $action);
        }
        $this->assertFalse($this->d()->forPlayer($this->uid['king'], $legend)['CanAdd']);
        $this->assertSame(0, $this->d()->remove($this->uid['admin'], ['DisciplineId' => $id, 'Reason' => 'x'])['Status']);
    }

    public function test_a_park_merge_hands_the_parks_records_to_the_surviving_park(): void
    {
        $pdo = $this->fixture->pdo();
        $pdo->exec("SET SESSION sql_mode = ''");
        $pdo->exec('INSERT INTO ' . DB_PREFIX . "park (kingdom_id, name, abbreviation, active) VALUES ({$this->kingdom}, 'Merge Test Park', 'MT', 'Active')");
        $old = (int) $pdo->lastInsertId();
        try {
            $this->move($old, $this->kingdom);
            $parks = $this->mustCreate('king', ['Title' => 'of the park']);
            $kings = $this->mustCreate('king', ['Title' => 'of the kingdom', 'Level' => self::KINGDOM]);
            $note  = (new Player())->AddNote(['Token' => $this->tokens['king'], 'MundaneId' => $this->player, 'Note' => 'n', 'Description' => '', 'Date' => '2026-12-01', 'DateComplete' => '', 'Level' => Note::LEVEL_PARK]);
            $this->assertSame(0, $note['Status'], (string) json_encode($note));

            $r = (new Park())->MergeParks(['Token' => $this->tokens['admin'], 'FromParkId' => $old, 'ToParkId' => $this->newPark]);
            $this->assertSame(0, $r['Status'], (string) json_encode($r));
            foreach (['discipline' => "discipline_id = $parks", 'note' => "mundane_id = {$this->player}"] as $table => $where) {
                $this->assertSame(
                    [$this->newPark, $this->newKingdom],
                    [(int) $this->fixture->value($table, 'origin_park_id', $where), (int) $this->fixture->value($table, 'origin_kingdom_id', $where)],
                    $table
                );
            }
            $this->assertSame($this->kingdom, (int) $this->fixture->value('discipline', 'origin_kingdom_id', "discipline_id = $kings"), 'a kingdom keeps its own');
            $this->assertSame(0, $this->d()->update($this->uid['newpark'], ['DisciplineId' => $parks, 'RecordStatus' => 'closed'])['Status']);
        } finally {
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "note WHERE mundane_id = {$this->player}");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "park WHERE park_id = $old");
        }
    }

    public function test_the_catch_up_ends_what_was_lifted_on_the_old_code(): void
    {
        $pdo   = $this->fixture->pdo();
        $sql   = (string) file_get_contents(__DIR__ . '/../../db-migrations/2026-12-31c-notes-suspensions-catch-up.sql');
        $table = DB_PREFIX . 'mundane';
        $this->suspend();
        $this->suspend([], $this->uid['other']);
        $pdo->exec("UPDATE $table SET suspended = 0, suspended_until = NULL, suspension = NULL WHERE mundane_id = {$this->player}");
        $pdo->exec("UPDATE $table SET suspension = 'Reworded', suspended_until = '2098-01-01' WHERE mundane_id = {$this->uid['other']}");
        foreach ([1, 2] as $run) {
            $this->runScript($sql);
        }
        $this->assertSame(['lifted'], array_column($this->history(), 'EndedHow'));
        $running = $this->history($this->uid['other'])[0];
        $this->assertSame(['', 'Reworded', '2098-01-01'], [$running['EndedHow'], $running['Reason'], $running['PlannedUntil']]);
    }

    /** One statement at a time, so an error in a later one is not lost. */
    private function runScript(string $sql): void
    {
        foreach (array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $sql)))) as $statement) {
            $this->fixture->pdo()->exec($statement);
        }
    }

    public function test_nothing_reaches_the_public_api(): void
    {
        $this->mustCreate('park', ['Title' => 'UNIQUE-SECRET', 'Body' => 'UNIQUE-SECRET']);
        $gateway = (string) file_get_contents(__DIR__ . '/../../orkservice/Json/index.php');
        $this->assertDoesNotMatchRegularExpression("/'(Discipline|Suspension|Note)'/", $gateway);
        foreach (['subject', 'admin'] as $who) {
            $request = ['Token' => $this->tokens[$who], 'MundaneId' => $this->player];
            $this->assertStringNotContainsString('UNIQUE-SECRET', (string) json_encode([(new Player())->GetPlayer($request), (new Player())->GetNotes($request)]));
        }
    }
}
