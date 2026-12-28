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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\LiveResponder;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Symfony\UX\TwigComponent\ComponentFactory;
use Symfony\UX\TwigComponent\ComponentRenderer;
use Symfony\UX\TwigComponent\MountedComponent;
use Thelia\Api\Bridge\Propel\Event\DeliveryModuleOptionEvent;
use Thelia\Api\Resource\DeliveryModuleOption;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Checkout\Enum\DeliveryMode;
use Thelia\Domain\Checkout\Exception\QuoteDeliveryImposedException;
use Thelia\Model\AddressQuery;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\CountryArea;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;
use Twig\Runtime\EscaperRuntime;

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

    private int $otherAddressId = 0;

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

    public function testTheAddressesAndTheCarriersAreGroupsOfNamedRadios(): void
    {
        $this->cartOfferedACarrier();
        $twig = $this->getService('twig');
        self::assertInstanceOf(Environment::class, $twig);

        $crawler = new Crawler($twig->createTemplate('{{ component("Organisms:Delivery:Base") }}')->render());
        $groups = $crawler->filter('[role="radiogroup"]');

        self::assertCount(2, $groups, 'The addresses and the carriers.');
        self::assertSame([2, 1], $groups->each(static fn (Crawler $group): int => $group->filter('button[role="radio"]')->count()));
        self::assertCount(3, $crawler->filter('.RadioButton'), 'No round button is left out.');
        foreach ($groups as $group) {
            $this->assertNamed($crawler, $group);
            self::assertStringContainsString('radio-group', $group->getAttribute('data-controller'), 'The arrow keys.');
        }
        foreach ($crawler->filter('[role="radio"]') as $radio) {
            $this->assertNamed($crawler, $radio);
            $checked = str_contains(' '.$radio->getAttribute('class').' ', ' checked ');
            self::assertSame($checked ? 'true' : 'false', $radio->getAttribute('aria-checked'));
        }
        self::assertCount(1, $groups->first()->filter('[aria-checked="true"]'), 'The default address is the one chosen.');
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

    /**
     * @return array<string, array{string, string}> the kind of carrier, and the card that draws it
     */
    public static function cardsOfEveryKind(): array
    {
        return [
            'home delivery' => [DeliveryMode::DELIVERY->value, 'HomeDelivery'],
            'store pickup' => [DeliveryMode::LOCAL_PICKUP->value, 'StoreDelivery'],
            'pickup point' => [DeliveryMode::PICKUP->value, 'PickupDelivery'],
        ];
    }

    #[DataProvider('cardsOfEveryKind')]
    public function testNoCardStaysMarkedWhenTheAddressChangesAfterAChoice(string $mode, string $cardType): void
    {
        $this->cartOfferedACarrier($mode);
        // The step gives the cart the default address of the buyer when it is first drawn.
        $this->cardsOfTheStep();
        $this->step()[0]->selectDeliveryModuleOption(self::OPTION, $this->carrierId, 1);

        $marked = $this->cardsOfTheStep();
        self::assertSame([$cardType => true], $marked['marks'], 'The card of the carrier chosen is marked.');

        // The step is rendered again with the new address; the cart has no carrier for it.
        $this->step()[0]->selectDeliveryAddress($this->otherAddressId);
        self::assertNull($this->getService(CartFacade::class)->getDeliveryModuleId(), 'The carrier went with the address.');

        self::assertSame([$cardType => false], $this->marksShown($marked, $this->cardsOfTheStep()), 'No card is marked: the cart has no carrier.');
    }

    public function testNoCardStaysMarkedWhenTheAddressLeftForAStorePickupIsChosenAgain(): void
    {
        $this->cartOfferedACarrier(DeliveryMode::LOCAL_PICKUP->value, 'localpickup');
        $step = $this->step()[0];
        $step->selectDeliveryAddress($this->otherAddressId);
        // The store pickup puts the cart back on the default address; the step still holds the one chosen before.
        $step->selectDeliveryModuleOption('localpickup', $this->carrierId, 1);
        self::assertNotSame($this->otherAddressId, $this->getService(CartFacade::class)->getDeliveryAddressId(), 'The cart is back on the default address.');

        $this->assertTheMarkGoesWithTheCarrier($step, 'StoreDelivery', function () use ($step): void {
            $step->selectDeliveryAddress($this->otherAddressId);
        });
    }

    #[DataProvider('cardsOfEveryKind')]
    public function testNoCardStaysMarkedWhenTheSameAddressIsChosenAgain(string $mode, string $cardType): void
    {
        $this->cartOfferedACarrier($mode);
        $step = $this->step()[0];
        $step->selectDeliveryAddress($this->otherAddressId);
        $step->selectDeliveryModuleOption(self::OPTION, $this->carrierId, 1);

        $this->assertTheMarkGoesWithTheCarrier($step, $cardType, function () use ($step): void {
            $step->selectDeliveryAddress($this->otherAddressId);
        });
    }

    #[DataProvider('cardsOfEveryKind')]
    public function testNoCardStaysMarkedWhenTheAddressIsEditedToAnotherPlace(string $mode, string $cardType): void
    {
        // The core moves the delivery address of a virtual cart along with the edit, and its carrier stays.
        $this->cartOfferedACarrier($mode, virtual: false);
        $step = $this->step()[0];
        $step->selectDeliveryAddress($this->otherAddressId);
        $step->selectDeliveryModuleOption(self::OPTION, $this->carrierId, 1);

        $this->assertTheMarkGoesWithTheCarrier($step, $cardType, function () use ($step): void {
            $step->setEditingAddress($this->otherAddressId);
            (AddressQuery::create()->findPk($this->otherAddressId) ?? self::fail('The address is gone.'))
                ->setCity('Another city')->save($this->getPropelConnection());
            $step->addressSaved();
        });
    }

    #[DataProvider('cardsOfEveryKind')]
    public function testTheChildrenOfAnUnmarkedCardFollowTheMarkOfTheCardAlone(string $mode, string $cardType): void
    {
        $this->cartOfferedACarrier($mode);

        $twig = $this->getService('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $card = (new Crawler($twig->createTemplate('{{ component("Organisms:Delivery:Base") }}', 'delivery-step.html.twig')->render()))->filter('.'.$cardType);

        self::assertCount(1, $card);
        self::assertNotContains('selected', explode(' ', (string) $card->attr('class')), 'The server has not marked the card.');
        // A card marked on the click shows what is in it at once: a utility class that hides the children would still
        // hide them until the server answers, whatever the card's own mark says.
        self::assertNotContains('hidden', explode(' ', (string) $card->filter('.DeliveryMode-children')->attr('class')));
    }

    private function assertTheMarkGoesWithTheCarrier(DeliveryStep $step, string $cardType, callable $change): void
    {
        $marked = $this->cardsOfTheStep($step);
        self::assertSame([$cardType => true], $marked['marks'], 'The card of the carrier chosen is marked.');
        $addressId = $step->deliveryAddressId;

        $change();

        self::assertNull($this->getService(CartFacade::class)->getDeliveryModuleId(), 'The carrier left the cart.');
        self::assertSame($addressId, $step->deliveryAddressId, 'The step holds the address it already had.');
        self::assertSame([$cardType => false], $this->marksShown($marked, $this->cardsOfTheStep($step)), 'No card is marked: the cart has no carrier.');
    }

    /**
     * The page keeps the card it has unless the step hands the card something new: when the step is rendered
     * again, a live card is rendered again only if the props the step passes it changed, which its fingerprint says.
     *
     * @param array{marks: array<string, bool>, fingerprints: array<string, string>} $before
     * @param array{marks: array<string, bool>, fingerprints: array<string, string>} $after
     *
     * @return array<string, bool> per card, whether the buyer sees it marked
     */
    private function marksShown(array $before, array $after): array
    {
        $shown = [];
        foreach ($after['marks'] as $type => $mark) {
            $shown[$type] = $after['fingerprints'][$type] !== $before['fingerprints'][$type] ? $mark : $before['marks'][$type];
        }

        return $shown;
    }

    /**
     * @param DeliveryStep|null $step the step as its actions left it, a step the page is loaded with when absent
     *
     * @return array{marks: array<string, bool>, fingerprints: array<string, string>} per card of the step, whether the
     *                                                                                server marks it and the fingerprint of what the step passes it
     */
    private function cardsOfTheStep(?DeliveryStep $step = null): array
    {
        if (null === $step) {
            $twig = $this->getService('twig');
            self::assertInstanceOf(Environment::class, $twig);
            $html = $twig->createTemplate('{{ component("Organisms:Delivery:Base") }}', 'delivery-step.html.twig')->render();
        } else {
            $renderer = $this->getService('ux.twig_component.component_renderer');
            self::assertInstanceOf(ComponentRenderer::class, $renderer);
            // The id the page sends back with each request of the step.
            $attributes = new ComponentAttributes(['id' => 'delivery-step'], new EscaperRuntime());
            $html = $renderer->render(new MountedComponent('Organisms:Delivery:Base', $step, $attributes));
        }

        $cards = (new Crawler($html))->filter('.DeliveryMode');
        self::assertCount(1, $cards, 'The step offers the carrier to the cart.');

        $marks = [];
        $fingerprints = [];
        foreach ($cards as $card) {
            $card = new Crawler($card);
            $type = array_values(array_intersect(explode(' ', (string) $card->attr('class')), ['HomeDelivery', 'StoreDelivery', 'PickupDelivery']))[0];
            $marks[$type] = \in_array('selected', explode(' ', (string) $card->attr('class')), true);
            $fingerprints[$type] = (string) $card->attr('data-live-fingerprint-value');
        }

        return ['marks' => $marks, 'fingerprints' => $fingerprints];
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

    private function assertNamed(Crawler $page, \DOMElement $element): void
    {
        $name = $element->getAttribute('aria-label');
        foreach (array_filter(explode(' ', $element->getAttribute('aria-labelledby').' '.$element->getAttribute('aria-describedby'))) as $id) {
            self::assertCount(1, $page->filter(\sprintf('[id="%s"]', $id)), $id);
            $name .= $page->filter(\sprintf('[id="%s"]', $id))->text();
        }

        self::assertNotSame('', trim($name));
    }

    private function cartOfferedACarrier(?string $mode = null, string $optionCode = self::OPTION, bool $virtual = true): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $country = $factory->country();
        $factory->address($customer, $country)->setIsDefault(1)->save($this->getPropelConnection());
        $other = $factory->address($customer, $country);
        $other->save($this->getPropelConnection());
        $this->otherAddressId = $other->getId();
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
        $offer = static function (DeliveryModuleOptionEvent $event) use ($carrierId, $optionCode): void {
            if ($event->getModule()->getId() === $carrierId) {
                $event->appendDeliveryModuleOptions(
                    (new DeliveryModuleOption())->setCode($optionCode)->setValid(true)->setTitle('Card mark test')->setDescription('')->setImage('')->setPostage(0.0)->setPostageTax(0.0)->setPostageUntaxed(0.0),
                );
            }
        };
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_OPTIONS, $offer, 0);

        if (null !== $mode) {
            // What kind of card draws the carrier is the carrier's word, given when its postage is asked.
            $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event) use ($carrierId, $mode): void {
                if ($event->getModule()->getModuleModel()->getId() === $carrierId) {
                    // The virtual carrier turns a physical cart down by itself.
                    $event->setDeliveryMode($mode)->setValidModule(true)->setPostage(0.0);
                }
            }, -100);
        }

        $cart = $factory->cart($customer);
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 10]);
        $product->setVirtual($virtual ? 1 : 0)->save($this->getPropelConnection());
        $factory->cartItem($cart, $product);

        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);
    }
}
