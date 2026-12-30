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

use FlexyBundle\Service\TaxDisplay;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Test\IntegrationTestCase;

/**
 * The core marks a line of an order whose price was corrected by hand as bought on promotion, whichever way the
 * price went: the card strikes the former price only when it is higher than the price paid.
 */
final class OrderLineOriginalPriceRenderTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        // The base class leaves a bare request on the stack, which would be the main one.
        while (null !== $requestStack->pop()) {
        }
        $request = Request::create('/account/orders');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        self::getContainer()->get('twig')->addGlobal('lang_code', 'en');
    }

    /**
     * @return iterable<string, array{array<string, float>, TaxDisplay, string, string|null}>
     */
    public static function lines(): iterable
    {
        $promotion = ['price' => 1200.0, 'promoPrice' => 1120.0, 'unitTaxedPriceBeforePromotion' => 1440.0, 'unitTaxedPrice' => 1344.0];
        $raised = ['price' => 1120.0, 'promoPrice' => 1200.0, 'unitTaxedPriceBeforePromotion' => 1344.0, 'unitTaxedPrice' => 1440.0];
        $same = ['price' => 1120.0, 'promoPrice' => 1120.0, 'unitTaxedPriceBeforePromotion' => 1344.0, 'unitTaxedPrice' => 1344.0];

        yield 'promotion, with taxes' => [$promotion, TaxDisplay::Taxed, '€1,344.00', '€1,440.00'];
        yield 'promotion, without taxes' => [$promotion, TaxDisplay::Untaxed, '€1,120.00', '€1,200.00'];
        yield 'raised price, with taxes' => [$raised, TaxDisplay::Taxed, '€1,440.00', null];
        yield 'raised price, without taxes' => [$raised, TaxDisplay::Untaxed, '€1,200.00', null];
        yield 'same price, with taxes' => [$same, TaxDisplay::Taxed, '€1,344.00', null];
        yield 'same price, without taxes' => [$same, TaxDisplay::Untaxed, '€1,120.00', null];
    }

    /**
     * @param array<string, float> $prices
     */
    #[DataProvider('lines')]
    public function testOnlyAHigherPriceIsStruck(array $prices, TaxDisplay $display, string $paid, ?string $struck): void
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');
        $card = new Crawler($renderer->createAndRender('Organisms:ProductCard:Order', [
            'orderProduct' => $prices + ['productId' => 0, 'productSaleElementsId' => 0, 'productSaleElementsRef' => 'REF', 'title' => 'A line', 'quantity' => 1, 'wasInPromo' => true],
            'pse' => [],
            'display' => $display,
            'currencyCode' => 'EUR',
        ]));

        self::assertSame($paid, $card->filter('.ProductCard-price span')->first()->text());

        $original = $card->filter('.ProductCard-originalPrice');
        self::assertSame($struck, $original->count() > 0 ? $original->text() : null);
    }
}
