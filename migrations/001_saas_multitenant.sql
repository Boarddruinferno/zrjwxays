-- =====================================================================
-- МИГРАЦИЯ 001: SaaS Multi-Tenancy + Биллинг
-- Проект: botsecrets.ru
-- Описание: Добавление таблиц пользователей, биллинга, pending_memory,
--           привязка существующих таблиц к user_id
-- =====================================================================

-- 1. Таблица пользователей (мультитенантность + биллинг)
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(100) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255) DEFAULT NULL,
    `balance` DECIMAL(12,4) NOT NULL DEFAULT 0.0000 COMMENT 'Баланс в рублях',
    `is_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_balance` (`balance`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Администратор по умолчанию (пароль: sA3rM3fI0f)
INSERT IGNORE INTO `users` (`id`, `username`, `password_hash`, `email`, `balance`, `is_admin`)
VALUES (1, 'admin', '$2y$10$default_hash_replace_on_first_login', 'admin@botsecrets.ru', 10000.0000, 1);

-- 3. ALTER существующих таблиц: привязка user_id

-- ai_category_settings: меняем движок + добавляем user_id
ALTER TABLE `ai_category_settings` ENGINE=InnoDB;

-- Добавляем auto increment PK если его нет
-- Сначала удаляем старый primary key (category), добавляем id + user_id
ALTER TABLE `ai_category_settings`
    DROP PRIMARY KEY,
    ADD COLUMN `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY FIRST,
    ADD COLUMN `user_id` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`,
    ADD UNIQUE KEY `uk_user_category` (`user_id`, `category`),
    ADD INDEX `idx_category` (`category`);

-- ai_knowledge_base: добавляем user_id
ALTER TABLE `ai_knowledge_base` ENGINE=InnoDB;
ALTER TABLE `ai_knowledge_base`
    ADD COLUMN `user_id` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`,
    ADD INDEX `idx_user_cat` (`user_id`, `category`);

-- ai_memory: добавляем user_id (создаём если нет)
CREATE TABLE IF NOT EXISTS `ai_memory` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `category` VARCHAR(50),
    `question` TEXT,
    `answer` TEXT,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FULLTEXT KEY `memory_search` (`question`, `answer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `ai_memory` ENGINE=InnoDB;
ALTER TABLE `ai_memory`
    ADD COLUMN `user_id` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`,
    ADD INDEX `idx_mem_user_cat` (`user_id`, `category`);

-- token_usage: добавляем user_id и расширяем поля
ALTER TABLE `token_usage` ENGINE=InnoDB;
ALTER TABLE `token_usage`
    ADD COLUMN `user_id` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`,
    ADD COLUMN `model_used` VARCHAR(50) DEFAULT NULL AFTER `request_type`,
    ADD COLUMN `cost_rub` DECIMAL(10,6) DEFAULT 0 AFTER `output_tokens`,
    ADD INDEX `idx_tu_user` (`user_id`);

-- Переименовываем estimated_cost -> можно оставить для обратной совместимости

-- 4. Pending Memory (LLM-as-a-Judge)
CREATE TABLE IF NOT EXISTS `pending_memory` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `category` VARCHAR(50),
    `question` TEXT,
    `answer` TEXT,
    `status` ENUM('pending','approved','rejected') DEFAULT 'pending',
    `judge_comment` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_pm_status` (`status`),
    INDEX `idx_pm_user` (`user_id`, `category`),
    CONSTRAINT `fk_pm_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Транзакции оплаты
CREATE TABLE IF NOT EXISTS `payment_transactions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `transaction_id` VARCHAR(100) NOT NULL UNIQUE,
    `amount` DECIMAL(12,2) NOT NULL,
    `currency` VARCHAR(10) DEFAULT 'RUB',
    `status` ENUM('pending','completed','failed') DEFAULT 'pending',
    `mnt_operation_id` VARCHAR(100) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `completed_at` TIMESTAMP NULL DEFAULT NULL,
    INDEX `idx_pt_user` (`user_id`),
    CONSTRAINT `fk_pt_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Qdrant sync log
CREATE TABLE IF NOT EXISTS `qdrant_sync_log` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `knowledge_base_id` INT UNSIGNED DEFAULT NULL,
    `pending_memory_id` INT UNSIGNED DEFAULT NULL,
    `qdrant_point_id` VARCHAR(100) NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `category` VARCHAR(50),
    `synced_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_qs_user` (`user_id`, `category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- ГОТОВО. Все существующие данные сохранены, user_id=1 (admin) по умолчанию.
-- =====================================================================
