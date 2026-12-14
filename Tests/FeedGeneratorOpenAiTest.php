<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\Event\FeedItemEvent;
use GoogleShoppingXml\Event\GoogleShoppingXmlEvents;
use GoogleShoppingXml\Feed\FeedGenerator;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeed;
use GoogleShoppingXml\Model\GoogleshoppingxmlFeedQuery;
use GoogleShoppingXml\Model\GoogleshoppingxmlLogQuery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\LangQuery;
use Thelia\Test\WebIntegrationTestCase;

/*
 * Separate processes: the stubs the other unit tests of the module declare would shadow the real Propel classes.
 * The feeds are written in the real directory of the module: every file a test writes is removed after it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedGeneratorOpenAiTest extends WebIntegrationTestCase
{
    use ProductImageFixture;

    private const LOCALE = 'en_US';
    private const IMAGE_FILE = 'PROD001-1.jpg';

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
            $path = FeedGenerator::openAiPathOf($feedId);
            $temporaryPath = \dirname($path).'/.'.basename($path).'.tmp';
            if (is_link($temporaryPath)) {
                unlink($temporaryPath);
            }
            if (is_dir($temporaryPath)) {
                rmdir($temporaryPath);
            }
            foreach ([$path, $temporaryPath, FeedGenerator::FILES_DIRECTORY.'.generate-'.$feedId.'.lock'] as $file) {
                if (is_file($file) || is_link($file)) {
                    unlink($file);
                }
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

    public function testTheXmlIsTheSameWhetherTheOpenAiFormatIsOnOrOff(): void
    {
        $this->catalogue();
        $off = $this->feed('gsx-openai-off', false);
        $on = $this->feed('gsx-openai-on', true);

        $writtenOff = $this->generator()->generate($off);
        $writtenOn = $this->generator()->generate($on);

        self::assertSame(3, $writtenOff);
        self::assertSame($writtenOff, $writtenOn);
        self::assertSame(
            file_get_contents(FeedGenerator::pathOf($off)),
            file_get_contents(FeedGenerator::pathOf($on)),
        );
        self::assertFileDoesNotExist(FeedGenerator::openAiPathOf((int) $off->getId()));
        self::assertFileExists(FeedGenerator::openAiPathOf((int) $on->getId()));
    }

    public function testTheJsonlHasOneValidLineForEachItemOfTheXml(): void
    {
        $ids = $this->catalogue();
        $feed = $this->feed('gsx-openai-lines', true, 'US,CA', 'FR');

        $written = $this->generator()->generate($feed);

        $lines = $this->lines($feed);
        self::assertCount($written, $lines);
        self::assertSame(['lines' => 3, 'path' => FeedGenerator::openAiPathOf((int) $feed->getId()), 'error' => null], $this->generator()->lastOpenAiReport());

        $byId = [];
        foreach ($lines as $line) {
            $byId[$line['item_id']] = $line;
        }
        self::assertSame(
            [
                'item_id' => (string) $ids['mug'],
                'title' => 'Mug',
                'description' => 'A mug',
                'url' => 'https://shop.test/mug.html?ref=MUG-01',
                'brand' => 'Acme',
                'seller_name' => 'Test Shop',
                'image_url' => $byId[(string) $ids['mug']]['image_url'],
                'availability' => 'in_stock',
                'price' => '39.90 EUR',
                'gtin' => '4006381333931',
                'condition' => 'new',
                'target_countries' => ['US', 'CA'],
                'store_country' => 'FR',
            ],
            $byId[(string) $ids['mug']],
        );
        self::assertStringStartsWith('https://shop.test/', $byId[(string) $ids['mug']]['image_url']);

        $medium = $byId[(string) $ids['medium']];
        self::assertSame('12.50 EUR', $medium['price']);
        self::assertSame('9.90 EUR', $medium['sale_price']);
        self::assertSame('product-'.$ids['shirt'], $medium['group_id']);
        self::assertTrue($medium['listing_has_variations']);
        self::assertSame(['Size' => 'M'], $medium['variant_dict']);
        self::assertSame(['Size' => 'L'], $byId[(string) $ids['large']]['variant_dict']);
        self::assertArrayNotHasKey('group_id', $byId[(string) $ids['mug']]);
    }

    public function testAFailureWritingTheJsonlKeepsThePreviousFileAndTheXmlIsWritten(): void
    {
        $this->catalogue();
        $feed = $this->feed('gsx-openai-failing', true);
        $path = FeedGenerator::openAiPathOf((int) $feed->getId());
        file_put_contents($path, "previous\n");
        // A directory where the temporary file goes: opening it for writing fails.
        mkdir(\dirname($path).'/.'.basename($path).'.tmp');

        $written = $this->generator()->generate($feed);

        self::assertSame(3, $written);
        self::assertStringContainsString('<g:title>Mug</g:title>', (string) file_get_contents(FeedGenerator::pathOf($feed)));
        self::assertSame("previous\n", file_get_contents($path));
        $report = $this->generator()->lastOpenAiReport();
        self::assertNotNull($report);
        self::assertNull($report['lines']);
        self::assertNotNull($report['error']);
        self::assertSame(1, $this->logCount($feed, GoogleshoppingxmlLogQuery::LEVEL_ERROR, 'OpenAI file has not been written'));
    }

    public function testAPromotionRemovedFromTheFinalItemIsNotAnnouncedInTheJsonl(): void
    {
        $ids = $this->catalogue();
        $feed = $this->feed('gsx-openai-promotion-removed', true);
        $this->getService(EventDispatcherInterface::class)->addListener(
            GoogleShoppingXmlEvents::FEED_ITEM,
            static function (FeedItemEvent $event): void {
                $event->getItem()->remove('sale_price');
            },
        );

        $this->generator()->generate($feed);

        $byId = [];
        foreach ($this->lines($feed) as $line) {
            $byId[$line['item_id']] = $line;
        }
        self::assertStringNotContainsString('sale_price', (string) file_get_contents(FeedGenerator::pathOf($feed)));
        self::assertSame('12.50 EUR', $byId[(string) $ids['medium']]['price']);
        self::assertArrayNotHasKey('sale_price', $byId[(string) $ids['medium']]);
    }

    public function testAnItemWithoutPriceAfterTheListenersIsLeftOutOfTheJsonlAndCountedAsRejected(): void
    {
        $ids = $this->catalogue();
        $feed = $this->feed('gsx-openai-price-emptied', true);
        $this->getService(EventDispatcherInterface::class)->addListener(
            GoogleShoppingXmlEvents::FEED_ITEM,
            static function (FeedItemEvent $event): void {
                if ('Mug' === $event->getItem()->get('title')) {
                    $event->getItem()->set('price', '');
                }
            },
        );

        $this->generator()->generate($feed);

        $itemIds = array_column($this->lines($feed), 'item_id');
        self::assertNotContains((string) $ids['mug'], $itemIds);
        self::assertCount(2, $itemIds);
        self::assertSame(1, $this->logCount($feed, GoogleshoppingxmlLogQuery::LEVEL_INFORMATION, '1 product item(s) have been left out of the OpenAI file'));
    }

    public function testAFailureWhileWritingALineKeepsThePreviousFileAndTheXmlIsWritten(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('The failure while writing is provoked with /dev/full, missing on this system.');
        }

        $this->catalogue();
        $feed = $this->feed('gsx-openai-line-failing', true);
        $path = FeedGenerator::openAiPathOf((int) $feed->getId());
        file_put_contents($path, "previous\n");
        // The temporary file is a link to a device that refuses every write: the first line fails while the file is being written.
        symlink('/dev/full', \dirname($path).'/.'.basename($path).'.tmp');

        $written = $this->generator()->generate($feed);

        self::assertSame(3, $written);
        self::assertStringContainsString('<g:title>Mug</g:title>', (string) file_get_contents(FeedGenerator::pathOf($feed)));
        self::assertSame("previous\n", file_get_contents($path));
        self::assertFileDoesNotExist(\dirname($path).'/.'.basename($path).'.tmp');
        self::assertNull($this->generator()->lastOpenAiReport()['lines']);
        self::assertSame(1, $this->logCount($feed, GoogleshoppingxmlLogQuery::LEVEL_ERROR, 'OpenAI file has not been written'));
    }

    public function testAFailureWhileClosingTheOpenAiBlockDoesNotFailTheGeneration(): void
    {
        $this->catalogue();
        $feed = $this->feed('gsx-openai-closing-failing', true);
        $translator = $this->getService('translator');
        $failing = new class($translator) implements TranslatorInterface {
            public function __construct(private readonly TranslatorInterface $inner)
            {
            }

            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                if (str_starts_with($id, 'The OpenAI file has been successfully generated')) {
                    throw new \RuntimeException('log unavailable');
                }

                return $this->inner->trans($id, $parameters, $domain, $locale);
            }

            public function getLocale(): string
            {
                return $this->inner->getLocale();
            }
        };
        $reference = new \ReflectionClass(FeedGenerator::class);
        $arguments = [];
        foreach ($reference->getConstructor()->getParameters() as $parameter) {
            $arguments[] = $parameter->getType()->getName() === TranslatorInterface::class
                ? $failing
                : $reference->getProperty($parameter->getName())->getValue($this->generator());
        }
        $generator = $reference->newInstanceArgs($arguments);

        $written = $generator->generate($feed);

        self::assertSame(3, $written);
        self::assertStringContainsString('<g:title>Mug</g:title>', (string) file_get_contents(FeedGenerator::pathOf($feed)));
        self::assertSame(0, $this->logCount($feed, GoogleshoppingxmlLogQuery::LEVEL_FATAL, ''));
    }

    public function testAFormatTurnedOffDuringTheGenerationWritesNoFile(): void
    {
        $this->catalogue();
        $feed = $this->feed('gsx-openai-turned-off', true);
        // The generation read the format on; the merchant turns it off before it ends.
        GoogleshoppingxmlFeedQuery::create()->filterById($feed->getId())->update(['OpenaiEnabled' => 0]);

        $written = $this->generator()->generate($feed);

        self::assertSame(3, $written);
        self::assertFileDoesNotExist(FeedGenerator::openAiPathOf((int) $feed->getId()));
        self::assertFileDoesNotExist(\dirname(FeedGenerator::openAiPathOf((int) $feed->getId())).'/.'.basename(FeedGenerator::openAiPathOf((int) $feed->getId())).'.tmp');
    }

    public function testAJsonlWithoutAnyLineKeepsThePreviousFile(): void
    {
        $this->catalogue();
        // No target country: the line misses a required field, none is written.
        $feed = $this->feed('gsx-openai-empty', true, ' , ');
        $path = FeedGenerator::openAiPathOf((int) $feed->getId());
        file_put_contents($path, "previous\n");

        $written = $this->generator()->generate($feed);

        self::assertSame(3, $written);
        self::assertSame("previous\n", file_get_contents($path));
        self::assertFileDoesNotExist(\dirname($path).'/.'.basename($path).'.tmp');
        self::assertNull($this->generator()->lastOpenAiReport()['lines']);
        self::assertSame(1, $this->logCount($feed, GoogleshoppingxmlLogQuery::LEVEL_ERROR, 'OpenAI file has not been written'));
    }

    public function testRenamingTheFeedKeepsTheNameOfTheJsonlAndItsAddress(): void
    {
        $this->catalogue();
        $feed = $this->feed('gsx-openai-before', true);
        $this->generator()->generate($feed);
        $address = $this->address($feed);
        $path = FeedGenerator::openAiPathOf((int) $feed->getId());
        self::assertFileExists($path);
        unlink($path);

        $feed->setLabel('gsx-openai-after')->save();
        $this->labels[] = 'gsx-openai-after';
        $this->generator()->generate($feed);

        self::assertSame($address, $this->address($feed));
        self::assertStringContainsString('/googleshoppingxml/feed/openai/'.$feed->getId().'/products.jsonl', $address);
        self::assertStringNotContainsString('gsx-openai', $address);
        self::assertFileExists($path);
    }

    public function testTheAddressServesTheFileWithTheJsonlType(): void
    {
        $this->catalogue();
        $feed = $this->feed('gsx-openai-served', true);
        $this->generator()->generate($feed);

        $this->client->request('GET', '/googleshoppingxml/feed/openai/'.$feed->getId().'/products.jsonl');

        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/jsonl; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
        self::assertSame(file_get_contents(FeedGenerator::openAiPathOf((int) $feed->getId())), file_get_contents($response->getFile()->getPathname()));
    }

    public function testTheAddressAnswersNotFoundWhenTheFormatIsOff(): void
    {
        $this->catalogue();
        $feed = $this->feed('gsx-openai-switched-off', true);
        $this->generator()->generate($feed);
        $feed->setOpenaiEnabled(0)->save();

        $this->client->request('GET', '/googleshoppingxml/feed/openai/'.$feed->getId().'/products.jsonl');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testTheAddressAnswersNotFoundWhenTheFileIsMissing(): void
    {
        $feed = $this->feed('gsx-openai-not-yet', true);

        $this->client->request('GET', '/googleshoppingxml/feed/openai/'.$feed->getId().'/products.jsonl');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testTheAddressAnswersNotFoundForAnUnknownFeed(): void
    {
        $this->client->request('GET', '/googleshoppingxml/feed/openai/987654321/products.jsonl');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    private function generator(): FeedGenerator
    {
        return $this->getService(FeedGenerator::class);
    }

    private function address(GoogleshoppingxmlFeed $feed): string
    {
        return $this->getService('router')->generate('googleshoppingxml.getfeedopenai', ['feedId' => $feed->getId()]);
    }

    private function feed(string $label, bool $openAi, string $targetCountries = 'US', string $storeCountry = 'US'): GoogleshoppingxmlFeed
    {
        // A high id of its own, which Propel refuses to insert: the files of a feed are named by it, in the directory
        // the feeds of the shop share.
        $feedId = random_int(900000, 999999);
        $this->insert(
            'INSERT INTO googleshoppingxml_feed (id, label, lang_id, currency_id, country_id, openai_enabled, openai_target_countries, openai_store_country) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $feedId,
                $label,
                (int) LangQuery::create()->findOneByLocale(self::LOCALE)?->getId(),
                (int) CurrencyQuery::create()->findOneByCode('EUR')?->getId(),
                (int) CountryQuery::create()->findOneByByDefault(1)?->getId(),
                $openAi ? 1 : 0,
                $targetCountries,
                $storeCountry,
            ],
        );
        $feed = GoogleshoppingxmlFeedQuery::create()->findPk($feedId);
        self::assertNotNull($feed);

        $this->feedIds[] = (int) $feed->getId();
        $this->labels[] = $label;

        return $feed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(GoogleshoppingxmlFeed $feed): array
    {
        $content = (string) file_get_contents(FeedGenerator::openAiPathOf((int) $feed->getId()));
        self::assertStringEndsWith("\n", $content);

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, \JSON_THROW_ON_ERROR),
            explode("\n", rtrim($content, "\n")),
        );
    }

    private function logCount(GoogleshoppingxmlFeed $feed, int $level, string $text): int
    {
        return GoogleshoppingxmlLogQuery::create()
            ->filterByFeedId($feed->getId())
            ->filterByLevel($level)
            ->filterByMessage('%'.$text.'%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)
            ->count();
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
