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

namespace FlexyBundle\Components\Layouts\ShopReassurance;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\Lang;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;

/**
 * What the shop has set up, told under a product: how it delivers, how it is paid and how long a
 * return may be asked for. A theme states nothing the shop did not set: what is not known is left out.
 */
#[AsTwigComponent]
class Base
{
    /** The payment module of an order with nothing to pay, and the delivery module of a download. */
    private const NOT_A_CHOICE_OF_THE_SHOPPER = ['FreeOrder', 'VirtualProductDelivery'];

    /** A downloaded product is neither shipped nor returned. */
    public bool $virtual = false;

    public function __construct(
        private readonly ReturnEligibilityChecker $returnEligibility,
        private readonly LangService $langService,
    ) {
    }

    /**
     * @return list<string>
     */
    public function getDeliveryMethods(): array
    {
        return $this->virtual ? [] : $this->titlesOfActiveModules(BaseModule::DELIVERY_MODULE_TYPE);
    }

    /**
     * @return list<string>
     */
    public function getPaymentMethods(): array
    {
        return $this->titlesOfActiveModules(BaseModule::PAYMENT_MODULE_TYPE);
    }

    /**
     * Null when the shop takes no return of this product.
     */
    public function getReturnWindowDays(): ?int
    {
        if ($this->virtual || !$this->returnEligibility->isFeatureEnabled()) {
            return null;
        }

        $days = $this->returnEligibility->windowDays();

        return $days > 0 ? $days : null;
    }

    /**
     * @return list<string>
     */
    private function titlesOfActiveModules(int $type): array
    {
        $modules = ModuleQuery::create()
            ->filterByType($type)
            ->filterByActivate(BaseModule::IS_ACTIVATED)
            ->filterByCode(self::NOT_A_CHOICE_OF_THE_SHOPPER, Criteria::NOT_IN)
            ->orderByPosition()
            ->find();

        return array_values(array_map($this->titleOf(...), iterator_to_array($modules)));
    }

    private function titleOf(Module $module): string
    {
        return $module->setLocale((string) $this->langService->getLocale())->getTitle()
            ?: $module->setLocale(Lang::getDefaultLanguage()->getLocale())->getTitle()
            ?: (string) $module->getCode();
    }
}
