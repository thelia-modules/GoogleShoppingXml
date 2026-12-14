<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\Feed\FeedItem;
use GoogleShoppingXml\Feed\FeedRow;
use GoogleShoppingXml\Feed\OpenAi\OpenAiLineContext;
use GoogleShoppingXml\Feed\OpenAi\OpenAiProductLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../Feed/FeedItem.php';
require_once __DIR__.'/../Feed/FeedRow.php';
require_once __DIR__.'/../Feed/OpenAi/OpenAiLineContext.php';
require_once __DIR__.'/../Feed/OpenAi/OpenAiProductLine.php';
require_once __DIR__.'/../Tools/GtinChecker.php';

/*
 * No database, no kernel.
 */
final class OpenAiProductLineTest extends TestCase
{
    public function testAVariantOfAProductWithSeveralCombinationsCarriesTheGroupFields(): void
    {
        $row = self::row(201, 12, 3, [
            ['attribute_id' => 1, 'value_id' => 4, 'title' => 'M', 'attribute_title' => 'Taille'],
            ['attribute_id' => 2, 'value_id' => 9, 'title' => 'Noir', 'attribute_title' => 'Couleur'],
        ]);
        $item = self::item(['id' => '201', 'title' => 'Chair - M - Noir', 'gtin' => '4006381333931', 'additional_image_link' => ['https://shop/b.jpg', 'https://shop/c.jpg']]);

        $line = OpenAiProductLine::from($item, $row, self::context(39.9, 29.9));

        self::assertSame([
            'item_id' => '201',
            'title' => 'Chair - M - Noir',
            'description' => 'A chair',
            'url' => 'https://shop/chair.html?ref=CHAIR-M-BLK',
            'brand' => 'Acme',
            'seller_name' => 'Ma Boutique',
            'image_url' => 'https://shop/a.jpg',
            'additional_image_urls' => ['https://shop/b.jpg', 'https://shop/c.jpg'],
            'availability' => 'in_stock',
            'price' => '39.90 EUR',
            'sale_price' => '29.90 EUR',
            'gtin' => '4006381333931',
            'condition' => 'new',
            'group_id' => 'product-12',
            'listing_has_variations' => true,
            'variant_dict' => ['Taille' => 'M', 'Couleur' => 'Noir'],
            'target_countries' => ['US'],
            'store_country' => 'US',
        ], $line);
    }

    public function testASimpleProductHasNoGroupFieldAndKeepsAValidGtin(): void
    {
        $line = OpenAiProductLine::from(self::item(['id' => '101', 'gtin' => '4006381333931']), self::row(101, 5, 1, []), self::context(15.0, null));

        self::assertSame('15.00 EUR', $line['price']);
        self::assertSame('4006381333931', $line['gtin']);
        self::assertArrayNotHasKey('group_id', $line);
        self::assertArrayNotHasKey('listing_has_variations', $line);
        self::assertArrayNotHasKey('variant_dict', $line);
        self::assertArrayNotHasKey('sale_price', $line);
    }

    public function testACombinationAloneOfItsProductHasNoGroupFieldEvenWithAttributes(): void
    {
        $row = self::row(101, 5, 1, [['attribute_id' => 1, 'value_id' => 4, 'title' => 'M', 'attribute_title' => 'Taille']]);

        $line = OpenAiProductLine::from(self::item(), $row, self::context(15.0, null));

        self::assertArrayNotHasKey('group_id', $line);
        self::assertArrayNotHasKey('variant_dict', $line);
    }

    public function testNoGroupFieldWhenEveryPairIsEmpty(): void
    {
        $row = self::row(201, 12, 3, [
            ['attribute_id' => 1, 'value_id' => 4, 'title' => '', 'attribute_title' => 'Taille'],
            ['attribute_id' => 2, 'value_id' => 9, 'title' => 'Noir', 'attribute_title' => ''],
            ['attribute_id' => 3, 'value_id' => 9, 'title' => 'Noir'],
        ]);

        $line = OpenAiProductLine::from(self::item(), $row, self::context(15.0, null));

        self::assertArrayNotHasKey('group_id', $line);
        self::assertArrayNotHasKey('listing_has_variations', $line);
        self::assertArrayNotHasKey('variant_dict', $line);
    }

    public function testAnEmptyPairIsOmittedFromTheVariantDictionary(): void
    {
        $row = self::row(201, 12, 3, [
            ['attribute_id' => 1, 'value_id' => 4, 'title' => '', 'attribute_title' => 'Taille'],
            ['attribute_id' => 2, 'value_id' => 9, 'title' => 'Noir', 'attribute_title' => 'Couleur'],
        ]);

        $line = OpenAiProductLine::from(self::item(), $row, self::context(15.0, null));

        self::assertSame(['Couleur' => 'Noir'], $line['variant_dict']);
    }

    public function testAPriceWithoutDecimalsIsWrittenWithoutThem(): void
    {
        $line = OpenAiProductLine::from(self::item(), self::row(1, 1, 1, []), self::context(4980.0, null, 'JPY'));

        self::assertSame('4980 JPY', $line['price']);
    }

    public function testThePriceHasNoThousandsSeparator(): void
    {
        $line = OpenAiProductLine::from(self::item(), self::row(1, 1, 1, []), self::context(1234.5, null));

        self::assertSame('1234.50 EUR', $line['price']);
    }

    #[DataProvider('salePrices')]
    public function testTheSalePriceIsWrittenOnlyWhenPositiveAndBelowThePrice(?float $salePrice, bool $written): void
    {
        $line = OpenAiProductLine::from(self::item(), self::row(1, 1, 1, []), self::context(10.0, $salePrice));

        self::assertSame($written, \array_key_exists('sale_price', $line));
    }

    /**
     * @return iterable<string, array{0: ?float, 1: bool}>
     */
    public static function salePrices(): iterable
    {
        yield 'lower' => [9.0, true];
        yield 'equal' => [10.0, false];
        yield 'higher' => [11.0, false];
        yield 'zero' => [0.0, false];
        yield 'none' => [null, false];
    }

    #[DataProvider('gtins')]
    public function testTheGtinIsKeptOnlyWithTheRightLengthAndACorrectCheckDigit(string $gtin, bool $kept): void
    {
        $line = OpenAiProductLine::from(self::item(['gtin' => $gtin]), self::row(1, 1, 1, []), self::context(10.0, null));

        self::assertSame($kept, \array_key_exists('gtin', $line));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function gtins(): iterable
    {
        yield 'ean13 valid' => ['4006381333931', true];
        yield 'ean13 wrong check digit' => ['1234567890123', false];
        yield 'ean8 valid' => ['96385074', true];
        yield 'upc12 valid' => ['036000291452', true];
        yield 'gtin14 valid' => ['10614141000415', true];
        yield 'eighteen digits valid' => ['123456789012345675', false];
        yield 'letters' => ['40063813339A1', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('conditions')]
    public function testTheConditionIsKeptOnlyWhenOpenAiKnowsIt(string $condition, bool $kept): void
    {
        $line = OpenAiProductLine::from(self::item(['condition' => $condition]), self::row(1, 1, 1, []), self::context(10.0, null));

        self::assertSame($kept, \array_key_exists('condition', $line));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function conditions(): iterable
    {
        yield 'new' => ['new', true];
        yield 'refurbished' => ['refurbished', true];
        yield 'used' => ['used', true];
        yield 'other' => ['damaged', false];
        yield 'empty' => ['', false];
    }

    public function testTheDescriptionIsPlainTextAndCutAtFiveThousandCharacters(): void
    {
        $item = self::item(['description' => "Café  &\n thé"]);
        self::assertSame('Café & thé', OpenAiProductLine::from($item, self::row(1, 1, 1, []), self::context(10.0, null))['description']);

        $lessThan = self::item(['description' => 'Poids <5kg. Livré monté.']);
        self::assertSame('Poids <5kg. Livré monté.', OpenAiProductLine::from($lessThan, self::row(1, 1, 1, []), self::context(10.0, null))['description']);

        $long = self::item(['description' => str_repeat('é', 5001)]);
        $description = OpenAiProductLine::from($long, self::row(1, 1, 1, []), self::context(10.0, null))['description'];
        self::assertSame(5000, mb_strlen($description));
        self::assertSame(str_repeat('é', 5000), $description);
    }

    public function testNothingOutsideTheWhiteListIsWritten(): void
    {
        $item = self::item(['custom_label_0' => 'summer', 'identifier_exists' => 'yes', 'item_group_id' => 'CHAIR', 'shipping' => [['country' => 'FR']]]);

        $line = OpenAiProductLine::from($item, self::row(1, 1, 1, []), self::context(10.0, null));

        self::assertSame(
            ['item_id', 'title', 'description', 'url', 'brand', 'seller_name', 'image_url', 'availability', 'price', 'condition', 'target_countries', 'store_country'],
            array_keys($line),
        );
    }

    #[DataProvider('requiredFields')]
    public function testALineMissingARequiredFieldIsRefused(string $google): void
    {
        $item = self::item();
        $item->remove($google);
        self::assertNull(OpenAiProductLine::from($item, self::row(1, 1, 1, []), self::context(10.0, null)));

        $item->set($google, '');
        self::assertNull(OpenAiProductLine::from($item, self::row(1, 1, 1, []), self::context(10.0, null)));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function requiredFields(): iterable
    {
        foreach (['id', 'title', 'description', 'link', 'brand', 'image_link', 'availability'] as $field) {
            yield $field => [$field];
        }
    }

    public function testAContextWithoutPriceSellerOrCountriesRefusesTheLine(): void
    {
        $item = self::item();
        $row = self::row(1, 1, 1, []);

        self::assertNull(OpenAiProductLine::from($item, $row, self::context(0.0, null)));
        self::assertNull(OpenAiProductLine::from($item, $row, new OpenAiLineContext('', 'EUR', 10.0, null, ['US'], 'US')));
        self::assertNull(OpenAiProductLine::from($item, $row, new OpenAiLineContext('Shop', 'EUR', 10.0, null, [], 'US')));
        self::assertNull(OpenAiProductLine::from($item, $row, new OpenAiLineContext('Shop', 'EUR', 10.0, null, ['US'], '')));
    }

    #[DataProvider('availabilities')]
    public function testAvailabilityIsCheckedAgainstTheOpenAiValuesAndTheGoogleSpellingIsConverted(string $google, ?string $expected): void
    {
        $line = OpenAiProductLine::from(self::item(['availability' => $google]), self::row(1, 1, 1, []), self::context(10.0, null));

        self::assertSame($expected, $line['availability'] ?? null);
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function availabilities(): iterable
    {
        yield 'in stock' => ['in_stock', 'in_stock'];
        yield 'out of stock' => ['out_of_stock', 'out_of_stock'];
        yield 'pre order' => ['pre_order', 'pre_order'];
        yield 'backorder' => ['backorder', 'backorder'];
        yield 'unknown' => ['unknown', 'unknown'];
        yield 'google preorder' => ['preorder', 'pre_order'];
        yield 'other value' => ['sold_out', null];
        yield 'wrong case' => ['In_Stock', null];
    }

    public function testEncodeWritesOneLineEndedByANewlineWithoutEscapingUnicodeOrSlashes(): void
    {
        $encoded = OpenAiProductLine::encode(['title' => 'Café', 'url' => 'https://shop/a', 'ok' => true]);

        self::assertSame("{\"title\":\"Café\",\"url\":\"https://shop/a\",\"ok\":true}\n", $encoded);
    }

    public function testEncodeReplacesInvalidUtf8InsteadOfThrowing(): void
    {
        $encoded = OpenAiProductLine::encode(['title' => "bad \xB1 byte"]);

        self::assertSame("{\"title\":\"bad \u{FFFD} byte\"}\n", $encoded);
    }

    /**
     * @param array<string, string|list<string>|list<array<string, string>>> $overrides
     */
    private static function item(array $overrides = []): FeedItem
    {
        return new FeedItem($overrides + [
            'id' => '1',
            'title' => 'Mug',
            'description' => 'A chair',
            'link' => 'https://shop/chair.html?ref=CHAIR-M-BLK',
            'brand' => 'Acme',
            'image_link' => 'https://shop/a.jpg',
            'availability' => 'in_stock',
            'condition' => 'new',
        ]);
    }

    /**
     * @param list<array{attribute_id: int, value_id: int, title: string, attribute_title?: string}> $attributes
     */
    private static function row(int $id, int $productId, int $combinations, array $attributes): FeedRow
    {
        return new FeedRow(
            productSaleElementsId: $id, reference: 'REF', productId: $productId, productReference: 'P', isVisible: true, isExcluded: false,
            title: 'T', subtitle: '', description: 'D', brand: 'Acme', quantity: 1.0, eanCode: '', weight: 0.0,
            defaultCategoryId: null, taxRuleId: 1, price: 10.0, promoPrice: null, isPromo: false, rewrittenUrl: null,
            attributeValues: $attributes, productCombinationCount: $combinations,
        );
    }

    private static function context(float $price, ?float $salePrice, string $currency = 'EUR'): OpenAiLineContext
    {
        return new OpenAiLineContext('Ma Boutique', $currency, $price, $salePrice, ['US'], 'US');
    }
}
