-- ---------------------------------------------------------------------
-- googleshoppingxml_feed: the settings of the OpenAI product feed.
-- Each column is added only when the table exists and the column is missing, so the script can be played again,
-- also for a module registered but never activated (its tables are created on activation).
-- ---------------------------------------------------------------------

SET @statement = (SELECT IF(
    (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'googleshoppingxml_feed') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'googleshoppingxml_feed' AND COLUMN_NAME = 'openai_enabled') = 0,
    'ALTER TABLE `googleshoppingxml_feed` ADD COLUMN `openai_enabled` TINYINT NOT NULL DEFAULT 0',
    'DO 0'
));
PREPARE gsx_statement FROM @statement;
EXECUTE gsx_statement;
DEALLOCATE PREPARE gsx_statement;

SET @statement = (SELECT IF(
    (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'googleshoppingxml_feed') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'googleshoppingxml_feed' AND COLUMN_NAME = 'openai_target_countries') = 0,
    'ALTER TABLE `googleshoppingxml_feed` ADD COLUMN `openai_target_countries` VARCHAR(255) NOT NULL DEFAULT ''US''',
    'DO 0'
));
PREPARE gsx_statement FROM @statement;
EXECUTE gsx_statement;
DEALLOCATE PREPARE gsx_statement;

SET @statement = (SELECT IF(
    (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'googleshoppingxml_feed') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'googleshoppingxml_feed' AND COLUMN_NAME = 'openai_store_country') = 0,
    'ALTER TABLE `googleshoppingxml_feed` ADD COLUMN `openai_store_country` CHAR(2) NOT NULL DEFAULT ''US''',
    'DO 0'
));
PREPARE gsx_statement FROM @statement;
EXECUTE gsx_statement;
DEALLOCATE PREPARE gsx_statement;
