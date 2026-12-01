-- URL Click Tracker database schema (MySQL 5.7+ / MariaDB 10.3+)

CREATE TABLE IF NOT EXISTS `admin_users` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `failed_login_count` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admin_users_email` (`email`),
  KEY `idx_admin_users_locked_until` (`locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `affiliate_programs` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `website` varchar(255) DEFAULT NULL,
  `type` varchar(100) DEFAULT NULL,
  `company` varchar(190) NOT NULL,
  `products` varchar(255) DEFAULT NULL,
  `commission_value` decimal(10,4) DEFAULT NULL,
  `commission_type` enum('percent','flat','tiered','unknown') NOT NULL DEFAULT 'unknown',
  `affiliate_page_url` varchar(500) DEFAULT NULL,
  `network` varchar(120) DEFAULT NULL,
  `program_status` enum('active','paused','pending','rejected','unknown') NOT NULL DEFAULT 'unknown',
  `cookie_days` smallint(5) UNSIGNED DEFAULT NULL,
  `payout_terms` varchar(120) DEFAULT NULL,
  `currency` char(3) DEFAULT NULL,
  `payout_threshold` decimal(10,2) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_affiliate_company` (`company`),
  KEY `idx_affiliate_status` (`program_status`),
  KEY `idx_affiliate_network` (`network`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `links` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `affiliate_program_id` int(10) UNSIGNED DEFAULT NULL,
  `slug` varchar(140) NOT NULL,
  `name` varchar(190) NOT NULL,
  `destination_url` varchar(900) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_links_slug` (`slug`),
  KEY `idx_links_program` (`affiliate_program_id`),
  KEY `idx_links_active` (`active`),
  CONSTRAINT `fk_links_program` FOREIGN KEY (`affiliate_program_id`) REFERENCES `affiliate_programs` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `clicks` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `link_id` int(10) UNSIGNED NOT NULL,
  `clicked_at` datetime NOT NULL DEFAULT current_timestamp(),
  `source_url` varchar(900) DEFAULT NULL,
  `position_key` varchar(190) DEFAULT NULL,
  `referrer` varchar(900) DEFAULT NULL,
  `ip_hash` char(64) DEFAULT NULL,
  `user_agent` varchar(512) DEFAULT NULL,
  `device_type` varchar(12) DEFAULT NULL,
  `os_family` varchar(32) DEFAULT NULL,
  `os_major` smallint(5) UNSIGNED DEFAULT NULL,
  `browser_family` varchar(32) DEFAULT NULL,
  `browser_major` smallint(5) UNSIGNED DEFAULT NULL,
  `is_webview` tinyint(1) NOT NULL DEFAULT 0,
  `ua_hash` char(64) DEFAULT NULL,
  `is_bot` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_clicks_clicked_at` (`clicked_at`),
  KEY `idx_clicks_link_id` (`link_id`),
  KEY `idx_clicks_source_url` (`source_url`(255)),
  KEY `idx_clicks_position_key` (`position_key`),
  KEY `idx_clicks_ip_hash` (`ip_hash`),
  KEY `idx_clicks_iphash_clickedat` (`ip_hash`,`clicked_at`),
  KEY `idx_clicks_iphash_link_clickedat` (`ip_hash`,`link_id`,`clicked_at`),
  KEY `idx_clicks_dedupe` (`link_id`,`ip_hash`,`clicked_at`,`position_key`),
  KEY `idx_clicks_device_type` (`device_type`),
  KEY `idx_clicks_os_family` (`os_family`),
  KEY `idx_clicks_browser_family` (`browser_family`),
  CONSTRAINT `fk_clicks_link` FOREIGN KEY (`link_id`) REFERENCES `links` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `click_meta` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `click_id` bigint(20) UNSIGNED NOT NULL,
  `meta_key` varchar(190) NOT NULL,
  `meta_value` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_click_key` (`click_id`,`meta_key`),
  KEY `idx_click_meta_click_id` (`click_id`),
  KEY `idx_click_meta_key` (`meta_key`),
  CONSTRAINT `fk_click_meta_click` FOREIGN KEY (`click_id`) REFERENCES `clicks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ta_migrations` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `filename` varchar(190) NOT NULL,
  `applied_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ta_migrations_filename` (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
