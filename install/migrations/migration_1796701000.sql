-- staff notes: internal, append-only notes of the game team on a player (optionally tied to a review, ticket, sanction or report); the author may edit a note for 15 minutes, admins may delete (audited)
CREATE TABLE IF NOT EXISTS `%PREFIX%staff_notes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `author_id` int(10) unsigned NOT NULL,
  `created` int(10) unsigned NOT NULL,
  `edited` int(10) unsigned NULL DEFAULT NULL,
  `body` varchar(2000) NOT NULL,
  `ref_type` varchar(16) NULL DEFAULT NULL,
  `ref_id` int(10) unsigned NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_created` (`user_id`, `created`),
  KEY `author_id` (`author_id`)
) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
