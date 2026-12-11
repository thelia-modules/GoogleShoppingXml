<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\GoogleShoppingXml;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/*
 * Plays the 4.2.0 update script on the feed table in the shape of the previous version. A DDL statement commits
 * the transaction of the test, so this test runs without one and puts the table back in its final shape. Separate
 * processes: the stubs the other unit tests of the module declare would shadow the real Propel classes.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedOpenAiSchemaUpdateTest extends IntegrationTestCase
{
    private const COLUMNS = ['openai_enabled', 'openai_target_countries', 'openai_store_country'];

    protected bool $useTransaction = false;

    private ConnectionInterface $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = Propel::getConnection('TheliaMain');
    }

    protected function tearDown(): void
    {
        $this->playUpdateScript();

        parent::tearDown();
    }

    public function testTheScriptAddsTheColumnsToATableInTheShapeOfThePreviousVersion(): void
    {
        $this->dropColumns();
        self::assertSame([], $this->existingColumns());

        $this->playUpdateScript();

        self::assertEqualsCanonicalizing(self::COLUMNS, array_keys($this->existingColumns()));
        $columns = $this->existingColumns();
        self::assertSame('0', $this->unquoted($columns['openai_enabled']['COLUMN_DEFAULT']));
        self::assertSame('US', $this->unquoted($columns['openai_target_countries']['COLUMN_DEFAULT']));
        self::assertSame('US', $this->unquoted($columns['openai_store_country']['COLUMN_DEFAULT']));
        self::assertSame('varchar', $columns['openai_target_countries']['DATA_TYPE']);
        self::assertSame('255', (string) $columns['openai_target_countries']['CHARACTER_MAXIMUM_LENGTH']);
        self::assertSame('char', $columns['openai_store_country']['DATA_TYPE']);
        self::assertSame('2', (string) $columns['openai_store_country']['CHARACTER_MAXIMUM_LENGTH']);
        foreach ($columns as $column) {
            self::assertSame('NO', $column['IS_NULLABLE']);
        }
    }

    public function testThePostUpdateHookAddsTheColumnsMissingAfterAnUpdateThatFailed(): void
    {
        $this->dropColumns();
        self::assertSame([], $this->existingColumns());

        (new GoogleShoppingXml())->postUpdate('4.1.5', '4.2.0');

        self::assertEqualsCanonicalizing(self::COLUMNS, array_keys($this->existingColumns()));
    }

    public function testTheUpdateLeavesTheSchemaScriptToThePostUpdateHook(): void
    {
        $this->dropColumns();

        (new GoogleShoppingXml())->update('4.1.5', '4.2.0', $this->database);

        self::assertSame([], $this->existingColumns(), 'No ALTER runs inside the transaction of the update.');
    }

    public function testTheScriptDoesNothingForAModuleNeverActivated(): void
    {
        $this->database->exec('RENAME TABLE `googleshoppingxml_feed` TO `googleshoppingxml_feed_kept_aside`');

        try {
            $this->playUpdateScript();

            self::assertSame(0, (int) $this->database->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'googleshoppingxml_feed'")->fetchColumn());
        } finally {
            $this->database->exec('RENAME TABLE `googleshoppingxml_feed_kept_aside` TO `googleshoppingxml_feed`');
        }
    }

    public function testTheScriptKeepsTheFeedsOfThePreviousVersion(): void
    {
        $this->dropColumns();
        $this->database->exec(
            'INSERT INTO `googleshoppingxml_feed` (`label`, `lang_id`, `currency_id`, `country_id`)'
            .' SELECT \'schema-update-feed\', (SELECT MIN(`id`) FROM `lang`), (SELECT MAX(`id`) FROM `currency`), (SELECT MAX(`id`) FROM `country`)',
        );
        $feedId = (int) $this->database->lastInsertId();
        $before = $this->feed($feedId);

        try {
            $this->playUpdateScript();

            $after = $this->feed($feedId);
            self::assertSame($before, array_intersect_key($after, $before));
            self::assertSame(['0', 'US', 'US'], [(string) $after['openai_enabled'], $after['openai_target_countries'], $after['openai_store_country']]);
        } finally {
            $this->database->exec(\sprintf('DELETE FROM `googleshoppingxml_feed` WHERE `id` = %d', $feedId));
        }
    }

    public function testTheScriptCanBePlayedAgain(): void
    {
        $this->dropColumns();

        $this->playUpdateScript();
        $this->playUpdateScript();

        self::assertCount(3, $this->existingColumns());
    }

    public function testTheScriptKeepsTheDefaultOfAnExistingColumn(): void
    {
        $this->playUpdateScript();
        $this->database->exec("ALTER TABLE `googleshoppingxml_feed` ALTER COLUMN `openai_store_country` SET DEFAULT 'CA'");

        try {
            $this->playUpdateScript();

            self::assertSame('CA', $this->unquoted($this->existingColumns()['openai_store_country']['COLUMN_DEFAULT']));
        } finally {
            $this->database->exec("ALTER TABLE `googleshoppingxml_feed` ALTER COLUMN `openai_store_country` SET DEFAULT 'US'");
        }
    }

    public function testTheScriptWritesNoData(): void
    {
        $script = (string) file_get_contents(__DIR__.'/../Config/update/4.2.0.sql');

        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|TRUNCATE|DROP)\b/i', $script);
    }

    /** MariaDB reports a text default with its quotes, MySQL without. */
    private function unquoted(mixed $default): string
    {
        return trim((string) $default, "'");
    }

    private function playUpdateScript(): void
    {
        $script = (string) file_get_contents(__DIR__.'/../Config/update/4.2.0.sql');
        $script = (string) preg_replace('/^--.*$/m', '', $script);

        foreach (array_filter(array_map('trim', explode(";\n", $script))) as $statement) {
            $this->database->exec($statement);
        }
    }

    private function dropColumns(): void
    {
        // Rebuild first: each instant ADD or DROP COLUMN leaves metadata in the table, and repeated runs on the
        // same database end in "Row size too large" on MariaDB.
        $this->database->exec('ALTER TABLE `googleshoppingxml_feed` FORCE');

        foreach (array_keys($this->existingColumns()) as $column) {
            $this->database->exec(\sprintf('ALTER TABLE `googleshoppingxml_feed` DROP COLUMN `%s`', $column));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function feed(int $feedId): array
    {
        $statement = $this->database->prepare('SELECT * FROM `googleshoppingxml_feed` WHERE `id` = ?');
        $statement->execute([$feedId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function existingColumns(): array
    {
        $statement = $this->database->prepare(
            'SELECT COLUMN_NAME, COLUMN_DEFAULT, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE FROM information_schema.COLUMNS'
            .' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'googleshoppingxml_feed\' AND COLUMN_NAME LIKE \'openai\\_%\'',
        );
        $statement->execute();

        $columns = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $columns[$row['COLUMN_NAME']] = $row;
        }

        return $columns;
    }
}
