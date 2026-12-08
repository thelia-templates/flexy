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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * Going back to the cart page takes the carrier and the payment off the cart, which are asked again on the way
 * forward, but not the delivery address the buyer picked: it is their choice, and what the cart page shows from it
 * (a hook's estimate, a module quoting the postage) is only right for the address they chose.
 *
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class CartPageKeepsDeliveryAddressTest extends IntegrationTestCase
{
    public function testTheCartPageKeepsTheDeliveryAddressTheBuyerPicked(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $factory->address($customer, $factory->country());
        $picked = $factory->address($customer, $factory->country(), null, ['city' => 'Berlin', 'zipcode' => '10115']);

        $cart = $factory->cart($customer);
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 10]);
        $factory->cartItem($cart, $product);

        $session = $this->session();
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);

        $this->getService(CartFacade::class)->setDeliveryAddress(new CheckoutDTO(cart: $cart, deliveryAddressId: $picked->getId()));
        $chosen = $this->reloaded($cart)->getAddressDeliveryId();
        self::assertNotNull($chosen, 'the delivery step wrote the address on the cart');

        $this->visitTheCartPage($session);

        self::assertSame($chosen, $this->reloaded($cart)->getAddressDeliveryId(), 'the cart page leaves the chosen address alone');
    }

    public function testTheCartPageStillTakesTheCarrierOffTheCart(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $address = $factory->address($customer, $factory->country());
        $carrier = ModuleQuery::create()->findOneByCode('VirtualProductDelivery')
            ?? self::fail('No VirtualProductDelivery module: run bin/test-prepare.');

        $cart = $factory->cart($customer);
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 10]);
        $factory->cartItem($cart, $product);

        $session = $this->session();
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);

        $this->getService(CartFacade::class)->setDeliveryAddress(new CheckoutDTO(cart: $cart, deliveryAddressId: $address->getId()));
        $this->reloaded($cart)->setDeliveryModuleId($carrier->getId())->save();

        $this->visitTheCartPage($session);

        self::assertNull($this->reloaded($cart)->getDeliveryModuleId(), 'the carrier is asked again on the way forward');
    }

    private function visitTheCartPage(Session $session): void
    {
        $request = Request::create('/checkout/cart');
        $request->setSession($session);

        static::$kernel->handle($request, HttpKernelInterface::SUB_REQUEST);
    }

    private function reloaded(Cart $cart): Cart
    {
        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }

    private function session(): Session
    {
        $session = static::getContainer()->get('request_stack')->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
