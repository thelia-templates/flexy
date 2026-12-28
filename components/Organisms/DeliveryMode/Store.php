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
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Thelia\Api\Service\DataAccess\AttributeAccessService;
use Thelia\Domain\Cart\CartFacade;

/**
 * A live component as the cards of the other modes: the step does not render its cards again when the buyer
 * chooses one, each card reads the cart on its own once the step answered.
 */
#[AsLiveComponent]
class Store
{
    use DefaultActionTrait;

    public string $type = 'StoreDelivery';

    #[LiveProp(updateFromParent: true)]
    public int $moduleId = 0;

    #[LiveProp(updateFromParent: true)]
    public string $optionCode = '';

    #[LiveProp(updateFromParent: true)]
    public string $title = '';

    #[LiveProp(updateFromParent: true)]
    public string $description = '';

    #[LiveProp(updateFromParent: true)]
    public string $price = '';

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
        private readonly AttributeAccessService $attributeAccessService,
        private readonly CartFacade $cartFacade,
    ) {
    }

    public function getAddress(): array
    {
        return [
            'address1' => $this->attributeAccessService->attributeConfig('store_address1'),
            'address2' => $this->attributeAccessService->attributeConfig('store_address2'),
            'address3' => $this->attributeAccessService->attributeConfig('store_address3'),
            'zipCode' => $this->attributeAccessService->attributeConfig('store_zipcode'),
            'city' => $this->attributeAccessService->attributeConfig('store_city'),
        ];
    }

    // Read once the step answered a choice, as the cards of the other modes.
    #[LiveListener(CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED)]
    #[LiveListener(CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED)]
    public function getChecked(): bool
    {
        return $this->cartFacade->getDeliveryModuleId() === $this->moduleId;
    }
}
