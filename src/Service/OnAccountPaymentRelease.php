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
use Thelia\Domain\Checkout\Service\CheckoutProgressionService;
use Thelia\Model\Cart;

/**
 * Lets the buyer choose again: a payment on account the core no longer lets this buyer use (their account was
 * blocked, the order outgrew their limit) is dropped from the cart. Left on it, the step that judges the credit
 * would turn the buyer back before the payment, which is where the other ways to pay are. The reason is told
 * there, once, by the list of payment methods.
 */
final readonly class OnAccountPaymentRelease
{
    public function __construct(
        private CheckoutProgressionService $progression,
    ) {
    }

    /**
     * @return bool whether the payment was dropped
     *
     * @throws PropelException
     */
    public function releaseIfRefused(Cart $cart): bool
    {
        if (CheckoutTrail::CREDIT_ON_ACCOUNT_STEP !== BundleLines::firstViolationOf($this->progression, $cart)?->stepCode) {
            return false;
        }

        self::release($cart);
        $this->progression->forget();

        return true;
    }

    /**
     * @throws PropelException
     */
    public static function release(Cart $cart): void
    {
        // The core's entry casts a missing module to 0: the model is where null is written.
        $cart->setPaymentModuleId(null)->setCustomerPaymentMethodId(null)->save();
    }
}
