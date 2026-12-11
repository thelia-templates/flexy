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

use FlexyBundle\Components\Layouts\ProductDetails\Base as ProductDetailsComponent;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\HttpFoundation\Session\Session;

/**
 * What the theme puts on the page, rendered through the real component templates: a rating
 * is either shown whole, value and review count included, or not shown at all. Zero stars
 * for a product nobody reviewed is the outcome these tests exist to forbid.
 */
final class ProductRatingRenderTest extends KernelTestCase
{
    private const PRODUCT_PAYLOAD = [
        'id' => 99999,
        'ref' => 'REF-99999',
        'visible' => true,
        'position' => 1,
        'virtual' => false,
        'publicUrl' => '/organic-cotton-t-shirt',
        'i18ns' => ['title' => 'Organic cotton t-shirt'],
        'ProductColor' => ['colors' => []],
        'productCategories' => [],
        'productSaleElements' => [
            [
                'id' => 1,
                'isDefault' => true,
                'promo' => false,
                'newness' => false,
                'productPrices' => [['price' => 25.0, 'promoPrice' => 20.0, 'currency' => 'EUR']],
                'attributeCombinations' => [],
            ],
        ],
    ];

    /**
     * The front API is read through an internal request, and the product card reads it for
     * its visual: without a request on the stack — carrying a session, which the image
     * helper reads — the component fails on the image lookup, long before anything
     * rating-related is rendered.
     */
    protected function setUp(): void
    {
        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        $request = Request::create('https://localhost/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        // `lang_code` belongs to the context the Thelia parser hands a page template, and a
        // card formats its price with it. Rendering one component on its own goes through no
        // parser, so the test provides what the page would.
        self::getContainer()->get('twig')->addGlobal('lang_code', 'en');
    }

    private function render(string $component, array $props): string
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        return $renderer->createAndRender($component, $props);
    }

    public function testNoAverageRendersNoRatingAtAll(): void
    {
        $html = $this->render('Molecules:Rating:Base', ['average' => null, 'count' => 0]);

        self::assertSame('', trim($html));
    }

    /**
     * The guard is on both fields, so a payload that answers an average with no review
     * behind it cannot print one either.
     */
    public function testAnAverageWithoutAnyReviewRendersNoRating(): void
    {
        $html = $this->render('Molecules:Rating:Base', ['average' => 4.5, 'count' => 0]);

        self::assertSame('', trim($html));
    }

    public function testAnAverageAndACountRenderTheValueTheStarsAndTheReviewCount(): void
    {
        $html = $this->render('Molecules:Rating:Base', ['average' => 4.5, 'count' => 12]);

        // The decimal separator follows the locale of the shop, the value does not.
        self::assertMatchesRegularExpression('/4[.,]5/', $html);
        self::assertStringContainsString('12', $html);
        self::assertStringContainsString('Rating-reviewCount', $html);
        // Counted on the opening of the class attribute: a half star carries two Score-star
        // classes, and counting the class name alone would count that star twice.
        self::assertSame(5, substr_count($html, 'class="Score-star'), 'five stars, whatever the average');
        self::assertStringContainsString('Score-star--half', $html, 'the half of 4.5 is drawn');
    }

    /**
     * Neither the colour of the stars nor their count is readable by a screen reader: the
     * value and the number of reviews are asserted as text of the served markup.
     */
    public function testTheRatingIsReadableAsTextWithoutAnyAriaAttribute(): void
    {
        $html = $this->render('Molecules:Rating:Base', ['average' => 4.5, 'count' => 12]);
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($html)));

        self::assertMatchesRegularExpression('/4[.,]5 out of 5 stars/', $text);
        self::assertStringContainsString('12 reviews', $text);
    }

    /**
     * A single review is not "1 reviews": the count is pluralized, and one is the form a
     * newly reviewed product shows first.
     */
    public function testASingleReviewIsCountedInTheSingular(): void
    {
        $html = $this->render('Molecules:Rating:Base', ['average' => 3.0, 'count' => 1]);
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($html)));

        self::assertStringContainsString('1 review', $text);
        self::assertStringNotContainsString('1 reviews', $text);
    }

    /**
     * A filled star and an empty one differ by their colour alone, so the row of stars carries
     * no information a screen reader could read — the value and the number of reviews next to it
     * say the whole thing in words. The row is therefore marked as decoration rather than left
     * to be announced as five anonymous graphics.
     */
    public function testTheStarRowIsMarkedAsDecoration(): void
    {
        $html = $this->render('Molecules:Rating:Base', ['average' => 4.5, 'count' => 12]);

        preg_match('/<div[^>]*\bScore\b[^>]*>/', $html, $starRow);

        self::assertNotEmpty($starRow, 'the star row is rendered');
        self::assertStringContainsString('aria-hidden="true"', $starRow[0]);
    }

    /**
     * The product page holds the rating as two scalars read off the payload it loaded, and hands
     * them to the same component the card uses. A shop that runs no review module answers a
     * payload carrying neither field, and the page must then hold no rating and render none —
     * not an average of zero, which would read as the worst score there is.
     *
     * Asserted on the page component itself rather than on its whole rendering: the page also
     * renders the sale-element selector, which needs a product the test database does not have.
     */
    public function testTheProductPageHoldsNoRatingForAPayloadThatCarriesNone(): void
    {
        $page = $this->mountProductPage(self::PRODUCT_PAYLOAD);

        self::assertNull($page->ratingAverage);
        self::assertSame(0, $page->ratingCount);

        $html = $this->render('Molecules:Rating:Base', [
            'average' => $page->ratingAverage,
            'count' => $page->ratingCount,
        ]);

        self::assertSame('', trim($html), 'the heading of a product without review holds no rating markup');
    }

    /**
     * The other half of the same wiring, with the payload a shop running the review module
     * answers: the two fields nested under the addon key the core names after the addon class,
     * never at the root of the product. They are given in their string form on purpose — API
     * Platform serializes a decimal as a string often enough that the page must not hand a
     * template "4.5".
     */
    public function testTheProductPageHoldsTheRatingItsPayloadCarries(): void
    {
        $page = $this->mountProductPage(
            array_merge(self::PRODUCT_PAYLOAD, ['CommentRating' => ['ratingAverage' => '4.5', 'ratingCount' => '12']])
        );

        self::assertSame(4.5, $page->ratingAverage);
        self::assertSame(12, $page->ratingCount);

        $html = $this->render('Molecules:Rating:Base', [
            'average' => $page->ratingAverage,
            'count' => $page->ratingCount,
        ]);

        self::assertStringContainsString('Rating-reviewCount', $html);
        self::assertMatchesRegularExpression('/4[.,]5/', $html);
    }

    private function mountProductPage(array $product): ProductDetailsComponent
    {
        /** @var ProductDetailsComponent $page */
        $page = self::getContainer()->get(ProductDetailsComponent::class);
        $page->mount($product);

        return $page;
    }

    #[IgnoreDeprecations]
    public function testACardWhosePayloadCarriesNoRatingShowsNone(): void
    {
        $html = $this->render('Organisms:ProductCard:Base', ['product' => self::PRODUCT_PAYLOAD]);

        self::assertStringContainsString('Organic cotton t-shirt', $html);
        self::assertStringNotContainsString('Rating', $html);
    }

    /**
     * #[IgnoreDeprecations], here and on the test above: the fixture names a product no shop
     * has, so the taxation resolver answers no taxed price and the card formats null as a
     * currency — a deprecation of the price path, not of the rating, and not this branch's
     * to fix.
     *
     * The product id is deliberately one no shop has: the rating renders from the payload
     * the listing already loaded, so a card never looks its own rating up. Were a second
     * call involved, there would be nothing to find and nothing to show.
     */
    #[IgnoreDeprecations]
    public function testACardShowsTheRatingItsProductCarries(): void
    {
        $html = $this->render('Organisms:ProductCard:Base', [
            'product' => array_merge(self::PRODUCT_PAYLOAD, ['CommentRating' => ['ratingAverage' => 4.5, 'ratingCount' => 12]]),
        ]);

        self::assertStringContainsString('Rating-reviewCount', $html);
        self::assertMatchesRegularExpression('/4[.,]5/', $html);
        self::assertStringContainsString('12', $html);
    }
}
