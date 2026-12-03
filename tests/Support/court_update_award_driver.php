<?php

declare(strict_types=1);

/**
 * Runs CourtAjax::update_award against the test database and prints its JSON
 * reply. A child process, because CourtAjax's jsonOut() exits.
 *
 * argv[1] is JSON: {uid, post, failRegaliaRead}. failRegaliaRead swaps in a
 * database connection on which every query of the court pieces table throws, as
 * a failed read (or regalia tables not yet deployed) does. The save meets it in
 * Regalia::lockCourtMaker, inside Court::updateAwardWithRegalia's transaction;
 * everything else, the transaction included, runs on that real connection.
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

final class FailingRegaliaReadDb extends YapoMysql
{
    public function DataSet($sql)
    {
        if (str_contains($sql, 'regalia_court_piece')) {
            throw new RuntimeException('read failed: ' . $sql);
        }

        return parent::DataSet($sql);
    }
}

// Swapped before the controller runs, so the Court it builds and Regalia's own
// reads share this one connection.
if (!empty($in['failRegaliaRead'])) {
    $GLOBALS['DB'] = new FailingRegaliaReadDb(DB_HOSTNAME, DB_DATABASE, DB_USERNAME, DB_PASSWORD);
}

$controller = new Controller_CourtAjax('update_award');
$controller->update_award();
