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

use FlexyBundle\Enum\PaymentResumeRefusal;
use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Cart\Service\CartGuard;
use Thelia\Domain\Checkout\Exception\CheckoutException;
use Thelia\Domain\Checkout\Service\GuestCheckoutPolicy;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Whether the order of a payment reminder can still be paid, and the cart to pay it from.
 *
 * The cart an order was placed from is what the payment step pays: the core presents its unpaid order again, or
 * cancels it and gives its stock back when the payment module needs a new one. Nothing is written here.
 */
final readonly class UnpaidOrderResumption
{
    public function __construct(
        private OrderFacade $orderFacade,
        private CartGuard $cartGuard,
        private CartStockService $cartStock,
        private GuestCheckoutPolicy $guestCheckoutPolicy,
    ) {
    }

    /**
     * The cart to pay, or the reason there is nothing left to pay.
     *
     * Read on the cart and not on the order alone: an order replaced by another attempt on the same cart is
     * cancelled, and the attempt that replaced it is the one still to be paid, or the one already paid.
     *
     * @throws PropelException
     */
    public function cartToPay(Order $order): Cart|PaymentResumeRefusal
    {
        if ($this->isPaid($order)) {
            return PaymentResumeRefusal::AlreadyPaid;
        }

        $cart = CartQuery::create()->findPk((int) $order->getCartId());

        if (null === $cart || (int) $cart->getCustomerId() !== (int) $order->getCustomerId()) {
            return $order->isCancelled(false) ? PaymentResumeRefusal::Cancelled : PaymentResumeRefusal::ProductUnavailable;
        }

        $unpaidOrder = $this->orderFacade->findUnpaidOrderOf($cart);

        if (null === $unpaidOrder) {
            return PaymentResumeRefusal::Cancelled;
        }

        if (!$this->isStillSold($unpaidOrder, $cart)) {
            return PaymentResumeRefusal::ProductUnavailable;
        }

        // The core refuses the payment itself: said here, before a guest is sent from step to step to a sign-in form.
        if (true === $order->getCustomer()?->isGuest() && !$this->guestCheckoutPolicy->isGuestCheckoutAllowedForCart($cart)) {
            return PaymentResumeRefusal::AccountRequired;
        }

        return $cart;
    }

    /**
     * Whether both carts hold the same products in the same quantities: the core copies the cart of a visitor
     * who comes back signed out, and that copy is not another purchase to warn about.
     *
     * @throws PropelException
     */
    public function holdTheSameProducts(Cart $first, Cart $second): bool
    {
        return $this->quantitiesOf($first) === $this->quantitiesOf($second);
    }

    private function isPaid(Order $order): bool
    {
        if (null === $order->getCartId()) {
            return $order->isPaymentSecured();
        }

        foreach (OrderQuery::create()->filterByCartId($order->getCartId())->find() as $orderOfTheCart) {
            if ($orderOfTheCart->isPaymentSecured()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The lines of the order are asked first: the line of a deleted product leaves the cart without a trace, and the
     * buyer would pay for a smaller order without being told.
     */
    private function isStillSold(Order $order, Cart $cart): bool
    {
        $lines = OrderProductQuery::create()
            ->filterByOrderId($order->getId())
            ->filterByParent(null)
            ->find();

        foreach ($lines as $line) {
            if (OrderLineType::SERVICE === $line->getLineType()) {
                continue;
            }

            $product = ProductSaleElementsQuery::create()->findPk((int) $line->getProductSaleElementsId())?->getProduct();

            if (null === $product || 1 !== (int) $product->getVisible()) {
                return false;
            }
        }

        try {
            $this->cartGuard->checkCartNotEmpty($cart);
            $this->cartGuard->checkBundleLinesOrderable($cart);
            $this->cartGuard->checkLinesAreAvailable($cart);
        } catch (CheckoutException) {
            return false;
        }

        return !$this->cartStock->hasInsufficientStock($cart);
    }

    /**
     * @return array<int, float> by sale element
     */
    private function quantitiesOf(Cart $cart): array
    {
        $quantities = [];

        foreach ($cart->getCartItems() as $line) {
            $saleElementsId = (int) $line->getProductSaleElementsId();
            $quantities[$saleElementsId] = ($quantities[$saleElementsId] ?? 0.0) + (float) $line->getQuantity();
        }

        ksort($quantities);

        return $quantities;
    }
}
