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

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Test\IntegrationTestCase;

/**
 * The toolkit and the showcase have no signed-in customer, whose quotes the API answers for alone: the story of
 * the counter-proposal gives its own lines, and draws them without asking the API.
 */
final class QuoteCounterOfferStoryTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $requestStack = static::getContainer()->get('request_stack');
        while (null !== $requestStack->pop()) {
        }

        $request = Request::create('https://localhost/toolkit');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        static::getContainer()->get('twig')->addGlobal('lang_code', 'en');
    }

    public function testTheStoryDrawsItsLinesWithoutASignedInCustomer(): void
    {
        $story = (string) file_get_contents(\dirname(__DIR__, 2).'/components/Organisms/QuoteCounterOffer/toolkit.html.twig');
        $page = new Crawler(static::getContainer()->get('twig')->createTemplate($story)->render());

        $lines = $page->filter('[data-testid="quote-counter-offer-line"]');

        self::assertCount(3, $lines);
        self::assertSame(['1', '2', '3'], $lines->each(static fn (Crawler $line): string => (string) $line->attr('data-line-id')));
        self::assertStringContainsString('VIS-M6-20', $lines->first()->text());
        self::assertStringContainsString('€0.35', $lines->first()->text());
        self::assertCount(1, $page->filter('#counter-quantity-3'));
    }
}
