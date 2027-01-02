-- Atlas "drive gaps": the area reachable by car from each active park
-- within DriveTime::limit_seconds(), from openrouteservice. Filled by bin/refresh-drive-times.php
-- (cron); pages only read it. One row per park; truncate-safe (the next runs
-- refill it). lat/lng are where the park was when measured, so a park that
-- moves is measured again; so is every park when the limit changes. rings is NULL when no road was found near the pin.
CREATE TABLE IF NOT EXISTS ork_park_drivetime (
    park_id     INT NOT NULL,
    lat         DECIMAL(9,5) NOT NULL,
    lng         DECIMAL(9,5) NOT NULL,
    seconds     SMALLINT NOT NULL,
    rings       MEDIUMTEXT NULL,
    fetched_at  DATETIME NOT NULL,
    PRIMARY KEY (park_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
