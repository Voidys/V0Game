ALTER TABLE `%PREFIX%log`
  ADD COLUMN `action` varchar(32) NOT NULL DEFAULT '' AFTER `universe`,
  ADD COLUMN `reason` varchar(255) NOT NULL DEFAULT '' AFTER `action`,
  ADD KEY `admin` (`admin`),
  ADD KEY `target` (`target`);
