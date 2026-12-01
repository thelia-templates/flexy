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

namespace FlexyBundle\Tests\Unit;

use FlexyBundle\Service\OnAccountOffer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the payment step reads of a payment module on account: whether the core withholds it from
 * this buyer, and the delay of their terms when it is offered. A buyer with no right to it has
 * no `onAccount` and is told nothing.
 */
final class OnAccountOfferTest extends TestCase
{
    #[DataProvider('statuses')]
    public function testOnlyABlockedOrOverLimitAccountIsRefused(?string $status, bool $refused, bool $delayShown): void
    {
        $module = null === $status ? ['id' => 1] : ['id' => 1, 'onAccount' => ['status' => $status, 'paymentDelayDays' => 30, 'paymentDelayStart' => 'invoice_date']];

        self::assertSame($refused, OnAccountOffer::isRefused($module));
        self::assertSame($refused, OnAccountOffer::anyIsRefused([['id' => 2], $module]));
        self::assertSame($delayShown, null !== OnAccountOffer::delayOf($module));
    }

    /**
     * @return iterable<string, array{0: string|null, 1: bool, 2: bool}>
     */
    public static function statuses(): iterable
    {
        yield 'available' => ['available', false, true];
        yield 'blocked' => ['blocked', true, false];
        yield 'over the limit' => ['over_limit', true, false];
        yield 'not entitled' => ['not_entitled', false, false];
        yield 'a module that is not on account' => [null, false, false];
    }

    public function testTheDelayCountsFromTheInvoiceDateUnlessTheTermsSayEndOfMonth(): void
    {
        $of = static fn (?string $start): ?array => OnAccountOffer::delayOf(['onAccount' => ['status' => 'available', 'paymentDelayDays' => 45, 'paymentDelayStart' => $start]]);

        self::assertSame(['days' => 45, 'start' => 'invoice_date'], $of('invoice_date'));
        self::assertSame(['days' => 45, 'start' => 'end_of_month'], $of('end_of_month'));
        self::assertSame(['days' => 45, 'start' => 'invoice_date'], $of(null));
    }

    public function testTermsWithNoDelayRecallNothing(): void
    {
        self::assertNull(OnAccountOffer::delayOf(['onAccount' => ['status' => 'available', 'paymentDelayDays' => null, 'paymentDelayStart' => null]]));
    }
}
