<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Feed\OpenAi;

/**
 * What a line of the OpenAI feed needs besides the item and the row: the seller, the money and the countries.
 */
final readonly class OpenAiLineContext
{
    /**
     * @param list<string> $targetCountries
     */
    public function __construct(
        public string $sellerName,
        public string $currencyCode,
        public float $taxedPrice,
        public ?float $taxedSalePrice,
        public array $targetCountries,
        public string $storeCountry,
    ) {
    }
}
