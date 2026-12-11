<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\Feed\FeedRow;
use GoogleShoppingXml\Feed\FeedRowReader;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/*
 * Needs the prepared test database (composer test:prepare) with the module active. Each test runs in its own
 * process: the other tests of the module declare stand-ins for Propel classes that the kernel must not see.
 */
final class FeedRowReaderOpenAiTest extends IntegrationTestCase
{
    private const LOCALE = 'en_US';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAttributeTitlesAndCombinationCountsComeWithTheRows(): void
    {
        $sizeId = $this->insert('INSERT INTO attribute (position) VALUES (1)');
        $this->insert('INSERT INTO attribute_i18n (id, locale, title) VALUES (?, ?, ?)', [$sizeId, self::LOCALE, 'Size']);
        $colorId = $this->insert('INSERT INTO attribute (position) VALUES (2)');
        $this->insert('INSERT INTO attribute_i18n (id, locale, title) VALUES (?, ?, ?)', [$colorId, self::LOCALE, 'Color']);
        $sizeValueId = $this->attributeValue($sizeId, 'M');
        $colorValueId = $this->attributeValue($colorId, 'Black');
        $otherSizeValueId = $this->attributeValue($sizeId, 'L');

        $variantProductId = $this->product('GSX-OPENAI-VARIANTS');
        $first = $this->combination($variantProductId, 'GSX-OPENAI-V1', [$sizeValueId => $sizeId, $colorValueId => $colorId]);
        $second = $this->combination($variantProductId, 'GSX-OPENAI-V2', [$otherSizeValueId => $sizeId]);
        $notRead = $this->combination($variantProductId, 'GSX-OPENAI-V3', []);
        $this->insert('INSERT INTO googleshoppingxml_product_excluded (pse_id, is_excluded) VALUES (?, 1)', [$notRead]);

        $simpleProductId = $this->product('GSX-OPENAI-SIMPLE');
        $simple = $this->combination($simpleProductId, 'GSX-OPENAI-S1', []);

        $rows = [];
        foreach ((new FeedRowReader())->batches(self::LOCALE, 1, 1.0, []) as $batch) {
            foreach ($batch as $row) {
                $rows[$row->productSaleElementsId] = $row;
            }
        }

        self::assertInstanceOf(FeedRow::class, $rows[$first]);
        self::assertSame(
            [
                ['attribute_id' => $sizeId, 'value_id' => $sizeValueId, 'title' => 'M', 'attribute_title' => 'Size'],
                ['attribute_id' => $colorId, 'value_id' => $colorValueId, 'title' => 'Black', 'attribute_title' => 'Color'],
            ],
            $rows[$first]->attributeValues,
        );
        self::assertSame('Size', $rows[$second]->attributeValues[0]['attribute_title']);
        self::assertSame(3, $rows[$first]->productCombinationCount);
        self::assertSame(3, $rows[$second]->productCombinationCount);
        self::assertSame(3, $rows[$notRead]->productCombinationCount);
        self::assertTrue($rows[$notRead]->isExcluded);
        self::assertSame(1, $rows[$simple]->productCombinationCount);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAMissingAttributeTitleIsAnEmptyString(): void
    {
        $attributeId = $this->insert('INSERT INTO attribute (position) VALUES (3)');
        $valueId = $this->attributeValue($attributeId, 'Red');
        $combinationId = $this->combination($this->product('GSX-OPENAI-UNTITLED'), 'GSX-OPENAI-U1', [$valueId => $attributeId]);

        foreach ((new FeedRowReader())->batches(self::LOCALE, 1, 1.0, []) as $batch) {
            foreach ($batch as $row) {
                if ($row->productSaleElementsId === $combinationId) {
                    self::assertSame('', $row->attributeValues[0]['attribute_title']);
                    self::assertSame('Red', $row->attributeValues[0]['title']);

                    return;
                }
            }
        }
        self::fail('The combination was not read.');
    }

    private function attributeValue(int $attributeId, string $title): int
    {
        $valueId = $this->insert('INSERT INTO attribute_av (attribute_id, position) VALUES (?, 1)', [$attributeId]);
        $this->insert('INSERT INTO attribute_av_i18n (id, locale, title) VALUES (?, ?, ?)', [$valueId, self::LOCALE, $title]);

        return $valueId;
    }

    private function product(string $reference): int
    {
        $productId = $this->insert('INSERT INTO product (ref, visible, tax_rule_id) VALUES (?, 1, 1)', [$reference]);
        $this->insert('INSERT INTO product_i18n (id, locale, title) VALUES (?, ?, ?)', [$productId, self::LOCALE, $reference]);

        return $productId;
    }

    /**
     * @param array<int, int> $attributeIdByValueId
     */
    private function combination(int $productId, string $reference, array $attributeIdByValueId): int
    {
        $combinationId = $this->insert('INSERT INTO product_sale_elements (product_id, ref, quantity) VALUES (?, ?, 1)', [$productId, $reference]);
        foreach ($attributeIdByValueId as $valueId => $attributeId) {
            $this->insert('INSERT INTO attribute_combination (attribute_id, attribute_av_id, product_sale_elements_id) VALUES (?, ?, ?)', [$attributeId, $valueId, $combinationId]);
        }

        return $combinationId;
    }

    /**
     * @param list<int|string> $parameters
     */
    private function insert(string $sql, array $parameters = []): int
    {
        $connection = Propel::getConnection();
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return (int) $connection->lastInsertId();
    }
}
