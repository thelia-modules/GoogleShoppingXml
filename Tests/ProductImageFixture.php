<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use Thelia\Model\ConfigQuery;

/*
 * The feed links a product image only when its source file exists in the image library of the shop. A shop
 * installed without the demo catalogue has none: the tests put the image they name there, and take it away
 * after them only when they put it there themselves.
 */
trait ProductImageFixture
{
    private ?string $placedProductImage = null;

    private ?string $createdProductImageDirectory = null;

    private function placeProductImage(string $file): void
    {
        $directory = $this->productImageDirectory();
        $path = $directory.\DIRECTORY_SEPARATOR.$file;

        if (is_file($path)) {
            return;
        }

        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0o777, true), 'The image library of the shop can be created.');
            $this->createdProductImageDirectory = $directory;
        }

        self::assertTrue(copy(__DIR__.'/Fixtures/product-image.jpg', $path), 'The product image can be put in the image library.');
        $this->placedProductImage = $path;
    }

    private function removePlacedProductImage(): void
    {
        if (null !== $this->placedProductImage && is_file($this->placedProductImage)) {
            unlink($this->placedProductImage);
        }

        if (null !== $this->createdProductImageDirectory && is_dir($this->createdProductImageDirectory) && [] === array_diff((array) scandir($this->createdProductImageDirectory), ['.', '..'])) {
            rmdir($this->createdProductImageDirectory);
        }

        $this->placedProductImage = null;
        $this->createdProductImageDirectory = null;
    }

    // The directory the feed reads the product images from (ImageUrls).
    private function productImageDirectory(): string
    {
        $library = ConfigQuery::read('images_library_path');

        $directory = null === $library || '' === $library
            ? THELIA_LOCAL_DIR.'media'.\DIRECTORY_SEPARATOR.'images'
            : THELIA_ROOT.$library;

        return rtrim($directory, '/\\').\DIRECTORY_SEPARATOR.'product';
    }
}
