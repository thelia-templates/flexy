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

use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\IntegrationTestCase;

/**
 * What a page says of an order or of a request to approve: its amounts in its own currency, its
 * quantities with the decimals and the unit they are sold in. Runs on an installed shop (bin/test-prepare).
 */
final class OrderDisplayTest extends IntegrationTestCase
{
    public function testALineCardGivenNoCurrencyReadsTheOneOfItsOrder(): void
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order();
        $order->setCurrencyId($factory->currency(['code' => 'USD', 'symbol' => '$'])->getId())->save();
        $line = $factory->orderProduct($order);

        $html = $this->render('Organisms:ProductCard:Order', ['orderProduct' => [
            'id' => $line->getId(),
            'productSaleElementsId' => 1,
            'productSaleElementsRef' => 'REF',
            'quantity' => 1,
            'price' => 10.0,
            'unitTaxedPrice' => 12.0,
        ]]);

        self::assertStringContainsString('$12.00', $html);
        self::assertStringNotContainsString('€', $html);
    }

    public function testTheApprovalRecapWritesAQuantityAsItIsSold(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $saleElements = $product->getProductSaleElementss()->getFirst();
        $saleElements->setQuantityDecimals(3)->setUnitCode('kg')->save();

        static::getContainer()->get('twig')->addGlobal('lang_code', 'en');
        $html = static::getContainer()->get('twig')->render('@theme_flexy/order-approval-recap.html.twig', [
            'forApprover' => false,
            'approval' => [
                'currencyCode' => 'EUR',
                'lines' => [[
                    'id' => 1,
                    'title' => 'Comté',
                    'productSaleElementsRef' => 'REF',
                    'productSaleElementsId' => $saleElements->getId(),
                    'quantity' => 0.355,
                    'frozenTaxedUnitPrice' => '20.000000',
                    'frozenTaxedTotal' => '7.100000',
                    'availability' => 'available',
                ]],
                'postage' => '0',
                'discount' => '0',
                'totalAmount' => '7.100000',
                'deliveryAddress' => null,
                'invoiceAddress' => null,
            ],
        ]);

        self::assertStringContainsString('0.355 kg', $html);
    }

    public function testTheReturnFormWritesTheQuantityAsItIsSold(): void
    {
        ConfigQuery::write('order_return_enabled', '1');
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $order = $factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $line = $factory->orderProduct($order, ['quantity' => 0.355]);
        $line->setQuantityDecimals(3)->setUnitCode('kg')->save();

        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        \assert($session instanceof Session);
        $session->setCustomerUser($customer);

        $html = $this->render('Forms:OrderReturn:Request', [
            'orderId' => (int) $order->getId(),
            'returnableQuantities' => [(int) $line->getId() => 0.355],
        ]);

        self::assertStringContainsString('up to 0.355 kg', $html);
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(string $component, array $props): string
    {
        static::getContainer()->get('twig')->addGlobal('lang_code', 'en');
        $renderer = static::getContainer()->get('ux.twig_component.component_renderer');
        \assert($renderer instanceof ComponentRendererInterface);

        return $renderer->createAndRender($component, $props);
    }
}
