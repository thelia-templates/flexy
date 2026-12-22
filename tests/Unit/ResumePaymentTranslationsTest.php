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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The page a payment reminder opens is reached from an e-mail, in the language of the customer: every catalog of the
 * theme carries its sentences.
 */
final class ResumePaymentTranslationsTest extends TestCase
{
    private const array SENTENCES_OF_THE_CONTROLLER = [
        'Too many attempts. Please try again later.',
        'This is not the email address the order was placed with.',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function catalogs(): iterable
    {
        foreach (glob(\dirname(__DIR__, 2).'/translations/messages.*.yaml') ?: [] as $catalog) {
            yield basename($catalog) => [$catalog];
        }
    }

    #[DataProvider('catalogs')]
    public function testTheCatalogCarriesEverySentenceOfThePage(string $catalog): void
    {
        $template = (string) file_get_contents(\dirname(__DIR__, 2).'/checkout-resume-payment.html.twig');
        preg_match_all("/'([^']+)'\|trans/", $template, $matches);
        self::assertContains('Keep my current cart', $matches[1]);
        $translations = Yaml::parseFile($catalog);

        foreach ([...$matches[1], ...self::SENTENCES_OF_THE_CONTROLLER] as $sentence) {
            self::assertArrayHasKey($sentence, $translations);

            if (!str_contains($catalog, 'en_US')) {
                self::assertNotSame($sentence, $translations[$sentence], 'Left in English.');
            }
        }
    }
}
