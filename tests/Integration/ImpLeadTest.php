<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing leads: ork_imp_member rows with role 'lead'. A lead runs Marketing
 * in exactly one group without holding office. What stays with officers, and
 * that an Amtgard lead is not an ORK admin, is the point of most of these.
 */
final class ImpLeadTest extends TestCase
{
    use ImpOrgFixture;

    private ImpPhoto $photos;

    private int $k = 0;

    private int $y = 0;

    private int $officer = 0;

    private int $admin = 0;

    private int $lead = 0;

    private int $member = 0;

    private int $other = 0;

    private string $marker = '';

    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->assertStringNotContainsString('/assets/', DIR_IMP, 'Tests must never write into assets/imp/.');
        $this->photos = new ImpPhoto();
        $this->k = $this->kingdom('impLdK');
        $this->y = $this->park($this->k, 'impLdY');
        $this->officer = $this->player('impLdO', $this->y, $this->k);
        $this->officer($this->officer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->admin = $this->player('impLdA', $this->y, $this->k);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->lead = $this->player('impLdL', $this->y, $this->k);
        $this->member = $this->player('impLdM', $this->y, $this->k);
        $this->other = $this->player('impLdX', $this->y, $this->k);
        $this->impEnable($this->k);
        $this->marker = substr(md5(random_bytes(8)), 0, 10);
        $this->assertOk($this->as($this->officer)->grant($this->k, 0, $this->lead, 'lead'));
        $this->assertOk($this->as($this->officer)->grant($this->k, 0, $this->member));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [0]));
            $keys = $this->pdo->query('SELECT file_key FROM ' . DB_PREFIX . "imp_photo WHERE uploader_id IN ({$m})")->fetchAll(PDO::FETCH_COLUMN);
            $media = new ImpMedia();
            foreach ($keys as $key) {
                $media->delete((string) $key);
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND by_whom_id IN ({$m})");
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(24, 16);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 160, 60, 40));
        $f = tempnam(sys_get_temp_dir(), 'imptd');
        imagejpeg($gd, $f, 85);
        imagedestroy($gd);
        $this->tmp[] = $f;
        return $f;
    }

    /** A photo owned by kingdom K, uploaded by a member (not by the reviewing officer). */
    private function photo(): int
    {
        return $this->photoAt($this->k, 0, $this->uploader);
    }

    /** A photo owned by scope [k,p], uploaded by $uploader (who needs a role there). */
    private function photoAt(int $k, int $p, int $uploader): int
    {
        $this->photos->setActor($uploader);
        $r = $this->photos->create($k, $p, [
            'Title' => 'Takedown ' . $this->marker,
            'Description' => '',
            'CreditRequired' => false,
            'PhotographerIsUploader' => false,
            'PhotographerCredit' => 'Lens of ' . $this->marker,
            'Attest' => ['permission' => true, 'consent' => true, 'no_minors' => true, 'release' => true],
            'Tags' => [],
        ], $this->jpeg(), 'image/jpeg');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['PhotoId'];
    }

    /** The access lib acting as $uid. */
    private function as(int $uid): ImpAccess
    {
        $a = new ImpAccess();
        $a->setActor($uid);
        return $a;
    }

    private function assertOk(array $r): void
    {
        $this->assertSame(0, (int) $r['Status'], (string) ($r['Error'] ?? ''));
    }

    private function suspend(int $uid, int $on): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = ' . $on . ' WHERE mundane_id = ' . $uid);
    }

    // -----------------------------------------------------------------------

    public function testALeadRunsMarketingInExactlyOneGroup(): void
    {
        $a = new ImpAccess();
        $this->assertSame('manager', $a->roleFor($this->lead, $this->k, 0));
        $this->assertFalse($a->isOfficer($this->lead, $this->k, 0));
        $this->assertNull($a->roleFor($this->lead, $this->k, $this->y), 'not in its parks');
        $this->assertNull($a->roleFor($this->lead, 0, 0), 'not above');
        $this->assertFalse((bool) Ork3::$Lib->authorization->HasAuthority($this->lead, AUTH_KINGDOM, $this->k, AUTH_EDIT), 'nothing outside Marketing');
        $r = $a->checkScope($this->lead, 'k' . $this->k, ImpAccess::NEED_MANAGE);
        $this->assertOk($r);
        $this->assertFalse($r['IsOfficer']);
        $this->assertTrue($a->checkScope($this->officer, 'k' . $this->k, ImpAccess::NEED_MANAGE)['IsOfficer']);
        $this->assertSame(['k' . $this->k], array_column($a->myScopes($this->lead), 'token'));
    }

    public function testALeadCannotSwitchMarketingOrChooseLeads(): void
    {
        $lead = $this->as($this->lead);
        $this->assertSame(3, $lead->setEnabled($this->k, false)['Status']);
        $this->assertFalse($lead->canToggle($this->lead, $this->k, 0));
        $this->assertSame(3, $lead->checkScope($this->lead, 'k' . $this->k, ImpAccess::NEED_TOGGLE)['Status']);
        $this->assertSame(3, $lead->grant($this->k, 0, $this->other, 'lead')['Status']);
        $this->assertSame(3, $lead->setRole($this->k, 0, $this->member, 'lead')['Status']);
        $this->assertSame(3, $lead->setRole($this->k, 0, $this->lead, 'member')['Status']);
        $this->assertSame(3, $lead->revoke($this->k, 0, $this->lead)['Status']);
        $this->assertNull($lead->roleFor($this->other, $this->k, 0));
        // Members are theirs to manage; re-adding a lead as a member changes nothing.
        $this->assertOk($lead->grant($this->k, 0, $this->other));
        $this->assertOk($lead->revoke($this->k, 0, $this->other));
        $this->assertOk($lead->grant($this->k, 0, $this->lead, 'member'));
        $this->assertTrue($lead->isLead($this->lead, $this->k, 0));
        $can = array_column($lead->members($this->k, 0), 'can_remove', 'mundane_id');
        $this->assertSame([false, true], [$can[$this->lead], $can[$this->member]]);
    }

    public function testAnOfficerChangesRoles(): void
    {
        $o = $this->as($this->officer);
        $this->assertOk($o->setRole($this->k, 0, $this->member, 'lead'));
        $this->assertTrue($o->isLead($this->member, $this->k, 0));
        $this->assertOk($o->setRole($this->k, 0, $this->member, 'member'));
        $this->assertSame('member', $o->roleFor($this->member, $this->k, 0));
        $this->assertSame(1, $o->setRole($this->k, 0, $this->other, 'lead')['Status'], 'not on the team');
        $this->assertSame(1, $o->setRole($this->k, 0, $this->member, 'king')['Status']);
        $this->assertSame(1, $o->grant($this->k, 0, $this->other, 'king')['Status']);
        $this->assertSame(3, $o->grant(0, 0, $this->other, 'lead')['Status'], 'Amtgard leads are for ORK admins to choose');
    }

    public function testASuspendedLeadOrASwitchedOffKingdomHasNoLead(): void
    {
        $a = $this->as($this->officer);
        $this->suspend($this->lead, 1);
        $this->assertFalse($a->isManager($this->lead, $this->k, 0));
        $this->suspend($this->other, 1);
        $this->assertSame(1, $a->grant($this->k, 0, $this->other, 'lead')['Status']);
        $this->suspend($this->lead, 0);
        $this->assertTrue($a->isManager($this->lead, $this->k, 0));
        $this->assertOk($a->setEnabled($this->k, false));
        $this->assertFalse($a->isManager($this->lead, $this->k, 0));
    }

    public function testAnAmtgardLeadIsNotAnOrkAdmin(): void
    {
        $was = (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
        if ($was === 0) {
            $this->impEnable(0);
        }
        try {
            $this->assertOk($this->as($this->admin)->grant(0, 0, $this->other, 'lead'));
            $a = $this->as($this->other);
            $this->assertSame('manager', $a->roleFor($this->other, 0, 0));
            $this->assertFalse($a->isOrkAdmin($this->other));
            $this->assertNull($a->roleFor($this->other, $this->k, 0));
            $this->assertFalse($a->checkScope($this->other, 'a', ImpAccess::NEED_MANAGE)['IsAdmin']);
            $this->assertSame(3, $a->setEnabled(0, false)['Status']);

            $photo = $this->photoAt($this->k, 0, $this->member);
            $this->assertFalse($this->photos->canTakeDown($this->other, $photo), "a kingdom's photo is not theirs");
            $this->assertFalse($this->photos->canServe($this->other, $photo));
            $td = new ImpTakedown();
            $td->setActor($this->member);
            $id = (int) $td->request($photo, 'minor', 'x')['TakedownId'];
            $td->setActor($this->other);
            $this->assertNotContains($id, array_column($td->queue(0, 0)['Takedowns'], 'TakedownId'), 'only reports on Amtgard photos');
            $this->assertSame(3, $td->decide($id, 'remove', '')['Status']);
            $td->setActor($this->admin);
            $this->assertContains($id, array_column($td->queue(0, 0)['Takedowns'], 'TakedownId'));
            $kit = new ImpPressKit();
            $kit->setActor($this->other);
            $this->assertSame(3, $kit->setQuota($this->k, 0, 10485760)['Status']);
        } finally {
            if ($was === 0) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
            }
        }
    }

    public function testALeadRemovesButNeverReinstatesASensitiveReport(): void
    {
        $td = new ImpTakedown();
        $photo = $this->photoAt($this->k, 0, $this->member);
        $td->setActor($this->officer);
        $minor = (int) $td->request($photo, 'minor', 'x')['TakedownId'];
        $td->setActor($this->lead);
        $row = array_column($td->queue($this->k, 0)['Takedowns'], null, 'TakedownId')[$minor];
        $this->assertFalse($row['CanReinstate']);
        $r = $td->decide($minor, 'reinstate', 'Checked it.');
        $this->assertSame(3, $r['Status']);
        $this->assertStringContainsString('Only an officer', $r['Error']);
        $this->assertOk($td->decide($minor, 'remove', ''));

        $photo = $this->photoAt($this->k, 0, $this->member);
        $td->setActor($this->officer);
        $odd = (int) $td->request($photo, 'inappropriate', 'x')['TakedownId'];
        $td->setActor($this->lead);
        $this->assertTrue(array_column($td->queue($this->k, 0)['Takedowns'], 'CanReinstate', 'TakedownId')[$odd]);
        $this->assertOk($td->decide($odd, 'reinstate', ''));
    }

    public function testOpeningPublicPagesStaysWithOfficers(): void
    {
        $kit = new ImpPressKit();
        $brand = new ImpBrand();
        $contact = ['Name' => 'Press office', 'Email' => 'press@example.org', 'Phone' => '', 'Reply' => ''];
        $kit->setActor($this->lead);
        $brand->setActor($this->lead);
        $this->assertSame(3, $kit->saveContact($this->k, 0, $contact)['Status']);
        $this->assertSame(3, $brand->setPublic($this->k, 0, true, false)['Status']);
        $kit->setActor($this->officer);
        $brand->setActor($this->officer);
        $this->assertOk($kit->saveContact($this->k, 0, $contact));
        $this->assertOk($brand->setPublic($this->k, 0, true, false));
        $kit->setActor($this->lead);
        $this->assertSame(3, $kit->confirmContact($this->k, 0)['Status']);
    }

    public function testOnlyOfficersReviewTheTeamAndALeadNeedsAnOfficersChoice(): void
    {
        $suite = new ImpSuite();
        $suite->setActor($this->lead);
        $this->assertSame(3, $suite->teamReview($this->k, 0)['Status']);
        $this->assertSame(3, $suite->teamReviewed($this->k, 0)['Status']);
        // A member added by a lead is fine while the lead is one, and due a look after.
        $this->assertOk($this->as($this->lead)->grant($this->k, 0, $this->other));
        $suite->setActor($this->officer);
        $this->assertSame([], $suite->teamReview($this->k, 0)['Stale']);
        $this->assertOk($this->as($this->officer)->setRole($this->k, 0, $this->lead, 'member'));
        $this->assertSame([$this->other], array_column($suite->teamReview($this->k, 0)['Stale'], 'mundane_id'));
        // A lead whose officer left office is due a look too.
        $this->assertOk($this->as($this->officer)->setRole($this->k, 0, $this->member, 'lead'));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ' . $this->officer);
        $suite->setActor($this->admin);
        $this->assertContains($this->member, array_column($suite->teamReview($this->k, 0)['Stale'], 'mundane_id'));
    }

    public function testAMergeKeepsTheLeadRole(): void
    {
        $this->assertTrue((new ImpAccess())->mergePlayer($this->lead, $this->member));
        $this->assertTrue((new ImpAccess())->isLead($this->member, $this->k, 0));
    }
}
