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

namespace FlexyBundle\Twig;

use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `acting_on_behalf()`: whether an administrator is using the shop on behalf of the signed-in
 * customer. The templates hide what the core refuses then (the password, the e-mail address and
 * the identity of the account, the export of the personal data), so that the representative does
 * not meet a refusal they were not told about. The core refuses them anyway.
 */
final class ImpersonationExtension extends AbstractExtension
{
    public function __construct(
        // Optional: the service exists only in a core that carries the impersonation, and the CI of the theme installs the published one.
        private readonly ?ImpersonationService $impersonation = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('acting_on_behalf', $this->isActingOnBehalf(...)),
        ];
    }

    public function isActingOnBehalf(): bool
    {
        return null !== $this->impersonation?->current();
    }
}
