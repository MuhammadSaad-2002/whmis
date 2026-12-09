-- Select the Tradentra database before importing. Additive; does not backfill payouts.
CREATE TABLE IF NOT EXISTS `customer_monthly_incentive_rates` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `customer_id` BIGINT UNSIGNED NOT NULL,
    `product_id` BIGINT UNSIGNED NULL,
    `effective_month` DATE NOT NULL,
    `mode` VARCHAR(12) NOT NULL,
    `rate` BIGINT UNSIGNED NOT NULL,
    `created_by` BIGINT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `customer_incentive_rates_scope` (`customer_id`, `effective_month`, `product_id`),
    CONSTRAINT `customer_monthly_incentive_rates_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `customer_monthly_incentive_rates_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `customer_monthly_incentive_rates_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_monthly_incentive_payouts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `customer_id` BIGINT UNSIGNED NOT NULL,
    `incentive_month` DATE NOT NULL,
    `paid_on` DATE NOT NULL,
    `amount_paisa` BIGINT UNSIGNED NOT NULL,
    `historical` TINYINT(1) NOT NULL,
    `account_id` BIGINT UNSIGNED NULL,
    `reference` VARCHAR(120) NOT NULL,
    `notes` VARCHAR(500) NULL,
    `request_key` CHAR(36) NOT NULL UNIQUE,
    `reference_key` VARCHAR(64) NOT NULL UNIQUE,
    `basis` JSON NULL,
    `created_by` BIGINT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reversed_at` TIMESTAMP NULL,
    `reversed_by` BIGINT UNSIGNED NULL,
    `reversal_reason` VARCHAR(500) NULL,
    KEY `customer_incentive_payouts_month` (`customer_id`, `incentive_month`),
    CONSTRAINT `customer_monthly_incentive_payouts_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `customer_monthly_incentive_payouts_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `financial_accounts` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `customer_monthly_incentive_payouts_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `customer_monthly_incentive_payouts_reversed_by_foreign` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_09_000100_create_customer_monthly_incentives', COALESCE(MAX(`batch`), 0) + 1
FROM `migrations`
HAVING NOT EXISTS (
    SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_09_000100_create_customer_monthly_incentives'
);
