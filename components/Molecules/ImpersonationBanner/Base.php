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

namespace FlexyBundle\Components\Molecules\ImpersonationBanner;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;

/**
 * Tells an administrator, on every page, that they are using the shop on behalf of a customer,
 * and lets them take their own identity back.
 *
 * Rendered by base.html.twig outside of any block, so that no page can leave it out, and with no
 * way to close it: it is the one sign that what is done here is done in the name of somebody
 * else. It reads the marker the core keeps in the session, with no query.
 */
#[AsTwigComponent]
class Base
{
    public function __construct(
        // Optional: the service exists only in a core that carries the impersonation, and the CI of the theme installs the published one.
        private readonly ?ImpersonationService $impersonation = null,
    ) {
    }

    public function isActive(): bool
    {
        return null !== $this->impersonation?->current();
    }

    public function getCustomerName(): string
    {
        return (string) $this->impersonation?->current()?->customerName;
    }

    public function getStopRoute(): string
    {
        return ImpersonationService::STOP_ROUTE;
    }

    public function getStopTokenId(): string
    {
        return ImpersonationService::STOP_CSRF_TOKEN_ID;
    }
}
