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

use FlexyBundle\Twig\DataAccessExtension;
use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Test\IntegrationTestCase;

/**
 * The heading of a category page shows how many products the listing below holds. It reads the
 * total of the products API, the one the listing pages through, on a page of a single product,
 * instead of counting the category again through the product loop.
 *
 * The example: a category of three visible products and a hidden one.
 * Runs on an installed shop (bin/test-prepare).
 */
final class HeadingProductCountTest extends IntegrationTestCase
{
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->category = $factory->category();
        $taxRule = $factory->taxRule();

        foreach ([1, 1, 1, 0] as $visible) {
            $factory->product($this->category, $taxRule, Currency::getDefaultCurrency(), ['visible' => $visible, 'baseQuantity' => 1]);
        }
    }

    public function testTheHeadingCountsEveryVisibleProductOfTheCategoryAndNotThePageItReads(): void
    {
        $count = $this->getService(DataAccessExtension::class)->resourcesCount('/api/front/products', [
            'visible' => true,
            'productCategories.category.id' => $this->category->getId(),
        ]);

        self::assertSame(3, $count);
    }
}
