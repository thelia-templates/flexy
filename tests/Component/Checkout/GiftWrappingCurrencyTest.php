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

namespace FlexyBundle\Tests\Component\Checkout;

use FlexyBundle\Components\Organisms\GiftWrapping\Base;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\TwigComponent\ComponentFactory;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\Service\GiftWrappingProvider;
use Thelia\Model\Currency;
use Thelia\Model\GiftWrapping;
use Thelia\Test\IntegrationTestCase;

/**
 * The price beside a gift wrapping is the one the summary adds and the order charges: typed in the
 * default currency by the merchant, shown at the rate of the currency of the cart.
 */
final class GiftWrappingCurrencyTest extends IntegrationTestCase
{
    public function testTheChoiceIsPricedInTheCurrencyOfTheCart(): void
    {
        if (!method_exists(GiftWrapping::class, 'getPriceIn')) {
            self::markTestSkipped('The core published charges the wrapping without converting it.');
        }

        $factory = $this->createFixtureFactory();
        $currency = $factory->currency(['code' => 'ZZD', 'symbol' => 'Z', 'rate' => 2.0]);
        (new GiftWrapping())
            ->setCode('box')
            ->setPrice('5.000000')
            ->setActive(1)
            ->setTaxRuleId($factory->taxRule(['isDefault' => false])->getId())
            ->setLocale('en_US')
            ->setTitle('Box')
            ->save($this->getPropelConnection());
        $this->getService(GiftWrappingProvider::class)->forgetCache();
        $cart = $factory->cart($factory->customer($factory->customerTitle()));
        $cart->setCurrencyId($currency->getId())->save($this->getPropelConnection());

        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($cart->getCustomer());
        $session->setSessionCart($cart);
        $session->setCurrency($currency);

        $components = $this->getService('ux.twig_component.component_factory');
        self::assertInstanceOf(ComponentFactory::class, $components);

        try {
            $component = $components->get('Organisms:GiftWrapping:Base');
            self::assertInstanceOf(Base::class, $component);

            self::assertSame([10.0], array_map(static fn (array $wrapping): float => $wrapping['price']->amount, $component->getWrappings()));
        } finally {
            $session->setCurrency(Currency::getDefaultCurrency());
        }
    }
}
