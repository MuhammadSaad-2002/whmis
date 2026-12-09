-- Run after 2026_12_09_create_customer_monthly_incentives.sql on manual installs.
SET @monthly_rule_name_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'customer_monthly_incentive_rates' AND COLUMN_NAME = 'name'),
    'SELECT 1',
    'ALTER TABLE `customer_monthly_incentive_rates` ADD COLUMN `name` VARCHAR(120) NULL'
);
PREPARE monthly_rule_name_stmt FROM @monthly_rule_name_ddl;
EXECUTE monthly_rule_name_stmt;
DEALLOCATE PREPARE monthly_rule_name_stmt;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_09_000200_add_name_to_customer_monthly_incentive_rates', COALESCE(MAX(`batch`), 0) + 1
FROM `migrations`
HAVING NOT EXISTS (
    SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_09_000200_add_name_to_customer_monthly_incentive_rates'
);
