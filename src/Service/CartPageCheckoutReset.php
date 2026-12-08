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

namespace FlexyBundle\Service;

use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Model\CartAddressQuery;
use Thelia\Model\CartQuery;

/**
 * What a visit to the cart page takes back from the checkout: the carrier, its postage and the payment, which are
 * asked again on the way forward.
 *
 * Not the delivery address. The core reset clears it with the rest, but it is the buyer's choice and not something
 * the cart page invalidates: a buyer who picked another address at the delivery step and comes back to the cart
 * would find the default one again, and everything the cart page shows from the address (the estimate of a theme
 * hook, a module quoting the postage) would be worked out for a place nobody chose.
 */
final readonly class CartPageCheckoutReset
{
    public function __construct(
        private CartFacade $cartFacade,
        private CheckoutFacade $checkoutFacade,
    ) {
    }

    /**
     * @throws PropelException
     */
    public function reset(): void
    {
        $cart = $this->cartFacade->getOrCreateFromSession();
        $deliveryAddressId = $cart->getAddressDeliveryId();

        $this->checkoutFacade->resetCheckout();

        // The reset only emptied the column: the cart's copy of the address is still there. One a visit would have
        // lost since (deleted behind the cart's back) is not given back.
        if (null === $deliveryAddressId || null === CartAddressQuery::create()->findPk($deliveryAddressId)) {
            return;
        }

        CartQuery::create()->findPk($cart->getId())?->setAddressDeliveryId($deliveryAddressId)->save();
    }
}
