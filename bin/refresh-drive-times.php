#!/usr/bin/env php
<?php

/**
 * Measures the drive area (DriveTime::MINUTES) of parks that are new, moved or last
 * measured over a year ago (ork_park_drivetime), for the Atlas drive gaps layer.
 * Pages never call openrouteservice themselves.
 *
 * Needs OPENROUTESERVICE_API_KEY in the site config (free: openrouteservice.org).
 * The first run measures every park and takes about 15 minutes; later runs
 * usually have nothing to do. Run it nightly:
 *
 *     15 9 * * * root php /path/to/ork/bin/refresh-drive-times.php >> /var/log/ork-drive-times.log 2>&1
 */

require_once dirname(__DIR__) . '/startup.php';

if (DriveTime::api_key() === '') {
    fwrite(STDERR, "OPENROUTESERVICE_API_KEY is not set; nothing measured.\n");
    exit(1);
}

$driveTime = Ork3::$Lib->drivetime;
$r = $driveTime->refresh_due_parks();
printf(
    "[%s] %d parks due, %d measured, %d with no road near the pin, %d failed%s\n",
    date('Y-m-d H:i:s'),
    $r['due'],
    $r['measured'],
    $r['unroutable'],
    $r['failed'],
    $driveTime->last_error === '' ? '' : '; last error: ' . $driveTime->last_error
);
exit($driveTime->last_error === '' ? 0 : 1);
