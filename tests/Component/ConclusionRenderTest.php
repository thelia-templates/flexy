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
use Thelia\Model\Content;
use Thelia\Model\Folder;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The conclusion of a content or a folder is HTML written in the back office editor: it is printed as such, and an
 * editor that stored an empty paragraph leaves no block at all, like on the category and brand pages.
 *
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class ConclusionRenderTest extends WebIntegrationTestCase
{
    public function testAFormattedConclusionOfAContentIsPrintedAsHtml(): void
    {
        $this->content('flexy-conclusion-filled.html', '<p>See the <strong>terms</strong></p>');

        $conclusion = $this->page('/flexy-conclusion-filled.html')->filter('article small');

        self::assertCount(1, $conclusion);
        self::assertCount(1, $conclusion->filter('p strong'));
        self::assertSame('See the terms', $conclusion->text());
    }

    public function testAnEmptyConclusionOfAContentPrintsNoBlock(): void
    {
        $this->content('flexy-conclusion-empty.html', '<p></p>');

        self::assertCount(0, $this->page('/flexy-conclusion-empty.html')->filter('article small'));
    }

    public function testAConclusionMadeOfAnImageOnlyIsPrinted(): void
    {
        $this->content('flexy-conclusion-image.html', '<p><img src="/signature.png" alt=""></p>');

        $conclusion = $this->page('/flexy-conclusion-image.html')->filter('article small');

        self::assertCount(1, $conclusion);
        self::assertCount(1, $conclusion->filter('img'));
    }

    public function testAFormattedConclusionOfAFolderIsPrintedAsHtml(): void
    {
        $this->folder('flexy-conclusion-folder-filled', '<p>See the <strong>terms</strong></p>');

        $conclusion = $this->page('/flexy-conclusion-folder-filled')->filter('article small');

        self::assertCount(1, $conclusion);
        self::assertCount(1, $conclusion->filter('p strong'));
        self::assertSame('See the terms', $conclusion->text());
    }

    public function testAnEmptyConclusionOfAFolderPrintsNoBlock(): void
    {
        $this->folder('flexy-conclusion-folder-empty', '<p></p>');

        self::assertCount(0, $this->page('/flexy-conclusion-folder-empty')->filter('article small'));
    }

    private function page(string $url): Crawler
    {
        $crawler = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url);

        return $crawler;
    }

    /**
     * Built on the connection, not through the base class helper: that one pushes a synthetic request that becomes
     * the main one, and the page then renders without a session.
     */
    private function content(string $url, string $conclusion): Content
    {
        $fixtures = new FixtureFactory($this->getPropelConnection());
        $content = $fixtures->content($fixtures->folder(0, ['visible' => 1]), ['visible' => 1, 'title' => 'Conclusion content']);
        $content->setLocale('en_US')->setPostscriptum($conclusion)->save($this->getPropelConnection());
        $content->setRewrittenUrl('en_US', $url);

        return $content;
    }

    private function folder(string $url, string $conclusion): Folder
    {
        $fixtures = new FixtureFactory($this->getPropelConnection());
        $folder = $fixtures->folder(0, ['visible' => 1, 'title' => 'Conclusion folder']);
        $folder->setLocale('en_US')->setDescription('<p>Folder body</p>')->setPostscriptum($conclusion)->save($this->getPropelConnection());
        $folder->setRewrittenUrl('en_US', $url);

        return $folder;
    }
}
