<?php

/**
 * JSON endpoints for Regalia Preferences writes: the player's profile and picked
 * makers, maker assignments, and a kingdom's regalia coordinators. Every action
 * is a POST from this site by a logged-in user.
 *
 * Envelope: {status: 0, ...} ok; {status: 1, error, field?} bad request;
 * {status: 3, error} not authorized, or a write from another site; {status: 5,
 * error} not logged in.
 * Authority and every rule are in the domain (class.Regalia.php); this layer only
 * reads the request and the session. An id that is not all digits reads as 0.
 */
class Controller_RegaliaAjax extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Regalia');
    }

    /** Save my profile ({playerId} must be me). Silhouette, Unit and Fields[key] are each optional. */
    public function save($p = null)
    {
        $uid = $this->requirePost();
        $input = array_intersect_key($_POST, ['Silhouette' => 0, 'Unit' => 0, 'Fields' => 0]);
        $this->reply(fn (): array => $this->Regalia->save($uid, $this->id($p), $input));
    }

    /** Let MakerId read my whole profile. */
    public function addmaker($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->add_maker($uid, $this->id($_POST['MakerId'] ?? '')));
    }

    /** Take MakerId off my list. */
    public function removemaker($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->remove_maker($uid, $this->id($_POST['MakerId'] ?? '')));
    }

    /** Assign MakerId to make one Garment for {playerId}. */
    public function assign($p = null)
    {
        $uid = $this->requirePost();
        $garment = $_POST['Garment'] ?? '';
        $this->reply(
            fn (): array => $this->Regalia->assign($uid, $this->id($p), $this->id($_POST['MakerId'] ?? ''), is_string($garment) ? $garment : ''),
            ['assignmentId' => 'AssignmentId']
        );
    }

    /** Give {assignmentId} six more months. */
    public function renew($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->renew($uid, $this->id($p)));
    }

    /** End {assignmentId} as an officer or coordinator. */
    public function remove($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->remove($uid, $this->id($p)));
    }

    /** The assigned maker says {assignmentId} is finished. */
    public function done($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->mark_done($uid, $this->id($p)));
    }

    /**
     * Appoint MundaneId a regalia coordinator of {kingdomId}. The reply says
     * whether the row grants anything today (active, and inactive's reason), as
     * the panel shows it.
     */
    public function addcoordinator($p = null)
    {
        $uid = $this->requirePost();
        $kingdomId = $this->id($p);
        $mundaneId = $this->id($_POST['MundaneId'] ?? '');
        $this->reply(function () use ($uid, $kingdomId, $mundaneId): array {
            $r = $this->Regalia->add_coordinator($uid, $kingdomId, $mundaneId);
            if (($r['Status'] ?? 1) === 0) {
                foreach ($this->Regalia->coordinators($kingdomId) as $row) {
                    if ($row['MundaneId'] === $mundaneId) {
                        $r += ['Active' => $row['Active'], 'Inactive' => $row['Inactive']];
                    }
                }
            }
            return $r;
        }, ['active' => 'Active', 'inactive' => 'Inactive']);
    }

    /** Remove MundaneId as a regalia coordinator of {kingdomId}. */
    public function removecoordinator($p = null)
    {
        $uid = $this->requirePost();
        $this->reply(fn (): array => $this->Regalia->remove_coordinator($uid, $this->id($p), $this->id($_POST['MundaneId'] ?? '')));
    }

    // -----------------------------------------------------------------------

    /**
     * Run a domain call and send its envelope. A failed read or write throws with
     * its SQL in the message, so the client is told only that it failed.
     *
     * @param callable(): array $call
     * @param array<string, string> $extra reply key => domain result key, sent on success
     */
    private function reply(callable $call, array $extra = []): void
    {
        try {
            $r = $call();
        } catch (Throwable $e) {
            error_log('RegaliaAjax: request failed (' . get_class($e) . ')');
            $r = ['Status' => 1, 'Error' => 'That did not work. Please try again.'];
        }
        $this->envelope($r, $extra);
    }

    private function requireLogin(): int
    {
        if (!isset($this->session->user_id) || (int) $this->session->user_id <= 0) {
            $this->jsonOut(['status' => 5, 'error' => 'Not logged in']);
        }
        return (int) $this->session->user_id;
    }

    /** These write, so a link or an image tag must not be able to trigger them. */
    private function requirePost(): int
    {
        $uid = $this->requireLogin();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->jsonOut(['status' => 1, 'error' => 'This request must be a POST.']);
        }
        if (!$this->sameOrigin($_SERVER)) {
            $this->jsonOut(['status' => 3, 'error' => 'This request came from another site.']);
        }
        return $uid;
    }

    /**
     * Refuse only a value that names another site, as Controller_LegendAjax does:
     * a browser always sends Origin on a cross-site POST.
     */
    private function sameOrigin(array $server): bool
    {
        foreach (array_filter([$server['HTTP_ORIGIN'] ?? '', $server['HTTP_REFERER'] ?? '']) as $url) {
            $u = parse_url($url) ?: [];
            if (strcasecmp(($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : ''), $server['HTTP_HOST'] ?? '') !== 0) {
                return false;
            }
        }
        return true;
    }

    /** A route or form id; anything but digits reads as 0, which the domain refuses. */
    private function id(mixed $value): int
    {
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    /** @param array<string, string> $extra */
    private function envelope(array $r, array $extra): void
    {
        $status = (int) ($r['Status'] ?? 1);
        if ($status !== 0) {
            $field = isset($r['Field']) ? ['field' => (string) $r['Field']] : [];
            $this->jsonOut(['status' => $status, 'error' => (string) ($r['Error'] ?? 'Request failed.')] + $field);
            return;
        }
        $this->jsonOut(['status' => 0] + array_map(static fn (string $key) => $r[$key] ?? null, $extra));
    }

    /** Protected only so a test can catch the reply in place of the exit. */
    protected function jsonOut(array $payload): void
    {
        header('Content-Type: application/json');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
