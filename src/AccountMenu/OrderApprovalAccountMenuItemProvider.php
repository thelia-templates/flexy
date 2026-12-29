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

namespace FlexyBundle\AccountMenu;

use FlexyBundle\Service\OrderApprovalsEntry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Approvals", for a buyer whose role lets them decide on the orders of their company, and for one
 * whose own order was sent to an approver.
 */
final readonly class OrderApprovalAccountMenuItemProvider implements ShippedAccountMenuItemProviderInterface
{
    public function __construct(
        private OrderApprovalsEntry $approvals,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(service: 'translator')]
        private TranslatorInterface $translator,
    ) {
    }

    public function getItems(): iterable
    {
        if (!$this->approvals->isOffered()) {
            return [];
        }

        return [
            new AccountMenuItem('approvals', $this->translator->trans('Approvals'), $this->urlGenerator->generate('account_approvals'), 360),
        ];
    }
}
