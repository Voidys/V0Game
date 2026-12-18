-- alliance hub: recruiting profile, invitations, operations, SOS, aid board, treasury, projects, renown,
-- shared fleet templates, mentorship, onboarding and campaign contributions
ALTER TABLE `%PREFIX%alliance`
  ADD COLUMN `ally_tagline` varchar(160) NOT NULL DEFAULT '',
  ADD COLUMN `ally_language` varchar(8) NOT NULL DEFAULT '',
  ADD COLUMN `ally_style` tinyint(3) unsigned NOT NULL DEFAULT 0,
  ADD COLUMN `ally_recruiting` tinyint(1) unsigned NOT NULL DEFAULT 1,
  ADD COLUMN `ally_newbie_friendly` tinyint(1) unsigned NOT NULL DEFAULT 0,
  ADD COLUMN `ally_crest` varchar(24) NOT NULL DEFAULT 'shield',
  ADD COLUMN `ally_crest_color` varchar(16) NOT NULL DEFAULT 'accent',
  ADD COLUMN `ally_apply_questions` varchar(600) NOT NULL DEFAULT '',
  ADD COLUMN `ally_renown` int(11) unsigned NOT NULL DEFAULT 0,
  ADD COLUMN `ally_treasury_metal` bigint(20) unsigned NOT NULL DEFAULT 0,
  ADD COLUMN `ally_treasury_crystal` bigint(20) unsigned NOT NULL DEFAULT 0,
  ADD COLUMN `ally_treasury_deuterium` bigint(20) unsigned NOT NULL DEFAULT 0;

ALTER TABLE `%PREFIX%users_settings`
  ADD COLUMN `notify_alliance_sos` tinyint(1) NOT NULL DEFAULT 1,
  ADD COLUMN `notify_alliance_ops` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `notify_alliance_invite` tinyint(1) NOT NULL DEFAULT 1,
  ADD COLUMN `notify_alliance_goals` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `notify_alliance_team` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `ally_mentor_optin` tinyint(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_invitations` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `alliance_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `invited_by` int(11) unsigned NOT NULL,
  `message` varchar(500) NOT NULL DEFAULT '',
  `created_at` int(11) NOT NULL DEFAULT 0,
  `expires_at` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `alliance_user` (`alliance_id`, `user_id`),
  KEY `user_expires` (`user_id`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_operations` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `alliance_id` int(11) unsigned NOT NULL,
  `created_by` int(11) unsigned NOT NULL,
  `type` varchar(16) NOT NULL DEFAULT 'strike',
  `title` varchar(100) NOT NULL DEFAULT '',
  `note` varchar(1000) NOT NULL DEFAULT '',
  `galaxy` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `system` smallint(5) unsigned NOT NULL DEFAULT 1,
  `planet` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `planet_type` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `target_time` int(11) unsigned NOT NULL DEFAULT 0,
  `status` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `closed_by` int(11) unsigned NOT NULL DEFAULT 0,
  `closed_at` int(11) unsigned NOT NULL DEFAULT 0,
  `debrief` varchar(1000) NOT NULL DEFAULT '',
  `reminded_at` int(11) unsigned NOT NULL DEFAULT 0,
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  `updated_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `alliance_status` (`alliance_id`, `status`, `target_time`),
  KEY `target_time` (`target_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_operation_signups` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `operation_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `role` varchar(16) NOT NULL DEFAULT 'attacker',
  `ready` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `note` varchar(200) NOT NULL DEFAULT '',
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  `updated_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `op_user` (`operation_id`, `user_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_sos` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `alliance_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `planet_id` int(11) unsigned NOT NULL DEFAULT 0,
  `galaxy` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `system` smallint(5) unsigned NOT NULL DEFAULT 0,
  `planet` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `planet_type` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `arrival_at` int(11) unsigned NOT NULL DEFAULT 0,
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  `expires_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `alliance_expires` (`alliance_id`, `expires_at`),
  KEY `user_created` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_sos_responses` (
  `sos_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`sos_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_aid` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `alliance_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `planet_id` int(11) unsigned NOT NULL,
  `resource` varchar(12) NOT NULL DEFAULT 'metal',
  `amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `note` varchar(200) NOT NULL DEFAULT '',
  `status` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `helper_id` int(11) unsigned NOT NULL DEFAULT 0,
  `helped_at` int(11) unsigned NOT NULL DEFAULT 0,
  `fulfilled_at` int(11) unsigned NOT NULL DEFAULT 0,
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  `expires_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `alliance_status` (`alliance_id`, `status`, `created_at`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_treasury_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `alliance_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL DEFAULT 0,
  `kind` varchar(24) NOT NULL DEFAULT 'donation',
  `target_user_id` int(11) unsigned NOT NULL DEFAULT 0,
  `metal` bigint(20) NOT NULL DEFAULT 0,
  `crystal` bigint(20) NOT NULL DEFAULT 0,
  `deuterium` bigint(20) NOT NULL DEFAULT 0,
  `note` varchar(200) NOT NULL DEFAULT '',
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `alliance_created` (`alliance_id`, `created_at`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_projects` (
  `alliance_id` int(11) unsigned NOT NULL,
  `project` varchar(32) NOT NULL,
  `purchased_by` int(11) unsigned NOT NULL DEFAULT 0,
  `purchased_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`alliance_id`, `project`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_contributions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `alliance_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `kind` varchar(24) NOT NULL DEFAULT 'donation',
  `points` int(11) unsigned NOT NULL DEFAULT 0,
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `alliance_created` (`alliance_id`, `created_at`),
  KEY `alliance_user` (`alliance_id`, `user_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_fleet_templates` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `alliance_id` int(11) unsigned NOT NULL,
  `created_by` int(11) unsigned NOT NULL DEFAULT 0,
  `name` varchar(40) NOT NULL DEFAULT '',
  `ships` varchar(500) NOT NULL DEFAULT '',
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  `updated_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `alliance_id` (`alliance_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_mentors` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `alliance_id` int(11) unsigned NOT NULL,
  `mentor_id` int(11) unsigned NOT NULL,
  `apprentice_id` int(11) unsigned NOT NULL,
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  `ended_at` int(11) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `alliance` (`alliance_id`),
  KEY `mentor` (`mentor_id`),
  KEY `apprentice` (`apprentice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%alliance_member_tasks` (
  `user_id` int(11) unsigned NOT NULL,
  `alliance_id` int(11) unsigned NOT NULL,
  `task` varchar(24) NOT NULL,
  `completed_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`user_id`, `alliance_id`, `task`),
  KEY `alliance_id` (`alliance_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%eng_alliance_goal_contrib` (
  `goal_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`goal_id`, `user_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `%PREFIX%cronjobs` (`cronjobID`, `name`, `isActive`, `min`, `hours`, `dom`, `month`, `dow`, `class`, `nextTime`, `lock`)
SELECT NULL, 'alliance', 1, '*/5', '*', '*', '*', '*', 'AllianceCronjob', 0, NULL FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `%PREFIX%cronjobs` WHERE `class` = 'AllianceCronjob');
