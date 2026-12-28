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

namespace FlexyBundle\Components\Organisms\DeliveryMode;

use FlexyBundle\Event\CheckoutEvents;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Thelia\Domain\Cart\CartFacade;

#[AsLiveComponent]
class Pickup
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    public string $type = 'PickupDelivery';

    #[LiveProp(updateFromParent: true)]
    public int $moduleId = 0;

    #[LiveProp(updateFromParent: true)]
    public string $optionCode = '';

    #[LiveProp(updateFromParent: true)]
    public string $title = '';

    #[LiveProp(updateFromParent: true)]
    public string $price = '';

    /** Read by the card it extends, which a carrier of this kind never describes. */
    public string $description = '';

    /** Icon shown on the right of the card, none when empty. */
    #[LiveProp(updateFromParent: true)]
    public string $icon = '';

    /** The first day the parcel may arrive, Y-m-d, empty when the option gives no estimate. */
    #[LiveProp(updateFromParent: true)]
    public string $earliestDelivery = '';

    /** The last day the parcel may arrive, Y-m-d, empty when the option gives no estimate. */
    #[LiveProp(updateFromParent: true)]
    public string $latestDelivery = '';

    /**
     * Not read by the card: the step passes it so that the card is rendered again when the buyer changes the address,
     * which takes the carrier off the cart.
     */
    #[LiveProp(updateFromParent: true)]
    public ?int $deliveryAddressId = null;

    /**
     * The carrier of the cart as the step knows it. Not read by the card: the step passes it so that the card is
     * rendered again when the carrier leaves the cart while the address keeps its id, chosen again or edited.
     */
    #[LiveProp(updateFromParent: true)]
    public ?int $deliveryModuleId = null;

    public function __construct(
        private readonly CartFacade $cartFacade,
    ) {
    }

    // Read once the step answered a choice, never on the click: the click reaches the step
    // at the same time, and a card reading the cart then reads it before the step wrote it.
    // The card marks itself on the click (base_controller.js).
    #[LiveListener(CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED)]
    #[LiveListener(CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED)]
    public function getChecked(): bool
    {
        return $this->cartFacade->getDeliveryModuleId() === $this->moduleId;
    }
}
