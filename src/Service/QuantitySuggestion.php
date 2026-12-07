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

use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Cart\Exception\CartQuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityAdjustment;
use Thelia\Domain\Catalog\Quantity\QuantityDecision;
use Thelia\Domain\Catalog\Quantity\QuantityJudge;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Model\Customer;
use Thelia\Model\ProductSaleElements;

final readonly class QuantitySuggestion
{
    public function __construct(
        private ?QuantityJudge $quantityJudge = null,
        private ?SecurityContext $securityContext = null,
    ) {
    }

    public static function ofRefusal(\Throwable $refusal): ?float
    {
        if (!class_exists(CartQuantityRefusedException::class) || !$refusal instanceof CartQuantityRefusedException) {
            return null;
        }

        $decision = property_exists($refusal, 'decision') ? $refusal->decision : null;

        return $decision instanceof QuantityDecision ? self::suggestedBy($decision) : null;
    }

    /**
     * @return array{decision: QuantityDecision, refused: bool}|null
     */
    public function judge(float $lineQuantity, ProductSaleElements $saleElement): ?array
    {
        if (null === $this->quantityJudge) {
            return null;
        }

        $customer = $this->securityContext?->getCustomerUser();

        try {
            return ['decision' => $this->quantityJudge->decide($lineQuantity, $saleElement, $customer instanceof Customer ? $customer : null), 'refused' => false];
        } catch (QuantityRefusedException $refusal) {
            return ['decision' => $refusal->decision, 'refused' => true];
        } catch (\Throwable) {
            return null;
        }
    }

    public static function suggestedBy(QuantityDecision $decision): ?float
    {
        $suggested = property_exists($decision, 'suggested') ? $decision->suggested : null;

        if (null === $suggested && QuantityAdjustment::AboveMaximum === $decision->adjustment) {
            $suggested = $decision->quantity;
        }

        return null === $suggested || $suggested <= 0.0 ? null : $suggested;
    }

    public static function raisedBy(QuantityDecision $decision): ?string
    {
        if (!property_exists($decision, 'roundedUp') || !$decision->roundedUp || !$decision->isAdjusted()) {
            return null;
        }

        $message = $decision->message();

        return '' === $message ? null : $message;
    }
}
