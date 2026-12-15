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

namespace FlexyBundle\Tests\Support;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Cart\Service\CartAddressService;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Model\Address;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Company;
use Thelia\Model\ConsentQuery;
use Thelia\Model\CountryArea;
use Thelia\Model\CountryQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\Map\ConsentTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPostage;

/**
 * A buyer of a company who reaches the payment step with a cart of one line, through the pages
 * of the theme. Used by a test case that extends the one of the company pages (it brings the
 * factory, the company facade and the sign-in helpers).
 */
trait PaysOnBehalfOfACompany
{
    /** @var list<array{0: string, 1: callable}> */
    private array $paymentListeners = [];

    private function removePaymentListeners(): void
    {
        foreach ($this->paymentListeners as [$eventName, $listener]) {
            $this->getService(EventDispatcherInterface::class)->removeListener($eventName, $listener);
        }

        $this->paymentListeners = [];
    }

    /**
     * The terms of sale the tunnel asks to tick are not what these tests are about; the transaction of the test restores them.
     */
    private function turnOffTheMandatoryConsents(): void
    {
        // One statement and a cleared pool: a Consent object a previous test left in the pool already reads
        // inactive, and saving it again would write nothing into the database this test runs on.
        ConsentQuery::create()->filterByMandatory(1)->update(['Active' => 0], $this->getPropelConnection());
        ConsentTableMap::clearInstancePool();
        $this->getService(ConsentProvider::class)->forgetCache();
    }

    /**
     * A company that has chosen its billing address, as one must for its buyers to order.
     */
    private function companyWithBillingAddress(string $name = 'Acme'): Company
    {
        $company = $this->company($name);
        $headquarters = $this->sharedAddress($this->customer(), $company, 'Headquarters');
        $company->setBillingAddressId((int) $headquarters->getId())->save($this->getPropelConnection());

        return $company;
    }

    /**
     * A cart of one line with its carrier, its payment and its addresses chosen, as the delivery step leaves it.
     */
    private function cartAtThePaymentStep(Customer $customer, string $price, ?Address $address = null): Cart
    {
        $connection = $this->getPropelConnection();
        $currency = $this->factory->currency();
        $address ??= $this->factory->address($customer, CountryQuery::create()->findOneByIsoalpha2('FR'), $customer->getCustomerTitle(), ['zipcode' => '69003', 'city' => 'Lyon']);
        $cart = $this->factory->cart($customer, ['currency' => $currency]);
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(['isDefault' => false]),
            $currency,
            ['baseQuantity' => 100],
        );
        $this->factory->cartItem($cart, $product, null, ['price' => $price, 'promoPrice' => $price]);

        $area = (new Area())->setName('Approval pages test area');
        $area->save($connection);
        (new CountryArea())->setAreaId($area->getId())->setCountryId($address->getCountryId())->save($connection);
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($this->moduleId('CustomDelivery'))->save($connection);

        $this->listenToPayment(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage(12.0, 2.0, 'VAT 20'));
            $event->stopPropagation();
        });
        $this->listenToPayment(TheliaEvents::MODULE_PAYMENT_IS_VALID, static function (IsValidPaymentEvent $event): void {
            $event->setValidModule(true);
            $event->stopPropagation();
        });

        $copies = $this->getService(CartAddressService::class);
        $cart
            ->setAddressDeliveryId($copies->getOrCreateCartAddressFromAddress($address)->getId())
            ->setAddressInvoiceId($copies->getOrCreateCartAddressFromAddress($address)->getId())
            ->setDeliveryModuleId($this->moduleId('CustomDelivery'))
            ->setPaymentModuleId($this->moduleId('Cheque'))
            ->setPostage('12.000000')
            ->setPostageTax('2.000000')
            ->setPostageTaxRuleTitle('VAT 20')
            ->save($connection);

        foreach ($cart->getCartItems() as $cartItem) {
            $cartItem->getProductSaleElements()->setQuantity(100)->save($connection);
        }

        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
        ProductSaleElementsTableMap::clearInstancePool();
        ProductSaleElementsTableMap::clearRelatedInstancePool();

        return CartQuery::create()->findPk($cart->getId()) ?? $cart;
    }

    private function moduleId(string $code): int
    {
        return (int) (ModuleQuery::create()->findOneByCode($code)?->getId() ?? self::fail(\sprintf('No "%s" module installed.', $code)));
    }

    private function listenToPayment(string $eventName, callable $listener): void
    {
        $this->getService(EventDispatcherInterface::class)->addListener($eventName, $listener, 512);
        $this->paymentListeners[] = [$eventName, $listener];
    }
}
