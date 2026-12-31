<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FlexyBundle\Tests\Integration;

use FlexyBundle\Service\ProductSaleElementsService;
use Thelia\Domain\Localization\LocalizationFacade;
use Thelia\Test\IntegrationTestCase;

/**
 * An attribute the merchant never translated in the language of the visitor still lists its value on a cart line.
 */
final class CartLineUntitledAttributeTest extends IntegrationTestCase
{
    public function testAnAttributeWithoutATitleInTheLanguageOfTheVisitorRaisesNoDeprecation(): void
    {
        $factory = $this->createFixtureFactory();
        $locale = $this->getService(LocalizationFacade::class)->getCurrentLocale();
        $otherLocale = 'de_DE' === $locale ? 'it_IT' : 'de_DE';

        $attribute = $factory->attribute(['locale' => $otherLocale, 'title' => 'Farbe']);
        $value = $factory->attributeAv($attribute, ['locale' => $locale, 'title' => 'Red']);
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $saleElements = $factory->productSaleElement($product);
        $factory->attributeCombination($saleElements, $value);

        $deprecations = [];
        set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$deprecations): bool {
            $deprecations[] = \sprintf('%s (%s:%d)', $message, $file, $line);

            return true;
        }, \E_DEPRECATED);

        try {
            $attributes = $this->getService(ProductSaleElementsService::class)->getAttributesAvFromPse($saleElements);
        } finally {
            restore_error_handler();
        }

        self::assertSame(['' => 'Red'], $attributes);
        self::assertSame([], $deprecations);
    }
}
