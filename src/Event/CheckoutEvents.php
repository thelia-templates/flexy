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

namespace FlexyBundle\Event;

/**
 * Browser-side LiveComponent event names shared by the checkout components.
 *
 * Alongside these, the checkout uses one unnamed event: 'updateNextButton'. It carries
 * no argument and means "something the next button depends on has changed" — a delivery
 * choice, an invoice address, a pickup point, a consent box. Every component that
 * changes such a thing emits it and NextButton listens to it, which is why a new one
 * of those does not need an event of its own here.
 */
final class CheckoutEvents
{
    public const UPDATE_ITEM_QUANTITY_EVENT = 'UPDATE_ITEM_QUANTITY_EVENT';
    public const ADD_ITEM_EVENT = 'CART_ADD_ITEM_EVENT';
    public const DELETE_ITEM_EVENT = 'CART_DELETE_ITEM_EVENT';
    public const SET_DELIVERY_MODULE_OPTION = 'SET_DELIVERY_MODULE_OPTION';

    /**
     * Emitted by the delivery step once the carrier is written on the cart, for the cards
     * that show which carrier is selected. Carries `choice`, the number the card gave the
     * choice it answers, null when the choice came without one.
     */
    public const DELIVERY_MODULE_OPTION_SAVED = 'DELIVERY_MODULE_OPTION_SAVED';

    /**
     * Emitted by the delivery step when it does not write the carrier chosen on the cart: an
     * option the cart is not offered, or the carrier of a quote. The cards read the cart again
     * and take the mark off the one refused. Carries `choice`, as the event above.
     */
    public const DELIVERY_MODULE_OPTION_REFUSED = 'DELIVERY_MODULE_OPTION_REFUSED';

    /**
     * Emitted by the delivery date picker once a day, or a slot, is written on the cart.
     */
    public const DELIVERY_DATE_CHOSEN = 'DELIVERY_DATE_CHOSEN';
    public const SET_PAYMENT_MODULE_ID = 'SET_PAYMENT_MODULE_ID';

    /**
     * Emitted by whatever changed the amount an instant payment means (a gift card, a
     * wallet) applies to the cart, for the payment step to read the composition again:
     * the amount left to pay, and the payment methods that follow from it.
     */
    public const PAYMENT_PARTS_CHANGED = 'PAYMENT_PARTS_CHANGED';
    public const SET_DELIVERY_ORDER_ADDRESS_ID = 'SET_DELIVERY_ORDER_ADDRESS_ID';
    public const SET_INVOICE_ORDER_ADDRESS_ID = 'SET_INVOICE_ORDER_ADDRESS_ID';
    public const ADD_NEW_DELIVERY_ADDRESS = 'ADD_NEW_DELIVERY_ADDRESS';
    public const EDIT_DELIVERY_ADDRESS = 'EDIT_DELIVERY_ADDRESS';
    public const EDIT_INVOICE_ADDRESS = 'EDIT_INVOICE_ADDRESS';
    public const REMOVE_INVOICE_ORDER_ADDRESS_ID = 'REMOVE_INVOICE_ORDER_ADDRESS_ID';
    public const DELETE_DELIVERY_ADDRESS = 'DELETE_DELIVERY_ADDRESS';
    public const ADD_PROMO_CODE = 'ADD_PROMO_CODE';

    /**
     * Plain DOM events, not LiveComponent ones: dispatched on the root element of the component once a cart change went
     * through, they bubble to `document` and carry `{pse: <product sale element id>, quantity: <quantity added or removed>}`.
     * They are what analytics scripts listen to (the GoogleTagManager module's `addToCart.js` is one); nothing in the theme
     * itself depends on them. Never dispatched for a change the cart refused.
     */
    public const BROWSER_ADD_PSE = 'addPseToCart';
    public const BROWSER_REMOVE_PSE = 'removePseFromCart';
}
