-- Claim time of a fleet event lock, so locks left behind by a killed worker can be reclaimed (NULL = admin lock or unlocked).
ALTER TABLE `%PREFIX%fleet_event`
  ADD COLUMN `lock_time` int(11) DEFAULT NULL AFTER `lock`;
