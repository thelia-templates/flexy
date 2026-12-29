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

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalExpiry;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\Quote;

/**
 * The approval request that stands for the order of an accepted quote: the buyer goes on from it, and does
 * not send the same order to the approver again.
 */
final readonly class QuoteApproval
{
    public function __construct(
        private OrderApprovalExpiry $expiry,
    ) {
    }

    /**
     * The request the approver accepted and that is not ordered yet, else the one that still waits for a decision.
     */
    public function requestFor(Quote $quote, Customer $customer): ?OrderApprovalRequest
    {
        $waiting = null;

        foreach (OrderApprovalRequestQuery::create()
            ->filterByQuoteId((int) $quote->getId())
            ->filterByQuoteRevision((int) $quote->getCurrentRevision())
            ->filterByCustomerId((int) $customer->getId())
            ->filterByOrderId(null, Criteria::ISNULL)
            ->filterByStatus([OrderApprovalStatus::Pending->value, OrderApprovalStatus::Accepted->value], Criteria::IN)
            ->orderById(Criteria::DESC)
            ->find() as $request) {
            $status = $this->expiry->statusOf($request);

            if (OrderApprovalStatus::Accepted === $status) {
                return $request;
            }

            if (OrderApprovalStatus::Pending === $status) {
                $waiting ??= $request;
            }
        }

        return $waiting;
    }
}
