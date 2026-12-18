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

use FlexyBundle\Components\Organisms\NextButton\Base;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\TwigComponent\ComponentFactory;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Shipping\DestinationRestriction\DestinationRestrictionFacade;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Country;
use Thelia\Model\CountryArea;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Product;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The button out of the delivery step judges the carrier by the core's own delivery rule, short of the postage quote:
 * a carrier deactivated since it was chosen, or one that does not serve the address, greys the button out instead of
 * letting the buyer click into a refusal. The quote itself is never asked from here, the button being drawn again on
 * every live event.
 *
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class NextButtonDeliveryRuleTest extends IntegrationTestCase
{
    private FixtureFactory $factory;
    private int $quotes = 0;
    private ?\Closure $quoteListener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->quoteListener = function (): void {
            ++$this->quotes;
        };
        $this->getService(EventDispatcherInterface::class)->addListener(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, $this->quoteListener, 512);
    }

    protected function tearDown(): void
    {
        if (null !== $this->quoteListener) {
            $this->getService(EventDispatcherInterface::class)->removeListener(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, $this->quoteListener);
        }

        parent::tearDown();
    }

    public function testACarrierThatServesTheAddressLetsTheBuyerOn(): void
    {
        $carrier = $this->carrier();
        $country = $this->factory->country();
        $this->serve($country, $carrier);
        $this->cartInSessionShippedWith($carrier, $country);

        $button = $this->deliveryButton();

        self::assertTrue($button->getIsValid());
        self::assertSame(0, $this->quotes, 'the carrier is never asked for a quote');
    }

    public function testACarrierDeactivatedSinceItWasChosenGreysTheButtonOut(): void
    {
        $carrier = $this->carrier();
        $country = $this->factory->country();
        $this->serve($country, $carrier);
        $this->cartInSessionShippedWith($carrier, $country);
        $carrier->setActivate(0)->save($this->getPropelConnection());

        $button = $this->deliveryButton();

        self::assertFalse($button->getIsValid());
        self::assertSame('delivery_module', $button->getDisabledReason());
    }

    public function testACarrierThatDoesNotServeTheAddressGreysTheButtonOut(): void
    {
        $carrier = $this->carrier();
        $this->cartInSessionShippedWith($carrier, $this->factory->country(['isoalpha2' => 'ZZ', 'isoalpha3' => 'ZZZ', 'isocode' => '999']));

        $button = $this->deliveryButton();

        self::assertFalse($button->getIsValid());
        self::assertSame('delivery_module', $button->getDisabledReason());
    }

    public function testADownloadRefusedForTheInvoiceAddressAsksForAnotherInvoiceAddress(): void
    {
        $this->skipWithoutDestinationRestrictions();
        $this->cartWithARestrictedProduct(virtual: true);

        $button = $this->deliveryButton();

        self::assertFalse($button->getIsValid());
        self::assertSame('invoice_address', $button->getDisabledReason());
    }

    public function testAParcelRefusedForTheDeliveryAddressStillAsksForAnotherDeliveryAddress(): void
    {
        $this->skipWithoutDestinationRestrictions();
        $this->cartWithARestrictedProduct(virtual: false);

        $button = $this->deliveryButton();

        self::assertFalse($button->getIsValid());
        self::assertSame('delivery_address', $button->getDisabledReason());
    }

    private function skipWithoutDestinationRestrictions(): void
    {
        if (!class_exists(DestinationRestrictionFacade::class)) {
            self::markTestSkipped('The core published does not carry the destination restrictions yet.');
        }
    }

    /**
     * A cart with a parcel (so that the delivery step stands) and a product refused to a country: the delivery address
     * is in that country when the product is a parcel, the invoice address when it is a download.
     */
    private function cartWithARestrictedProduct(bool $virtual): void
    {
        $refused = $this->factory->country();
        $served = $this->factory->country(['isocode' => '8'.random_int(10, 99), 'isoalpha2' => 'Y'.\chr(random_int(65, 90)), 'isoalpha3' => 'Y'.\chr(random_int(65, 90)).\chr(random_int(65, 90))]);
        $carrier = $this->carrier();
        $this->serve($refused, $carrier);
        $this->serve($served, $carrier);

        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($customer);
        $category = $this->factory->category();
        $taxRule = $this->factory->taxRule();
        $currency = $this->factory->currency();
        $this->factory->cartItem($cart, $this->factory->product($category, $taxRule, $currency));
        $restricted = $this->factory->product($category, $taxRule, $currency, ['title' => 'Restricted product']);
        $restricted->setVirtual($virtual ? 1 : 0)->save($this->getPropelConnection());
        $this->factory->cartItem($cart, $restricted);
        $this->refuse($restricted, $refused);

        $delivery = $this->factory->cartAddress(null, $virtual ? $served : $refused);
        $invoice = $this->factory->cartAddress(null, $virtual ? $refused : $served);
        $cart->setAddressDeliveryId($delivery->getId())->setAddressInvoiceId($invoice->getId())->setDeliveryModuleId($carrier->getId())->save($this->getPropelConnection());

        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);
    }

    private function refuse(Product $product, Country $country): void
    {
        $facade = $this->getService(DestinationRestrictionFacade::class);
        $group = $facade->save(null, 'next-button-'.bin2hex(random_bytes(4)), 0, true, ['en_US' => ['title' => 'Group', 'reason' => 'Licence']]);
        $facade->addDestination($group->getId(), $country->getId());
        $facade->attachProduct($group->getId(), $product->getId());
    }

    private function carrier(): Module
    {
        return ModuleQuery::create()->filterByType(2)->filterByActivate(1)->findOne()
            ?? self::fail('No delivery module installed: run bin/test-prepare.');
    }

    private function serve(Country $country, Module $carrier): void
    {
        $area = (new Area())->setName('Next button area');
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($country->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($carrier->getId())->save($this->getPropelConnection());
    }

    private function cartInSessionShippedWith(Module $carrier, Country $country): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $cart = $this->factory->cart($customer);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->factory->cartItem($cart, $product);
        $address = $this->factory->cartAddress(null, $country);
        $cart->setAddressDeliveryId($address->getId())->setDeliveryModuleId($carrier->getId())->save($this->getPropelConnection());

        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);
    }

    private function deliveryButton(): Base
    {
        $components = $this->getService('ux.twig_component.component_factory');
        self::assertInstanceOf(ComponentFactory::class, $components);
        $button = $components->get('Organisms:NextButton:Base');
        self::assertInstanceOf(Base::class, $button);
        $button->mount('delivery', '/order/invoice');

        return $button;
    }
}
