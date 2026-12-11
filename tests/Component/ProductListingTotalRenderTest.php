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

namespace FlexyBundle\Tests\Component;

use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;

/**
 * The heading of a category or a brand page shows the number of products of the listing, which
 * the page renders first: the heading reads the total the listing found instead of counting the
 * category again.
 *
 * The example: a category of three visible products and a hidden one.
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class ProductListingTotalRenderTest extends IntegrationTestCase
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

    public function testTheHeadingReadsTheTotalOfTheListingRenderedBeforeIt(): void
    {
        $html = $this->render(
            '{{ productListingTotal() ?? "none" }}'
            .'{% set listing %}{{ component("Layouts:ProductListing:Base", {categoryId: id}) }}{% endset %}'
            .'|{{ productListingTotal() }}|{{ listing }}',
        );

        [$beforeTheListing, $afterTheListing, $listing] = explode('|', $html, 3);

        self::assertSame('none', $beforeTheListing);
        self::assertSame('3', $afterTheListing);
        self::assertStringContainsString('data-listing-total="3"', $listing);
    }

    private function render(string $template): string
    {
        $twig = $this->getService('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $twig->addGlobal('lang_code', 'en');

        return $twig->createTemplate($template, 'listing-total.html.twig')->render(['id' => $this->category->getId()]);
    }
}
