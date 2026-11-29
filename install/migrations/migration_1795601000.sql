-- open offers are found by "buyer_fleet_id IS NULL" (navigation counter of the marketplace badge, offer list)
ALTER TABLE `%PREFIX%trades` ADD KEY `buyer_fleet_id` (`buyer_fleet_id`);
