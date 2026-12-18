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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * "Information" has no plural in English: the sign-up step and the checkout steps read "Your information".
 */
final class EnglishInformationWordingTest extends TestCase
{
    public function testNoEnglishSentenceSaysInformations(): void
    {
        $catalog = Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.en_US.yaml');

        $wrong = array_filter($catalog, static fn (mixed $value): bool => \is_string($value) && 1 === preg_match('/\binformations\b/i', $value));

        self::assertSame([], $wrong);
    }

    public function testTheStepTitleReadsYourInformation(): void
    {
        $catalog = Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.en_US.yaml');

        self::assertSame('Your information', $catalog['Your informations']);
        self::assertSame('Your information', $catalog['your informations']);
    }
}
