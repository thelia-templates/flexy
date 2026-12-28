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
 * With an ordinary space, a line may break right before the sign and start with it.
 */
final class FrenchPunctuationTest extends TestCase
{
    public function testNoFrenchTextLetsALineStartWithItsPunctuation(): void
    {
        $catalog = Yaml::parseFile(\dirname(__DIR__, 2).'/translations/messages.fr_FR.yaml');

        self::assertSame([], preg_grep('/[^\s=>{|(] [:;?!»](?:[\s<"\'.,)&]|$)|« |\d %(?!\w)/u', $catalog));
    }
}
