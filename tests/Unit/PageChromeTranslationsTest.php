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
 * These messages were only translated because the back office catalogue, loaded in the same
 * `messages` domain, happened to hold them: Flexy's own catalogues must carry them.
 */
final class PageChromeTranslationsTest extends TestCase
{
    private const array SENTENCES = [
        'Language',
        'Previous page',
        'Next page',
        'Reset password',
    ];

    private const array SENTENCES_MISSING_IN_ENGLISH_ONLY = [
        'This link cannot be used any more. Links expire shortly after they are sent, and can only be used once.',
        'Ask for a new one and follow the link in the e-mail you receive.',
        'Ask for a new link',
        'Choose the password you will use from now on.',
        'Confirm your new password',
        'Your new password',
        'Your new password again',
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sentences(): iterable
    {
        foreach (['en_US', 'fr_FR', 'de_DE', 'es_ES', 'it_IT'] as $locale) {
            foreach (self::SENTENCES as $sentence) {
                yield $locale.' '.$sentence => [$locale, $sentence];
            }
        }

        foreach (self::SENTENCES_MISSING_IN_ENGLISH_ONLY as $sentence) {
            yield 'en_US '.$sentence => ['en_US', $sentence];
        }
    }

    #[DataProvider('sentences')]
    public function testEverySentenceIsTranslated(string $locale, string $sentence): void
    {
        $catalog = Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.'.$locale.'.yaml');

        self::assertArrayHasKey($sentence, $catalog);
        self::assertNotSame('', trim((string) $catalog[$sentence]));

        if ('en_US' !== $locale) {
            self::assertNotSame($sentence, $catalog[$sentence], 'Left in English.');
        }
    }
}
