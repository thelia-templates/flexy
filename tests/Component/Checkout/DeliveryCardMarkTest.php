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

use FlexyBundle\Components\Organisms\Delivery\Base as DeliveryStep;
use FlexyBundle\Event\CheckoutEvents;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\LiveResponder;
use Symfony\UX\TwigComponent\ComponentFactory;
use Thelia\Api\Bridge\Propel\Event\DeliveryModuleOptionEvent;
use Thelia\Api\Resource\DeliveryModuleOption;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\Exception\QuoteDeliveryImposedException;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\CountryArea;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;

/**
 * The card of the carrier a buyer chose was marked only once two round trips came back: the step writing the carrier
 * on the cart, then the card reading the cart again, seconds on a busy shop. The card now marks itself on the click,
 * and the step tells the cards what came of the choice, under the number the card gave it: written or refused.
 *
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class DeliveryCardMarkTest extends IntegrationTestCase
{
    private const OPTION = 'card-mark-test';

    /** @var list<array{string, callable}> */
    private array $listeners = [];

    private int $carrierId = 0;

    protected function tearDown(): void
    {
        foreach ($this->listeners as [$event, $listener]) {
            $this->getService(EventDispatcherInterface::class)->removeListener($event, $listener);
        }
        $this->listeners = [];

        parent::tearDown();
    }

    public function testTheCardMarksItselfOnTheClick(): void
    {
        $this->cartOfferedACarrier();

        $twig = $this->getService('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $crawler = new Crawler($twig->createTemplate('{{ component("Organisms:Delivery:Base") }}', 'delivery-step.html.twig')->render());
        $card = $crawler->filter('.DeliveryMode');

        self::assertCount(1, $card, 'The step offers the carrier to the cart.');
        self::assertContains('Organisms--DeliveryMode--base', explode(' ', (string) $card->attr('data-controller')));

        $radio = $card->filter('.RadioButton');
        // The card first; the former emit after it is only run for a click made before the controller arrived.
        self::assertSame('Organisms--DeliveryMode--base#choose live#emit', $radio->attr('data-action'), 'The click goes to the card first, not to the server.');
        // The parameters stay those `live#emit` read: the end-to-end tests of the shop find the radio by them.
        self::assertSame(CheckoutEvents::SET_DELIVERY_MODULE_OPTION, $radio->attr('data-live-event-param'));
        self::assertSame(self::OPTION, $radio->attr('data-live-option-code-param'));
        self::assertSame((string) $this->carrierId, $radio->attr('data-live-module-id-param'));
    }

    public function testTheStepHandsTheNumberOfTheChoiceBackOnceTheCarrierIsWritten(): void
    {
        $this->cartOfferedACarrier();
        [$step, $responder] = $this->step();

        $step->selectDeliveryModuleOption(self::OPTION, $this->carrierId, 7);

        self::assertSame([['choice' => 7]], $this->emitted($responder, CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED));
        self::assertSame([], $this->emitted($responder, CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED));
    }

    public function testTheStepTellsTheCardsItRefusedAnOptionTheCartIsNotOffered(): void
    {
        $this->cartOfferedACarrier();
        [$step, $responder] = $this->step();

        $step->selectDeliveryModuleOption('not-offered', $this->carrierId, 8);

        // Without it the card clicked would keep the mark it put on itself.
        self::assertSame([['choice' => 8]], $this->emitted($responder, CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED));
        self::assertSame([], $this->emitted($responder, CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED));
    }

    public function testTheStepTellsTheCardsItRefusedAnotherCarrierThanTheOneOfAQuote(): void
    {
        $this->cartOfferedACarrier();
        // Above the guard of the core (200), as it refuses a carrier the quote of the cart does not name.
        $this->listen(TheliaEvents::CART_SET_DELIVERY_MODULE, static function (): void {
            throw QuoteDeliveryImposedException::aboutTheCarrier();
        }, 300);
        [$step, $responder] = $this->step();

        $step->selectDeliveryModuleOption(self::OPTION, $this->carrierId, 9);

        self::assertSame([['choice' => 9]], $this->emitted($responder, CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED));
        self::assertSame([], $this->emitted($responder, CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED));
    }

    public function testAChoiceWithoutNumberIsStillWritten(): void
    {
        // A theme that kept the former card emits the event without one.
        $this->cartOfferedACarrier();
        [$step, $responder] = $this->step();

        $step->selectDeliveryModuleOption(self::OPTION, $this->carrierId);

        self::assertSame([['choice' => null]], $this->emitted($responder, CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED));
    }

    private function listen(string $event, callable $listener, int $priority): void
    {
        $this->getService(EventDispatcherInterface::class)->addListener($event, $listener, $priority);
        $this->listeners[] = [$event, $listener];
    }

    /** @return array{DeliveryStep, LiveResponder} */
    private function step(): array
    {
        $factory = $this->getService('ux.twig_component.component_factory');
        self::assertInstanceOf(ComponentFactory::class, $factory);
        $step = $factory->get('Organisms:Delivery:Base');
        self::assertInstanceOf(DeliveryStep::class, $step);
        $responder = new LiveResponder();
        $step->setLiveResponder($responder);

        return [$step, $responder];
    }

    /** @return list<array<string, mixed>> */
    private function emitted(LiveResponder $responder, string $event): array
    {
        return array_values(array_map(
            static fn (array $emitted): array => $emitted['data'],
            array_filter($responder->getEventsToEmit(), static fn (array $emitted): bool => $emitted['event'] === $event),
        ));
    }

    private function cartOfferedACarrier(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $country = $factory->country();
        $factory->address($customer, $country)->setIsDefault(1)->save($this->getPropelConnection());
        $carrier = ModuleQuery::create()->filterByCode('VirtualProductDelivery')->filterByActivate(1)->findOne()
            ?? self::fail('No active VirtualProductDelivery module: run bin/test-prepare.');
        $this->carrierId = $carrier->getId();

        // The country of the address sits in a shipping zone the carrier serves.
        $area = (new Area())->setName('Delivery card mark test area');
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($country->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($carrier->getId())->save($this->getPropelConnection());

        // The virtual carrier builds no option of its own: the test gives it one, as a carrier module does.
        $carrierId = $this->carrierId;
        $offer = static function (DeliveryModuleOptionEvent $event) use ($carrierId): void {
            if ($event->getModule()->getId() === $carrierId) {
                $event->appendDeliveryModuleOptions(
                    (new DeliveryModuleOption())->setCode(self::OPTION)->setValid(true)->setTitle('Card mark test')->setDescription('')->setImage('')->setPostage(0.0)->setPostageTax(0.0)->setPostageUntaxed(0.0),
                );
            }
        };
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_OPTIONS, $offer, 0);

        $cart = $factory->cart($customer);
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 10]);
        $product->setVirtual(1)->save($this->getPropelConnection());
        $factory->cartItem($cart, $product);

        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);
    }
}
