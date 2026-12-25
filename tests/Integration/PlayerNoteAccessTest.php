<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Player notes: who may read them, what a player closing out their own tab may
 * delete, and that every write leaves an audit row. GetNotes is dispatched by
 * the JSON gateway, so the domain method itself has to refuse.
 */
final class PlayerNoteAccessTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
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
        $this->fixture = LegendFixture::create();
        $this->park    = $this->fixture->firstParkId();
        $kingdom       = $this->fixture->kingdomIdForPark($this->park);
        $elsewhere     = $this->fixture->parkOutsideKingdom($kingdom);
        $this->player  = $this->fixture->addPlayer($this->park, 'noted')['mundane_id'];
        $this->uid     = [
            'self'     => $this->player,
            'park'     => $this->fixture->addParkOfficer($this->park),
            'king'     => $this->fixture->addKingdomOfficer($kingdom, $this->park),
            'admin'    => $this->fixture->addOrkAdmin($this->park),
            'stranger' => $this->fixture->addPlayer($this->park, 'stranger')['mundane_id'],
            'outsider' => $this->fixture->addParkOfficer($elsewhere, 'outsider'),
        ];
        foreach ($this->uid as $who => $id) {
            $this->tokens[$who] = $this->fixture->addSession($id);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $ids = implode(',', array_map('intval', $this->uid)) ?: '0';
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "mundane_note WHERE mundane_id IN ($ids)");
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id IN ($ids)");
            $this->fixture->cleanup();
        }
    }

    private function insertNote(int $mundaneId, string $note, string $givenBy): int
    {
        $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_note (mundane_id, note, description, given_by, date, date_complete) VALUES (?, ?, ?, ?, CURDATE(), CURDATE())')
            ->execute([$mundaneId, $note, 'desc', $givenBy]);

        return (int) $this->fixture->pdo()->lastInsertId();
    }

    private function request(string $who, array $more = []): array
    {
        return ['Token' => $this->tokens[$who] ?? '', 'MundaneId' => $this->player] + $more;
    }

    /** @return list<string> */
    private function titles(int $mundaneId): array
    {
        return $this->fixture->pdo()->query('SELECT note FROM ' . DB_PREFIX . "mundane_note WHERE mundane_id = $mundaneId ORDER BY mundane_note_id")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array{prior: mixed, post: mixed, by: int} */
    private function lastAudit(string $method): array
    {
        $row = $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Player::$method' AND entity_id = {$this->player} ORDER BY danger_audit_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "$method leaves an audit row");

        return ['prior' => json_decode($row['prior_state'], true), 'post' => json_decode($row['post_state'], true), 'by' => (int) $row['by_whom_id']];
    }

    public function test_only_the_player_and_their_officers_may_read_notes(): void
    {
        $this->insertNote($this->player, 'Secret', '');
        foreach (['self', 'park', 'king', 'admin'] as $who) {
            $notes = (new Player())->GetNotes($this->request($who));
            $this->assertSame('Secret', $notes[0]['Note'] ?? null, "$who reads the note");
        }
        foreach (['stranger', 'outsider', 'anonymous'] as $who) {
            $r = (new Player())->GetNotes($this->request($who));
            $this->assertNotSame(0, $r['Status'] ?? 0, "$who is refused");
            $this->assertStringNotContainsString('Secret', (string) json_encode($r));
        }
        $this->assertNotSame(0, (new Player())->GetNotes(['MundaneId' => $this->player])['Status'] ?? 0, 'no Token at all');
    }

    public function test_a_player_with_no_notes_reads_as_an_empty_list(): void
    {
        $this->assertSame([], (new Player())->GetNotes($this->request('self')));
    }

    public function test_closing_out_your_own_tab_keeps_officer_notes(): void
    {
        $this->insertNote($this->player, 'Imported', '');
        $this->insertNote($this->player, 'Warning', (string) $this->uid['park']);
        $this->insertNote($this->uid['stranger'], 'Someone else', '');

        $r = (new Player())->ClearNotes($this->request('self'));

        $this->assertSame(0, $r['Status']);
        $this->assertSame(1, $r['Detail'], 'one note left');
        $this->assertSame(['Warning'], $this->titles($this->player));
        $this->assertSame(['Someone else'], $this->titles($this->uid['stranger']));
        $this->assertSame(1, $this->lastAudit('ClearNotes')['prior']['count']);
    }

    public function test_an_officer_closing_out_their_own_tab_keeps_officer_notes_too(): void
    {
        $this->insertNote($this->uid['park'], 'Imported', '');
        $this->insertNote($this->uid['park'], 'Warning', (string) $this->uid['king']);

        $this->assertSame(0, (new Player())->ClearNotes(['Token' => $this->tokens['park'], 'MundaneId' => $this->uid['park']])['Status']);
        $this->assertSame(['Warning'], $this->titles($this->uid['park']));
    }

    public function test_an_officer_clearing_a_player_clears_everything(): void
    {
        $this->insertNote($this->player, 'Imported', '');
        $this->insertNote($this->player, 'Warning', (string) $this->uid['park']);

        $this->assertSame(0, (new Player())->ClearNotes($this->request('park'))['Detail']);
        $this->assertSame([], $this->titles($this->player));
    }

    public function test_a_note_added_without_an_author_is_credited_to_the_officer(): void
    {
        $r = (new Player())->AddNote($this->request('park', ['Note' => 'Warning', 'Description' => 'd', 'Date' => '2026-12-01', 'DateComplete' => '']));
        $this->assertSame(0, $r['Status']);
        $this->assertSame((string) $this->uid['park'], $this->fixture->value('mundane_note', 'given_by', 'mundane_note_id = ' . (int) $r['Detail']));

        (new Player())->ClearNotes($this->request('self'));
        $this->assertSame(['Warning'], $this->titles($this->player), 'the player cannot delete it');
    }

    public function test_adding_and_editing_are_audited(): void
    {
        $fields = ['Description' => 'd', 'Date' => '2026-12-01', 'DateComplete' => ''];
        $id = (int) (new Player())->AddNote($this->request('park', $fields + ['Note' => 'First']))['Detail'];
        $added = $this->lastAudit('AddNote');
        $this->assertNull($added['prior']);
        $this->assertSame('First', $added['post']['note']);
        $this->assertSame($this->uid['park'], $added['by']);

        $r = (new Player())->EditNote($this->request('king', $fields + ['NotesId' => $id, 'Note' => 'Second']));
        $this->assertSame(0, $r['Status']);
        $this->assertSame($id, (int) $r['Detail']);
        $edited = $this->lastAudit('EditNote');
        $this->assertSame('First', $edited['prior']['note']);
        $this->assertSame('Second', $edited['post']['note']);
        $this->assertSame($this->uid['king'], $edited['by']);
        $this->assertSame(['Second'], $this->titles($this->player));
    }
}
