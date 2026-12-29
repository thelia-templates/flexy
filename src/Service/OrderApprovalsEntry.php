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

use Thelia\Model\OrderApprovalRequestQuery;

/**
 * Whether the approvals of the account concern the signed-in customer: they decide on the orders of
 * their company, or an order of their own was sent to an approver.
 */
final readonly class OrderApprovalsEntry
{
    public function __construct(
        private CompanyAccount $companyAccount,
    ) {
    }

    public function isOffered(): bool
    {
        return $this->companyAccount->view()->canApproveOrders || $this->hasRequests();
    }

    private function hasRequests(): bool
    {
        $customer = $this->companyAccount->customer();

        return null !== $customer && OrderApprovalRequestQuery::create()->filterByCustomerId((int) $customer->getId())->exists();
    }
}
