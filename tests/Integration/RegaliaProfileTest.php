<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The owner's Regalia Preferences profile: only the player writes it, a save is
 * all-or-nothing, and a value's "updated" date moves only when the value does.
 */
final class RegaliaProfileTest extends TestCase
{
    private const BACKDATED = '2020-01-02 03:04:05';

    private RegaliaFixture $fixture;
    private int $park = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park    = $this->fixture->firstParkId();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function player(string $suffix = 'wearer'): int
    {
        return $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
    }

    private function valueRows(int $playerId): int
    {
        return $this->fixture->count('regalia_value', 'mundane_id = ' . $playerId);
    }

    private function profileRows(int $playerId): int
    {
        return $this->fixture->count('regalia_profile', 'mundane_id = ' . $playerId);
    }

    private function stored(int $playerId, string $key, string $column): mixed
    {
        return $this->fixture->value('regalia_value', $column, "mundane_id = {$playerId} AND field_key = '{$key}'");
    }

    private function backdate(int $playerId): void
    {
        foreach (['regalia_value', 'regalia_profile'] as $table) {
            $this->fixture->pdo()->exec(
                'UPDATE ' . DB_PREFIX . $table . " SET updated_at = '" . self::BACKDATED . "' WHERE mundane_id = " . $playerId
            );
        }
    }

    private function connectionCharset(): string
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT @@character_set_client AS cs');
        $rs->Next();

        return (string) $rs->cs;
    }

    public function testOwnerSavesAndReadsBack(): void
    {
        $me = $this->player();
        $charset = $this->connectionCharset();

        $r = Regalia::save($me, $me, [
            'Unit' => 'in',
            'Silhouette' => 'curved',
            'Fields' => ['sash_loop' => '62.5', 'sash_ends' => "Pointed \u{1F409} \u{00D8}rn"],
        ]);

        $this->assertSame(['Status' => 0], $r);
        $profile = Regalia::load($me);
        $this->assertSame('curved', $profile['Silhouette']);
        $this->assertSame('in', $profile['Unit']);
        $this->assertSame(['sash_loop', 'sash_ends'], array_keys($profile['Values']));
        $this->assertSame('62.5', $profile['Values']['sash_loop']['Value']);
        $this->assertSame('158.75000', $profile['Values']['sash_loop']['Cm']);
        $this->assertSame('158.75', $profile['Values']['sash_loop']['Other']);
        $this->assertSame("Pointed \u{1F409} \u{00D8}rn", $profile['Values']['sash_ends']['Value']);
        $this->assertNull($profile['Values']['sash_ends']['Cm']);
        $this->assertNull($profile['Values']['sash_ends']['Other']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $profile['Values']['sash_ends']['UpdatedAt']);
        $this->assertSame($charset, $this->connectionCharset());
    }

    public function testTextReadsBackExactly(): void
    {
        $me = $this->player();
        $text = "O'Brien's \\ \"best\" :name ? 100% -- ; \u{9F8D}\r\nsecond line";

        $this->assertSame(0, Regalia::save($me, $me, ['Fields' => ['general_notes' => "  {$text}  ", 'head_type' => 'coronet']])['Status']);

        $values = Regalia::load($me)['Values'];
        $this->assertSame(str_replace("\r\n", "\n", $text), $values['general_notes']['Value']);
        $this->assertSame('coronet', $values['head_type']['Value']);
    }

    public function testEmptyProfileReadsAsDefaults(): void
    {
        $this->assertSame(['Silhouette' => 'straight', 'Unit' => 'in', 'Values' => []], Regalia::load($this->player()));
    }

    public function testOnlyOwnerWrites(): void
    {
        $me = $this->player();
        $officer = $this->fixture->addParkOfficer($this->park);
        $admin = $this->fixture->addOrkAdmin($this->park);
        $input = ['Silhouette' => 'full', 'Fields' => ['chest' => '40']];

        $this->assertSame(3, Regalia::save($officer, $me, $input)['Status']);
        $this->assertSame(3, Regalia::save($admin, $me, $input)['Status']);
        $this->assertSame(3, Regalia::save(0, $me, $input)['Status']);
        $this->assertSame(3, Regalia::save(0, 0, $input)['Status']);
        $this->assertSame(0, $this->valueRows($me));
        $this->assertSame(0, $this->profileRows($me));
    }

    public function testViewListsTheFieldsTheViewerMayRead(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $officer = $this->fixture->addParkOfficer($this->park);

        $this->assertSame(array_keys(RegaliaCatalog::fields()), Regalia::view($me, $me)['VisibleKeys']);
        $this->assertSame(array_keys(RegaliaCatalog::fields()), Regalia::view($officer, $me)['VisibleKeys']);

        $this->assertSame(0, Regalia::assign($officer, $me, $maker, 'belt')['Status']);

        $this->assertSame(RegaliaCatalog::keysFor(['belt']), Regalia::view($maker, $me)['VisibleKeys']);
    }

    public function testUnknownPlayerIsRefused(): void
    {
        $this->assertSame(1, Regalia::save(999999999, 999999999, ['Fields' => ['chest' => '40']])['Status']);
        $this->assertSame(0, $this->valueRows(999999999));
    }

    public function testInvalidFieldWritesNothing(): void
    {
        $me = $this->player();

        $r = Regalia::save($me, $me, ['Silhouette' => 'full', 'Unit' => 'cm', 'Fields' => ['chest' => '40', 'waist' => '22,5']]);

        $this->assertSame(1, $r['Status']);
        $this->assertSame('waist', $r['Field']);
        $this->assertNotSame('', $r['Error']);
        $this->assertSame(0, $this->valueRows($me));
        $this->assertSame(0, $this->profileRows($me));
        foreach (['12 1/8', '-3', '0', 'abc'] as $bad) {
            $this->assertSame('waist', Regalia::save($me, $me, ['Fields' => ['waist' => $bad]])['Field'] ?? null, $bad);
        }
        $this->assertSame(0, $this->valueRows($me));
    }

    public function testUnitSwitchKeepsValuesAndDates(): void
    {
        $me = $this->player();
        $this->assertSame(0, Regalia::save($me, $me, ['Unit' => 'in', 'Fields' => ['sash_loop' => '12.125']])['Status']);
        $this->backdate($me);

        $this->assertSame(0, Regalia::save($me, $me, ['Unit' => 'cm'])['Status']);

        $this->assertSame('30.79750', $this->stored($me, 'sash_loop', 'length_cm'));
        $this->assertSame(self::BACKDATED, $this->stored($me, 'sash_loop', 'updated_at'));
        $profile = Regalia::load($me);
        $this->assertSame('cm', $profile['Unit']);
        $this->assertSame('30.8', $profile['Values']['sash_loop']['Value']);
        // The other unit keeps all three inch decimals.
        $this->assertSame('12.125', $profile['Values']['sash_loop']['Other']);

        // No Unit in the input: the length parses in the stored unit.
        $this->assertSame(0, Regalia::save($me, $me, ['Fields' => ['sash_loop' => '30.8']])['Status']);

        $this->assertSame('30.80000', $this->stored($me, 'sash_loop', 'length_cm'));
        $this->assertNotSame(self::BACKDATED, $this->stored($me, 'sash_loop', 'updated_at'));
    }

    public function testUnchangedValuesKeepTheirDates(): void
    {
        $me = $this->player();
        $input = ['Silhouette' => 'tapered', 'Unit' => 'in', 'Fields' => ['sash_loop' => '62.5', 'sash_ends' => 'Pointed', 'sash_shoulder' => 'left']];
        $this->assertSame(0, Regalia::save($me, $me, $input)['Status']);
        $this->backdate($me);
        $input['Fields']['sash_loop'] = '62.500';

        $this->assertSame(0, Regalia::save($me, $me, $input)['Status']);

        foreach (['sash_loop', 'sash_ends', 'sash_shoulder'] as $key) {
            $this->assertSame(self::BACKDATED, $this->stored($me, $key, 'updated_at'), $key);
        }
        $this->assertSame(self::BACKDATED, $this->fixture->value('regalia_profile', 'updated_at', 'mundane_id = ' . $me));

        // A change moves that value's date and no other's; case counts as a change.
        $this->assertSame(0, Regalia::save($me, $me, ['Silhouette' => 'full', 'Fields' => ['sash_ends' => 'pointed']])['Status']);

        $this->assertSame('pointed', $this->stored($me, 'sash_ends', 'text_value'));
        $this->assertNotSame(self::BACKDATED, $this->stored($me, 'sash_ends', 'updated_at'));
        $this->assertSame(self::BACKDATED, $this->stored($me, 'sash_loop', 'updated_at'));
        $this->assertNotSame(self::BACKDATED, $this->fixture->value('regalia_profile', 'updated_at', 'mundane_id = ' . $me));
        $this->assertSame('in', Regalia::load($me)['Unit']);
    }

    public function testBlankDeletes(): void
    {
        $me = $this->player();
        $this->assertSame(0, Regalia::save($me, $me, ['Fields' => ['chest' => '40', 'sash_ends' => 'Pointed', 'hood_depth' => 'deep']])['Status']);

        $this->assertSame(0, Regalia::save($me, $me, ['Fields' => ['chest' => '', 'sash_ends' => '   ']])['Status']);

        $this->assertSame(['hood_depth'], array_keys(Regalia::load($me)['Values']));
        $this->assertSame(1, $this->valueRows($me));
        $this->assertSame(0, Regalia::save($me, $me, ['Fields' => ['hood_depth' => '', 'waist' => '']])['Status']);
        $this->assertSame(0, $this->valueRows($me));
    }

    public function testRejectsUnknownKeySilhouetteChoiceAndOverlongText(): void
    {
        $me = $this->player();
        $cases = [
            'shoe_size' => ['Fields' => ['shoe_size' => '9']],
            'Silhouette' => ['Silhouette' => 'seated'],
            'Unit' => ['Unit' => 'mm'],
            'sash_shoulder' => ['Fields' => ['sash_shoulder' => 'middle']],
            'general_notes' => ['Fields' => ['general_notes' => str_repeat('a', 501)]],
            'fav_colors' => ['Fields' => ['fav_colors' => "bad \xC3\x28"]],
            'avoid_colors' => ['Fields' => ['avoid_colors' => ['red']]],
            'Fields' => ['Fields' => 'chest=40'],
        ];

        foreach ($cases as $field => $input) {
            $r = Regalia::save($me, $me, $input);
            $this->assertSame(1, $r['Status'], $field);
            $this->assertSame($field, $r['Field'], $field);
        }
        $this->assertSame(0, $this->valueRows($me));
        $this->assertSame(0, $this->profileRows($me));

        $longest = str_repeat("\u{1F409}", 500);
        $this->assertSame(0, Regalia::save($me, $me, ['Fields' => ['general_notes' => $longest]])['Status']);
        $this->assertSame($longest, Regalia::load($me)['Values']['general_notes']['Value']);
    }
}
