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

namespace FlexyBundle\Tests\Component;

use Thelia\Test\WebIntegrationTestCase;

/**
 * A page outline starts at level 1 (RGAA 9.1, WCAG 1.3.1): the forgotten-password page and the not-found page
 * carry exactly one `h1`, which is their title. Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class LevelOneHeadingTest extends WebIntegrationTestCase
{
    public function testTheForgottenPasswordPageHasOneLevelOneHeading(): void
    {
        $crawler = $this->client->request('GET', '/password/forgotten');

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $crawler->filter('h1'));
        self::assertStringContainsString('Forgot your password', $crawler->filter('h1')->text());
    }

    public function testTheNotFoundPageHasOneLevelOneHeading(): void
    {
        $crawler = $this->client->request('GET', '/flexy-no-such-page-for-the-heading-test.html');

        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('h1'));
        self::assertStringContainsString('this page does not exist', $crawler->filter('h1')->text());
    }
}
