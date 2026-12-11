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

namespace Sitemap;

/*
 * The optional Sitemap module is not installed in the test checkout, and the sitemap lists
 * the languages of an element only when it is. This stands in for the two things the
 * generator reads from it: its constants and its settings, all left at their defaults.
 * It is declared only when the real module is not there.
 */
if (!class_exists(Sitemap::class)) {
    final class Sitemap
    {
        public const DEFAULT_FREQUENCY_UPDATE = 'weekly';
        public const DEFAULT_PRIORITY_CATEGORY_VALUE = '0.5';
        public const DEFAULT_PRIORITY_PRODUCT_VALUE = '0.5';

        public static function getConfigValue(string $key, mixed $default = null): mixed
        {
            return $default;
        }
    }
}
