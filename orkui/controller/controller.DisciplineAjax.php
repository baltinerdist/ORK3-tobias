<?php

/** Writes to disciplinary records: POST DisciplineAjax/{create|entry|update|involve|remove}. */
class Controller_DisciplineAjax extends Controller
{
    private function send(string $action, array $fields): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            echo json_encode(['status' => 1, 'error' => 'Invalid request.']);
            exit;
        }
        $this->load_model('Discipline');
        $r  = $this->Discipline->write($action, (string) $this->session->token, array_intersect_key($_POST, array_flip($fields)));
        $ok = (int) ($r['Status'] ?? 1) === 0;
        echo json_encode($ok
            ? ['status' => 0, 'id' => is_numeric($r['Detail'] ?? null) ? (int) $r['Detail'] : 0]
            : ['status' => (int) ($r['Status'] ?? 1), 'error' => (string) (($r['Detail'] ?? '') ?: ($r['Error'] ?? 'That could not be saved.'))]);
        exit;
    }

    /** GET: the Code of Conduct items and Disciplinary Authority on a player's running suspension, for the suspension forms. */
    public function suspension_cites($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $this->load_model('Discipline');
        $cites = $this->Discipline->suspension_cites((int) ($this->session->user_id ?? 0), (int) $p);
        echo json_encode($cites === null ? ['status' => 3, 'error' => 'Not authorized.'] : ['status' => 0] + $cites);
        exit;
    }

    public function create($p = null)
    {
        $this->send('create', ['MundaneId', 'Title', 'Level', 'SuspensionId', 'ConductItems', 'ConductOther', 'AuthorityBodies', 'AuthorityOfficers', 'AuthorityOther', 'Kind', 'HappenedOn', 'Body', 'Involved']);
    }

    public function entry($p = null)
    {
        $this->send('entry', ['DisciplineId', 'Kind', 'HappenedOn', 'Body']);
    }

    public function update($p = null)
    {
        $this->send('update', ['DisciplineId', 'RecordStatus', 'Level', 'SuspensionId', 'ConductItems', 'ConductOther', 'AuthorityBodies', 'AuthorityOfficers', 'AuthorityOther']);
    }

    public function involve($p = null)
    {
        $this->send('involve', ['DisciplineId', 'InvolvedId', 'Remove']);
    }

    public function remove($p = null)
    {
        $this->send('remove', ['DisciplineId', 'Reason']);
    }
}
