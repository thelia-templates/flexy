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

/**
 * What the payment step says of the payment on account, from what the core's payment modules
 * answer (`onAccount` on a module: its status and the delay of the buyer's trade terms).
 *
 * The answers carry no amount and no limit, and neither does anything drawn from them: a buyer
 * told by how much an order exceeds their credit could work out the limit. A buyer with no right
 * to pay on account has no `onAccount` at all and is told nothing.
 *
 * Stateless: nothing here reads the session or the database. Read off the module as an array, as the payment step reads every module, so that the theme
 * keeps working on a core that predates the credit account.
 */
final class OnAccountOffer
{
    /** The statuses that take the payment on account away from a buyer who is entitled to it. */
    private const array REFUSING_STATUSES = ['blocked', 'over_limit'];

    private const string FROM_THE_INVOICE_DATE = 'invoice_date';

    private const string END_OF_MONTH = 'end_of_month';

    /**
     * Whether the payment on account is withheld from this buyer for this order (a blocked
     * account, an order over what is left of the limit), as opposed to never being theirs.
     *
     * @param array<string, mixed> $module
     */
    public static function isRefused(array $module): bool
    {
        return \in_array($module['onAccount']['status'] ?? null, self::REFUSING_STATUSES, true);
    }

    /**
     * @param iterable<array<string, mixed>> $modules
     */
    public static function anyIsRefused(iterable $modules): bool
    {
        foreach ($modules as $module) {
            if (self::isRefused($module)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The delay to pay within, when the module is offered on account: how many days, counted
     * from what. Null for any other module, and when the terms name no delay.
     *
     * @param array<string, mixed> $module
     *
     * @return array{days: int, start: string}|null
     */
    public static function delayOf(array $module): ?array
    {
        $onAccount = $module['onAccount'] ?? null;

        if (!\is_array($onAccount) || 'available' !== ($onAccount['status'] ?? null) || null === ($onAccount['paymentDelayDays'] ?? null)) {
            return null;
        }

        $start = self::END_OF_MONTH === ($onAccount['paymentDelayStart'] ?? null) ? self::END_OF_MONTH : self::FROM_THE_INVOICE_DATE;

        return ['days' => (int) $onAccount['paymentDelayDays'], 'start' => $start];
    }
}
