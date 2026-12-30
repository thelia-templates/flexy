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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The sitemap is built once and kept in the cache. `?flush=1` builds it again for an administrator signed in to the
 * back office; a visitor who adds the parameter reads the cached file, like everyone else.
 */
final class SitemapFlushTest extends WebIntegrationTestCase
{
    private const string CACHE_KEY = 'sitemap_content';

    private const string CACHED = '<urlset><!-- the cached file --></urlset>';

    private ?AdminSessionInjector $administrator = null;

    protected function setUp(): void
    {
        parent::setUp();

        $cache = $this->getService('thelia.cache');
        $cache->save($cache->getItem(self::CACHE_KEY)->set(self::CACHED)->expiresAfter(600));
    }

    protected function tearDown(): void
    {
        $this->getService('thelia.cache')->deleteItem(self::CACHE_KEY);

        if (null !== $this->administrator) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->administrator);
            $this->administrator->clear();
        }

        parent::tearDown();
    }

    public function testAVisitorReadsTheCachedSitemapWhateverTheParameter(): void
    {
        self::assertSame(self::CACHED, $this->sitemap('/sitemap-content.xml'));
        self::assertSame(self::CACHED, $this->sitemap('/sitemap-content.xml?flush=1'));
        self::assertSame(self::CACHED, $this->getService('thelia.cache')->getItem(self::CACHE_KEY)->get());
    }

    public function testAnAdministratorBuildsItAgain(): void
    {
        $this->administrator = new AdminSessionInjector();
        $this->administrator->setAdmin((new FixtureFactory($this->getPropelConnection()))->admin());
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->administrator);

        self::assertSame(self::CACHED, $this->sitemap('/sitemap-content.xml'), 'Only the parameter builds the file again.');

        $rebuilt = $this->sitemap('/sitemap-content.xml?flush=1');
        self::assertNotSame(self::CACHED, $rebuilt);
        self::assertStringContainsString('<urlset', $rebuilt);
        self::assertSame($rebuilt, $this->getService('thelia.cache')->getItem(self::CACHE_KEY)->get());
    }

    private function sitemap(string $url): string
    {
        $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return (string) $this->client->getResponse()->getContent();
    }
}
