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
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Country;
use Thelia\Model\CountryArea;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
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
