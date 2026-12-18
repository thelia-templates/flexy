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

namespace FlexyBundle\Components\Organisms\SaleUnitSwitchNotice;

use FlexyBundle\Service\SaleUnitSwitchNotice;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Tells the visitor what the move of the cart to another sale unit changed in it: the lines removed,
 * the quantities brought down, the lines repriced and the codes dropped. Once: reading the notice
 * empties the flash bag the core wrote it to (SaleUnitSwitchNotice).
 */
#[AsTwigComponent]
final class Base
{
    /**
     * What to tell, given by the caller (a story); null reads it from the flash bag.
     *
     * @var array{removed: list<string>, reduced: list<array{product: string, from: string, to: string}>, repriced: list<string>, removedCoupons: list<string>}|null
     */
    public ?array $notice = null;

    private bool $read = false;

    /** @var array{removed: list<string>, reduced: list<array{product: string, from: string, to: string}>, repriced: list<string>, removedCoupons: list<string>}|null */
    private ?array $toldNotice = null;

    public function __construct(private readonly SaleUnitSwitchNotice $saleUnitSwitchNotice)
    {
    }

    /**
     * @return array{removed: list<string>, reduced: list<array{product: string, from: string, to: string}>, repriced: list<string>, removedCoupons: list<string>}|null
     */
    public function getNoticeToTell(): ?array
    {
        if (!$this->read) {
            $this->read = true;
            $this->toldNotice = $this->notice ?? $this->saleUnitSwitchNotice->consume();
        }

        return $this->toldNotice;
    }
}
