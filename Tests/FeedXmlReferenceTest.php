<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\Feed\FeedGenerator;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeed;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeedQuery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Propel\Runtime\Propel;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\LangQuery;
use Thelia\Test\WebIntegrationTestCase;

/*
 * The XML of a feed is compared byte for byte with Tests/Fixtures/feed-reference.xml, which was written by the
 * version of the module that came before the OpenAI format, from the same data: the XML must not change when
 * the module is updated.
 * Separate processes: the stubs the other unit tests of the module declare would shadow the real Propel classes.
 * The feed is written in the real directory of the module: the file the test writes is removed after it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedXmlReferenceTest extends WebIntegrationTestCase
{
    use ProductImageFixture;

    private const LOCALE = 'en_US';
    private const IMAGE_FILE = 'PROD001-1.jpg';
    private const REFERENCE = __DIR__.'/Fixtures/feed-reference.xml';

    /** @var list<int> */
    private array $feedIds = [];

    /** @var list<string> */
    private array $labels = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->placeProductImage(self::IMAGE_FILE);

        ConfigQuery::write('store_name', 'Test Shop');
        ConfigQuery::write('store_description', 'A test shop');
        ConfigQuery::write('url_site', 'https://shop.test');
    }

    protected function tearDown(): void
    {
        foreach ($this->feedIds as $feedId) {
            $lock = FeedGenerator::FILES_DIRECTORY.'.generate-'.$feedId.'.lock';
            if (is_file($lock)) {
                unlink($lock);
            }
        }
        foreach ($this->labels as $label) {
            foreach ([FeedGenerator::FILES_DIRECTORY.$label.'.xml', FeedGenerator::FILES_DIRECTORY.'.'.$label.'.xml.tmp'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        $this->removePlacedProductImage();

        parent::tearDown();
    }

    public function testTheXmlIsTheOneTheModuleWroteBeforeTheOpenAiFormat(): void
    {
        $ids = $this->catalogue();
        $feed = $this->feed('gsx-xml-reference');

        self::assertSame(3, $this->getService(FeedGenerator::class)->generate($feed));

        $actual = $this->normalized((string) file_get_contents(FeedGenerator::pathOf($feed)), $ids);
        if ('1' === getenv('GSX_WRITE_REFERENCE')) {
            // Run once with the version to take as reference: this rewrites the fixture.
            file_put_contents(self::REFERENCE, $actual);
        }

        self::assertStringEqualsFile(self::REFERENCE, $actual);
    }

    public function testTheLinkOfAStoredThumbnailReadsAsTheOneThatCreatesIt(): void
    {
        $ids = ['mug' => 1, 'shirt' => 2, 'medium' => 3, 'large' => 4];
        $stored = '<g:image_link>https://shop.test/media/cache/default/product/PROD001-1.jpg</g:image_link>';
        $toCreate = '<g:image_link>https://shop.test/media/cache/resolve/default/product/PROD001-1.jpg</g:image_link>';

        self::assertSame($this->normalized($toCreate, $ids), $this->normalized($stored, $ids));
    }

    /**
     * The id of the combinations differs from one run to the next, as the database auto-increments it: it is
     * the `g:id` of each item. Those three values are replaced by their name.
     * The image link differs with the image cache: the cache manager gives the path of the stored thumbnail
     * when it exists, and the path of the route that creates it when it does not yet. The second form is
     * written as the first. The rest of the XML, the channel included, is compared as written (it holds no date).
     *
     * @param array{mug: int, shirt: int, medium: int, large: int} $ids
     */
    private function normalized(string $xml, array $ids): string
    {
        $combinations = ['mug' => $ids['mug'], 'medium' => $ids['medium'], 'large' => $ids['large']];

        $xml = str_replace(['/media/cache/resolve/', '/media/cache/'], '/cache/images/', $xml);

        return str_replace(
            array_map(static fn (int $id): string => '<g:id>'.$id.'</g:id>', array_values($combinations)),
            array_map(static fn (string $name): string => '<g:id>{'.$name.'}</g:id>', array_keys($combinations)),
            $xml,
        );
    }

    private function feed(string $label): GoogleshoppingxmlFeed
    {
        // A high id of its own, which Propel refuses to insert: the files of a feed are named by it, in the directory
        // the feeds of the shop share. The OpenAI columns are left to their defaults: the format is off.
        $feedId = random_int(900000, 999999);
        $this->insert(
            'INSERT INTO googleshoppingxml_feed (id, label, lang_id, currency_id, country_id) VALUES (?, ?, ?, ?, ?)',
            [
                $feedId,
                $label,
                (int) LangQuery::create()->findOneByLocale(self::LOCALE)?->getId(),
                (int) CurrencyQuery::create()->findOneByCode('EUR')?->getId(),
                (int) CountryQuery::create()->findOneByByDefault(1)?->getId(),
            ],
        );
        $feed = GoogleshoppingxmlFeedQuery::create()->findPk($feedId);
        self::assertNotNull($feed);

        $this->feedIds[] = (int) $feed->getId();
        $this->labels[] = $label;

        return $feed;
    }

    /**
     * A simple product, a product with two sizes, and a product without image (left out of the XML and of the JSONL).
     *
     * @return array{mug: int, shirt: int, medium: int, large: int}
     */
    private function catalogue(): array
    {
        $taxRuleId = $this->insert('INSERT INTO tax_rule (is_default) VALUES (0)');
        $brandId = $this->insert('INSERT INTO brand (visible, position) VALUES (1, 1)');
        $this->insert('INSERT INTO brand_i18n (id, locale, title) VALUES (?, ?, ?)', [$brandId, self::LOCALE, 'Acme']);

        $mugProduct = $this->product('MUG-01', 'Mug', '<p>A <b>mug</b></p>', 'mug.html', $taxRuleId, $brandId, true);
        $mug = $this->combination($mugProduct, 'MUG-01', 39.9, null, '4006381333931');

        $sizeId = $this->insert('INSERT INTO attribute (position) VALUES (1)');
        $this->insert('INSERT INTO attribute_i18n (id, locale, title) VALUES (?, ?, ?)', [$sizeId, self::LOCALE, 'Size']);
        $mediumValue = $this->attributeValue($sizeId, 'M');
        $largeValue = $this->attributeValue($sizeId, 'L');
        $shirtProduct = $this->product('SHIRT-01', 'Shirt', 'A shirt', 'shirt.html', $taxRuleId, $brandId, true);
        $medium = $this->combination($shirtProduct, 'SHIRT-M', 12.5, 9.9, '');
        $large = $this->combination($shirtProduct, 'SHIRT-L', 12.5, null, '');
        $this->insert('INSERT INTO attribute_combination (attribute_id, attribute_av_id, product_sale_elements_id) VALUES (?, ?, ?)', [$sizeId, $mediumValue, $medium]);
        $this->insert('INSERT INTO attribute_combination (attribute_id, attribute_av_id, product_sale_elements_id) VALUES (?, ?, ?)', [$sizeId, $largeValue, $large]);

        $this->combination($this->product('BARE-01', 'Bare', 'No image', 'bare.html', $taxRuleId, $brandId, false), 'BARE-01', 5.0, null, '');

        return ['mug' => $mug, 'shirt' => $shirtProduct, 'medium' => $medium, 'large' => $large];
    }

    private function product(string $reference, string $title, string $description, string $url, int $taxRuleId, int $brandId, bool $withImage): int
    {
        $productId = $this->insert('INSERT INTO product (ref, visible, tax_rule_id, brand_id) VALUES (?, 1, ?, ?)', [$reference, $taxRuleId, $brandId]);
        $this->insert('INSERT INTO product_i18n (id, locale, title, description) VALUES (?, ?, ?, ?)', [$productId, self::LOCALE, $title, $description]);
        $this->insert('INSERT INTO rewriting_url (url, view, view_id, view_locale) VALUES (?, ?, ?, ?)', [$url, 'product', (string) $productId, self::LOCALE]);
        if ($withImage) {
            $imageId = $this->insert('INSERT INTO product_image (product_id, visible, position) VALUES (?, 1, 1)', [$productId]);
            $this->insert('INSERT INTO product_image_i18n (id, locale, file) VALUES (?, ?, ?)', [$imageId, self::LOCALE, self::IMAGE_FILE]);
        }

        return $productId;
    }

    private function combination(int $productId, string $reference, float $price, ?float $promoPrice, string $ean): int
    {
        $combinationId = $this->insert(
            'INSERT INTO product_sale_elements (product_id, ref, quantity, promo, ean_code) VALUES (?, ?, 5, ?, ?)',
            [$productId, $reference, null === $promoPrice ? 0 : 1, $ean],
        );
        $this->insert(
            'INSERT INTO product_price (product_sale_elements_id, currency_id, price, promo_price, from_default_currency) VALUES (?, ?, ?, ?, 0)',
            [$combinationId, (int) CurrencyQuery::create()->findOneByCode('EUR')?->getId(), $price, $promoPrice ?? 0],
        );

        return $combinationId;
    }

    private function attributeValue(int $attributeId, string $title): int
    {
        $valueId = $this->insert('INSERT INTO attribute_av (attribute_id, position) VALUES (?, 1)', [$attributeId]);
        $this->insert('INSERT INTO attribute_av_i18n (id, locale, title) VALUES (?, ?, ?)', [$valueId, self::LOCALE, $title]);

        return $valueId;
    }

    /**
     * @param list<int|float|string> $parameters
     */
    private function insert(string $sql, array $parameters = []): int
    {
        $connection = Propel::getConnection();
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return (int) $connection->lastInsertId();
    }
}
