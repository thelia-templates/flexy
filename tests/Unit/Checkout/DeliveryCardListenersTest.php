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

namespace FlexyBundle\Tests\Unit\Checkout;

use FlexyBundle\Components\Organisms\DeliveryMode\Home;
use FlexyBundle\Components\Organisms\DeliveryMode\Pickup;
use FlexyBundle\Components\Organisms\DeliveryMode\Store;
use FlexyBundle\Event\CheckoutEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveListener;

/**
 * A delivery card read the cart on the click, at the moment the step was writing the carrier on it: it often read
 * the cart before, rendered itself not chosen, and was marked only once it read the cart a second time. Each card
 * now reads the cart once the step answered the choice, written or refused, and marks itself on the click.
 */
final class DeliveryCardListenersTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
    public static function cards(): iterable
    {
        yield 'home' => [Home::class];
        yield 'pickup' => [Pickup::class];
        yield 'store' => [Store::class];
    }

    #[DataProvider('cards')]
    public function testTheCardIsALiveComponentOfItsOwn(string $card): void
    {
        // Its root is then its own: a render of the step leaves the mark put on it by the click where it is.
        self::assertNotEmpty((new \ReflectionClass($card))->getAttributes(AsLiveComponent::class));
    }

    #[DataProvider('cards')]
    public function testTheCardReadsTheCartOnlyOnceTheStepAnswered(string $card): void
    {
        self::assertSame(
            [CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED, CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED],
            $this->eventsHeardBy($card),
        );
    }

    /** @return list<string> */
    private function eventsHeardBy(string $card): array
    {
        $events = [];

        foreach ((new \ReflectionClass($card))->getMethods() as $method) {
            foreach ($method->getAttributes(LiveListener::class) as $listener) {
                $events[] = $listener->newInstance()->getEventName();
            }
        }

        return $events;
    }
}
