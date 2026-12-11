<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Feed\OpenAi;

use GoogleShoppingXml\Feed\FeedItem;
use GoogleShoppingXml\Feed\FeedRow;
use GoogleShoppingXml\Tools\GtinChecker;
use Symfony\Component\Intl\Currencies;

/**
 * Builds one line of the OpenAI product feed from the fields of a Google item. Only the listed keys are
 * written: nothing added by a listener to the Google item reaches the OpenAI line.
 */
final class OpenAiProductLine
{
    public const DESCRIPTION_LENGTH = 5000;

    private const CONDITIONS = ['new', 'refurbished', 'used'];
    private const AVAILABILITIES = ['in_stock', 'out_of_stock', 'pre_order', 'backorder', 'unknown'];
    private const GTIN_LENGTHS = [8, 12, 13, 14];

    /**
     * @return array<string, mixed>|null the line, null when a required field is missing or empty
     */
    public static function from(FeedItem $item, FeedRow $row, OpenAiLineContext $context): ?array
    {
        $line = [
            'item_id' => self::text($item->get('id')),
            'title' => self::text($item->get('title')),
            'description' => self::description(self::text($item->get('description'))),
            'url' => self::text($item->get('link')),
            'brand' => self::text($item->get('brand')),
            'seller_name' => $context->sellerName,
            'image_url' => self::text($item->get('image_link')),
        ];

        $additionalImages = $item->get('additional_image_link');
        if (\is_array($additionalImages) && [] !== $additionalImages) {
            $line['additional_image_urls'] = array_values(array_filter(
                array_map(static fn (mixed $url): string => \is_string($url) ? $url : '', $additionalImages),
                static fn (string $url): bool => '' !== $url,
            ));
            if ([] === $line['additional_image_urls']) {
                unset($line['additional_image_urls']);
            }
        }

        $availability = self::text($item->get('availability'));
        $line['availability'] = 'preorder' === $availability ? 'pre_order' : $availability;
        if (!\in_array($line['availability'], self::AVAILABILITIES, true)) {
            return null;
        }
        $line['price'] = $context->taxedPrice > 0 ? self::money($context->taxedPrice, $context->currencyCode) : '';

        if (null !== $context->taxedSalePrice && $context->taxedSalePrice > 0 && $context->taxedSalePrice < $context->taxedPrice) {
            $line['sale_price'] = self::money($context->taxedSalePrice, $context->currencyCode);
        }

        $gtin = self::text($item->get('gtin'));
        if (self::isGtin($gtin)) {
            $line['gtin'] = $gtin;
        }

        $condition = self::text($item->get('condition'));
        if (\in_array($condition, self::CONDITIONS, true)) {
            $line['condition'] = $condition;
        }

        $variantDict = [];
        foreach ($row->attributeValues as $value) {
            $name = $value['attribute_title'] ?? '';
            if ('' !== $name && '' !== $value['title']) {
                $variantDict[$name] = $value['title'];
            }
        }
        if ($row->productCombinationCount >= 2 && [] !== $variantDict) {
            $line['group_id'] = 'product-'.$row->productId;
            $line['listing_has_variations'] = true;
            $line['variant_dict'] = $variantDict;
        }

        $line['target_countries'] = $context->targetCountries;
        $line['store_country'] = $context->storeCountry;

        foreach (['item_id', 'title', 'description', 'url', 'brand', 'seller_name', 'image_url', 'availability', 'price', 'target_countries', 'store_country'] as $required) {
            if ('' === $line[$required] || [] === $line[$required]) {
                return null;
            }
        }

        return $line;
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function encode(array $line): string
    {
        return json_encode($line, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR)."\n";
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    /**
     * The item already holds the plain text the XML writes, entities decoded: stripping tags again would cut
     * a literal "<" (as in "<5 kg") and everything after it.
     */
    private static function description(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_substr($text, 0, self::DESCRIPTION_LENGTH, 'UTF-8');
    }

    private static function money(float $amount, string $currencyCode): string
    {
        $code = strtoupper($currencyCode);

        return number_format($amount, Currencies::getFractionDigits($code), '.', '').' '.$code;
    }

    private static function isGtin(string $gtin): bool
    {
        return \in_array(\strlen($gtin), self::GTIN_LENGTHS, true) && (new GtinChecker())->isValidGtin($gtin);
    }
}
