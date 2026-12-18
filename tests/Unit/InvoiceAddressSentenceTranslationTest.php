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
 * The sentence under the next button when a download is refused for the invoice address is in every catalogue of the
 * theme, and is translated outside English.
 */
final class InvoiceAddressSentenceTranslationTest extends TestCase
{
    private const string SENTENCE = 'Choose another invoice address to continue.';

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['en_US', 'fr_FR', 'de_DE', 'es_ES', 'it_IT'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testTheSentenceIsInTheCatalogue(string $locale): void
    {
        $catalog = Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.'.$locale.'.yaml');

        self::assertArrayHasKey(self::SENTENCE, $catalog);
        self::assertNotSame('', trim((string) $catalog[self::SENTENCE]));

        if ('en_US' !== $locale) {
            self::assertNotSame(self::SENTENCE, $catalog[self::SENTENCE], 'Left in English.');
        }
    }
}
