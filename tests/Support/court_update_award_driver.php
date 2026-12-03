<?php

declare(strict_types=1);

/**
 * Runs CourtAjax::update_award against the test database and prints its JSON
 * reply. A child process, because CourtAjax's jsonOut() exits.
 *
 * argv[1] is JSON: {uid, post, failRegaliaRead}. failRegaliaRead makes every
 * Model_Regalia::court_state() throw, as a failed read (or regalia tables not
 * yet deployed) does.
 */

$in = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

require __DIR__ . '/../bootstrap.php';

if (!defined('UIR')) {
    define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');
}

$_POST = $in['post'] ?? [];
$_GET = [];
$_REQUEST = $_POST;

$DONOTWEBSERVICE = true;
$Settings = new Settings();
$Session = new Session();
$Request = new Request();
if ((int) $in['uid'] > 0) {
    $Session->user_id = (int) $in['uid'];
}

require_once DIR_CONTROLLER . 'controller.CourtAjax.php';
require_once DIR_MODEL . 'model.Regalia.php';

final class FailingRegaliaReadModel extends Model_Regalia
{
    public function court_state(int $courtAwardId): array
    {
        throw new RuntimeException('read failed: SELECT court_award_id, garment FROM ork_regalia_court_piece');
    }
}

final class CourtAjaxUpdateAwardDriver extends Controller_CourtAjax
{
    public bool $failRegaliaRead = false;

    public function load_model($name)
    {
        parent::load_model($name);
        if ($name === 'Regalia' && $this->failRegaliaRead) {
            $this->Regalia = new FailingRegaliaReadModel();
        }
    }
}

$controller = new CourtAjaxUpdateAwardDriver('update_award');
$controller->failRegaliaRead = !empty($in['failRegaliaRead']);
$controller->update_award();
