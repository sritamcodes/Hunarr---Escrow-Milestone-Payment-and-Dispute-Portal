-- HUNARR Database Schema & Seed Data
-- Problem Statement #72: Freelance/Marketplace Escrow & Milestone Payment Workflow
-- Engine: InnoDB | Charset: utf8mb4 | Money: DECIMAL(12,2) | Time: UTC DATETIME

CREATE DATABASE IF NOT EXISTS `hunarr`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `hunarr`;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `audit_logs`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `dispute_resolutions`;
DROP TABLE IF EXISTS `dispute_attachments`;
DROP TABLE IF EXISTS `dispute_messages`;
DROP TABLE IF EXISTS `disputes`;
DROP TABLE IF EXISTS `submission_attachments`;
DROP TABLE IF EXISTS `milestone_submissions`;
DROP TABLE IF EXISTS `ledger_entries`;
DROP TABLE IF EXISTS `transactions`;
DROP TABLE IF EXISTS `escrow_accounts`;
DROP TABLE IF EXISTS `wallets`;
DROP TABLE IF EXISTS `milestones`;
DROP TABLE IF EXISTS `project_invitations`;
DROP TABLE IF EXISTS `projects`;
DROP TABLE IF EXISTS `users`;

SET FOREIGN_KEY_CHECKS = 1;

-- 1. users
CREATE TABLE `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('client','freelancer','admin') NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. projects
CREATE TABLE `projects` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id` BIGINT UNSIGNED NOT NULL,
  `freelancer_id` BIGINT UNSIGNED NULL,
  `title` VARCHAR(180) NOT NULL,
  `description` TEXT NOT NULL,
  `total_budget` DECIMAL(12,2) NOT NULL,
  `status` ENUM('DRAFT','INVITED','ACTIVE','COMPLETED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_projects_client` (`client_id`),
  KEY `idx_projects_freelancer` (`freelancer_id`),
  CONSTRAINT `fk_projects_client` FOREIGN KEY (`client_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_projects_freelancer` FOREIGN KEY (`freelancer_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. project_invitations
CREATE TABLE `project_invitations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `freelancer_id` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('PENDING','ACCEPTED','DECLINED') NOT NULL DEFAULT 'PENDING',
  `invited_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `responded_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invitation_project_freelancer` (`project_id`, `freelancer_id`),
  KEY `idx_invitations_freelancer` (`freelancer_id`),
  CONSTRAINT `fk_invitations_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invitations_freelancer` FOREIGN KEY (`freelancer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. milestones
CREATE TABLE `milestones` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `description` TEXT NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `deadline_utc` DATETIME NOT NULL,
  `status` ENUM(
    'PENDING',
    'FUNDED',
    'IN_PROGRESS',
    'SUBMITTED',
    'UNDER_REVIEW',
    'REVISION_REQUESTED',
    'APPROVED',
    'PAID',
    'DISPUTED',
    'RESOLVED'
  ) NOT NULL DEFAULT 'PENDING',
  `paid_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_milestones_project` (`project_id`),
  CONSTRAINT `chk_milestones_amount` CHECK (`amount` > 0),
  CONSTRAINT `fk_milestones_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. wallets
CREATE TABLE `wallets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `available_balance` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wallets_user` (`user_id`),
  CONSTRAINT `chk_wallets_balance` CHECK (`available_balance` >= 0),
  CONSTRAINT `fk_wallets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. escrow_accounts
CREATE TABLE `escrow_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `total_deposited` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `locked_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `released_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `refunded_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_escrow_project` (`project_id`),
  CONSTRAINT `fk_escrow_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. transactions
CREATE TABLE `transactions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reference` VARCHAR(64) NOT NULL,
  `actor_id` BIGINT UNSIGNED NOT NULL,
  `idempotency_key` VARCHAR(100) NOT NULL,
  `project_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `milestone_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `type` VARCHAR(48) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'COMPLETED',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_transactions_reference` (`reference`),
  UNIQUE KEY `uq_transactions_idempotency` (`actor_id`, `idempotency_key`),
  KEY `idx_transactions_project` (`project_id`),
  KEY `idx_transactions_milestone` (`milestone_id`),
  CONSTRAINT `chk_transactions_amount` CHECK (`amount` > 0),
  CONSTRAINT `fk_transactions_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_transactions_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_transactions_milestone` FOREIGN KEY (`milestone_id`) REFERENCES `milestones` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. ledger_entries
CREATE TABLE `ledger_entries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `transaction_id` BIGINT UNSIGNED NOT NULL,
  `wallet_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `escrow_account_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `milestone_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `entry_type` ENUM('DEBIT','CREDIT') NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ledger_tx` (`transaction_id`),
  KEY `idx_ledger_wallet` (`wallet_id`),
  KEY `idx_ledger_escrow` (`escrow_account_id`),
  CONSTRAINT `chk_ledger_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_ledger_account_xor` CHECK (
    (`wallet_id` IS NOT NULL AND `escrow_account_id` IS NULL)
    OR (`wallet_id` IS NULL AND `escrow_account_id` IS NOT NULL)
  ),
  CONSTRAINT `fk_ledger_tx` FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ledger_wallet` FOREIGN KEY (`wallet_id`) REFERENCES `wallets` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ledger_escrow` FOREIGN KEY (`escrow_account_id`) REFERENCES `escrow_accounts` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ledger_milestone` FOREIGN KEY (`milestone_id`) REFERENCES `milestones` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. milestone_submissions
CREATE TABLE `milestone_submissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `milestone_id` BIGINT UNSIGNED NOT NULL,
  `freelancer_id` BIGINT UNSIGNED NOT NULL,
  `version_no` INT UNSIGNED NOT NULL,
  `notes` TEXT NOT NULL,
  `review_feedback` TEXT NULL DEFAULT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'SUBMITTED',
  `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_submission_milestone_version` (`milestone_id`, `version_no`),
  KEY `idx_submissions_freelancer` (`freelancer_id`),
  CONSTRAINT `fk_submissions_milestone` FOREIGN KEY (`milestone_id`) REFERENCES `milestones` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_submissions_freelancer` FOREIGN KEY (`freelancer_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. submission_attachments
CREATE TABLE `submission_attachments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `submission_id` BIGINT UNSIGNED NOT NULL,
  `uploaded_by` BIGINT UNSIGNED NOT NULL,
  `original_name` VARCHAR(255) NOT NULL,
  `stored_name` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(120) NOT NULL,
  `size_bytes` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sub_att_submission` (`submission_id`),
  CONSTRAINT `fk_sub_att_submission` FOREIGN KEY (`submission_id`) REFERENCES `milestone_submissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sub_att_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. disputes
CREATE TABLE `disputes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `milestone_id` BIGINT UNSIGNED NOT NULL,
  `opened_by` BIGINT UNSIGNED NOT NULL,
  `category` VARCHAR(80) NOT NULL,
  `reason` TEXT NOT NULL,
  `disputed_amount` DECIMAL(12,2) NOT NULL,
  `status` ENUM('OPEN','UNDER_REVIEW','RESOLVED','CLOSED') NOT NULL DEFAULT 'OPEN',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_disputes_project` (`project_id`),
  KEY `idx_disputes_milestone` (`milestone_id`),
  CONSTRAINT `fk_disputes_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_disputes_milestone` FOREIGN KEY (`milestone_id`) REFERENCES `milestones` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_disputes_opener` FOREIGN KEY (`opened_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. dispute_messages
CREATE TABLE `dispute_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `dispute_id` BIGINT UNSIGNED NOT NULL,
  `sender_id` BIGINT UNSIGNED NOT NULL,
  `message` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dispute_msg_dispute` (`dispute_id`),
  CONSTRAINT `fk_dispute_msg_dispute` FOREIGN KEY (`dispute_id`) REFERENCES `disputes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_dispute_msg_sender` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. dispute_attachments
CREATE TABLE `dispute_attachments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `dispute_id` BIGINT UNSIGNED NOT NULL,
  `uploaded_by` BIGINT UNSIGNED NOT NULL,
  `original_name` VARCHAR(255) NOT NULL,
  `stored_name` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(120) NOT NULL,
  `size_bytes` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dispute_att_dispute` (`dispute_id`),
  CONSTRAINT `fk_dispute_att_dispute` FOREIGN KEY (`dispute_id`) REFERENCES `disputes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_dispute_att_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. dispute_resolutions
CREATE TABLE `dispute_resolutions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `dispute_id` BIGINT UNSIGNED NOT NULL,
  `admin_id` BIGINT UNSIGNED NOT NULL,
  `decision` ENUM('FULL_PAYOUT','FULL_REFUND','PARTIAL_SPLIT') NOT NULL,
  `freelancer_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `client_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `remarks` TEXT NOT NULL,
  `resolved_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dispute_resolution` (`dispute_id`),
  CONSTRAINT `fk_resolution_dispute` FOREIGN KEY (`dispute_id`) REFERENCES `disputes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_resolution_admin` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. notifications
CREATE TABLE `notifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `body` TEXT NOT NULL,
  `link` VARCHAR(255) NOT NULL DEFAULT '',
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user_read` (`user_id`, `is_read`),
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. audit_logs
CREATE TABLE `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `action` VARCHAR(80) NOT NULL,
  `entity_type` VARCHAR(60) NOT NULL,
  `entity_id` BIGINT UNSIGNED NOT NULL,
  `metadata_json` JSON NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_entity` (`entity_type`, `entity_id`),
  KEY `idx_audit_actor` (`actor_id`),
  CONSTRAINT `fk_audit_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- SEED DATA (Admin-Only Seed: admin@hunarr.demo / Admin@1234)
-- ============================================================================

INSERT INTO `users` (`id`, `name`, `email`, `password_hash`, `role`, `created_at`) VALUES
  (1, 'Hunarr Ops', 'admin@hunarr.demo', '$2y$10$hi2tiqclq8t1APVbC9CloO6z5HSHMyKWetB7AGu0X9lOUkO9W98T.', 'admin', UTC_TIMESTAMP());

INSERT INTO `wallets` (`id`, `user_id`, `available_balance`, `updated_at`) VALUES
  (1, 1, 0.00, UTC_TIMESTAMP());

INSERT INTO `audit_logs` (`actor_id`, `action`, `entity_type`, `entity_id`, `metadata_json`, `created_at`) VALUES
  (1, 'ADMIN_SEEDED', 'user', 1, JSON_OBJECT('email', 'admin@hunarr.demo', 'role', 'admin'), UTC_TIMESTAMP());
