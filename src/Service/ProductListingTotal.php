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

use Symfony\Contracts\Service\ResetInterface;

/**
 * The number of products the product listing of the page found. A page renders its listing
 * before the heading that shows this number, so the heading reads it here instead of counting
 * the category or the brand a second time. Deliberately not readonly: the number is set once the
 * listing is built, and ResetInterface clears it between requests under a worker runtime.
 */
final class ProductListingTotal implements ResetInterface
{
    private ?int $total = null;

    public function remember(int $total): void
    {
        $this->total = $total;
    }

    /**
     * Null when no listing was rendered before the call.
     */
    public function read(): ?int
    {
        return $this->total;
    }

    public function reset(): void
    {
        $this->total = null;
    }
}
