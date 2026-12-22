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

namespace FlexyBundle\Enum;

/**
 * Why the payment link of a reminder opens no payment step. The value is the code the template words.
 */
enum PaymentResumeRefusal: string
{
    /** Forged, altered, expired, or the order of someone else: one answer for all, nothing says which. */
    case InvalidLink = 'invalid-link';
    case AlreadyPaid = 'already-paid';
    case Cancelled = 'cancelled';
    case ProductUnavailable = 'product-unavailable';
    /** Placed by a guest, in a shop that no longer sells this cart without an account. */
    case AccountRequired = 'account-required';
}
