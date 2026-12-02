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

use FlexyBundle\Service\ProductListingTotal;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ProductListingExtension extends AbstractExtension
{
    public function __construct(
        private readonly ProductListingTotal $productListingTotal,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            // {{ productListingTotal() }}: the products found by the listing rendered earlier in the page, null before it.
            new TwigFunction('productListingTotal', $this->productListingTotal->read(...)),
        ];
    }
}
