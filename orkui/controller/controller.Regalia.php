<?php

/**
 * Regalia Preferences pages: a player's measurement and style profile
 * (Regalia/profile/{playerId}) and the maker's work list (Regalia/work). Who
 * may see what is decided in the domain (class.Regalia.php); writes are in
 * RegaliaAjax. Both pages need a login and are never indexed.
 */
class Controller_Regalia extends Controller
{
    /** A bare Regalia route goes to the work list, not the site home page. */
    public function index($action = null)
    {
        header('Location: ' . UIR . 'Regalia/work');
        exit;
    }

    /**
     * One player's regalia page. The template gets $Error alone when the viewer
     * may see nothing. Otherwise $Regalia (the permitted view), the catalog, and
     * then $Makers for the player themself or $Assignments for an officer or
     * coordinator over them, never both, so never $Assignments to the player.
     */
    public function profile($id = null)
    {
        // Anything but digits reads as 0, which the domain refuses.
        $playerId = ctype_digit((string) $id) ? (int) $id : 0;
        $this->require_login('Regalia/profile/' . $playerId);
        $uid = (int) $this->session->user_id;
        $this->template = '../revised-frontend/Regalia_profile.tpl';
        $this->data['no_index'] = true;
        $this->data['page_title'] = 'Regalia';

        $view = $this->Regalia->view($uid, $playerId);
        if ($view['Status'] !== 0) {
            $this->no_authorization('Regalia/profile/' . $playerId, $view['Error'] ?? null);
            return;
        }

        // The theme prints the title as it is.
        $this->data['page_title'] = 'Regalia: ' . htmlspecialchars($view['Player']['Persona'], ENT_QUOTES);
        $this->data['Regalia'] = $view;
        $this->data['Fields'] = $this->Regalia->fields();
        $this->data['Garments'] = $this->Regalia->garments();
        $this->data['Silhouettes'] = $this->Regalia->silhouettes();
        $this->data['MaxTextChars'] = $this->Regalia->max_text_chars();
        if ($view['Access']['Level'] === 'owner') {
            $this->data['Makers'] = $this->Regalia->makers($uid);
        } elseif ($view['Access']['CanAssign']) {
            $this->data['Assignments'] = $this->Regalia->list_for_player($uid, $playerId);
        }
    }

    /** The viewer's own work list: pieces they are assigned and players who picked them. */
    public function work($action = null)
    {
        $this->require_login('Regalia/work');
        $this->template = '../revised-frontend/Regalia_work.tpl';
        $this->data['no_index'] = true;
        $this->data['page_title'] = 'Regalia work';
        $uid = (int) $this->session->user_id;
        $this->data['ViewerId'] = $uid;
        $this->data['Work'] = $this->Regalia->work_for($uid);
        $this->data['Garments'] = $this->Regalia->garments();
    }
}
