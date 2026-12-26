<?php

/**
 * Disciplinary records, for officers: Discipline/player/{id}, /park/{id}, /kingdom/{id},
 * and /record/{id}, which goes to the player's page. Everyone who may not see a page gets
 * the same answer, so it never hints that a record exists.
 */
class Controller_Discipline extends Controller
{
    private const REFUSED = 'You do not have access to this page.';

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Discipline');
        header('Cache-Control: private, no-store');
    }

    private function viewer(): int
    {
        return (int) ($this->session->user_id ?? 0);
    }

    private function crumb(string $key, string $route, string $label): void
    {
        $this->data['menu'][$key] = ['url' => UIR . $route, 'display' => htmlspecialchars($label, ENT_QUOTES, 'UTF-8')];
    }

    private function page(string $template, ?array $data): void
    {
        $this->template           = '../revised-frontend/' . $template;
        $this->data['page_title'] = 'Disciplinary Records';
        $this->data['Error']      = $data === null ? self::REFUSED : '';
        $this->data['Discipline'] = $data;
        unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
    }

    public function index($p = null)
    {
        $this->page('Discipline_list.tpl', null);
    }

    public function player($p = null)
    {
        $data = $this->Discipline->for_player($this->viewer(), (int) $p);
        $this->page('Discipline_player.tpl', $data);
        if ($data !== null) {
            $this->crumb('player', 'Player/profile/' . $data['MundaneId'], $data['Persona']);
        }
    }

    public function park($p = null)
    {
        $this->place(0, (int) $p);
    }

    public function kingdom($p = null)
    {
        $this->place((int) $p, 0);
    }

    private function place(int $kingdomId, int $parkId): void
    {
        $data = $kingdomId > 0 || $parkId > 0 ? $this->Discipline->for_place($this->viewer(), $kingdomId, $parkId) : null;
        $this->page('Discipline_list.tpl', $data);
        if ($data !== null) {
            $data['ParkId'] > 0
                ? $this->crumb('park', 'Park/profile/' . $data['ParkId'], $data['Name'])
                : $this->crumb('kingdom', 'Kingdom/profile/' . $data['KingdomId'], $data['Name']);
        }
    }

    public function record($p = null)
    {
        $player = $this->Discipline->player_of($this->viewer(), (int) $p);
        if ($player > 0) {
            header('Location: ' . UIR . 'Discipline/player/' . $player . '#record-' . (int) $p);
            exit;
        }
        $this->page('Discipline_list.tpl', null);
    }
}
