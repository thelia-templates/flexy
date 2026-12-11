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

use FlexyBundle\Service\SitemapGenerator;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Model\Category;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Module;
use Thelia\Model\Product;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tools\URL;

/**
 * A shop with one domain per language (`one_domain_foreach_lang`): the address of a language
 * version is on the domain of that language, in the sitemap as in the page. Every <loc>, and
 * every xhtml:link naming a language version, carries the domain of its own language, not the
 * one of the request that happens to generate the file.
 */
final class SitemapDomainPerLanguageTest extends IntegrationTestCase
{
    private const ENGLISH_DOMAIN = 'https://en.shop.example';
    private const FRENCH_DOMAIN = 'https://fr.shop.example';

    private FixtureFactory $factory;

    private Category $category;

    private Product $product;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__.'/../Support/SitemapModuleStub.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new FixtureFactory($this->getPropelConnection());

        // The languages the sitemap lists are the active and visible ones.
        $english = $this->language('en_US', default: true, url: self::ENGLISH_DOMAIN);
        $french = $this->language('fr_FR', default: false, url: self::FRENCH_DOMAIN);
        foreach (LangQuery::create()->find($this->getPropelConnection()) as $other) {
            if (!\in_array($other->getId(), [$english->getId(), $french->getId()], true)) {
                $other->setActive(0)->setByDefault(0)->save($this->getPropelConnection());
            }
        }
        Lang::resetDefaultLanguageCache();
        Lang::resetActiveLangsCache();

        $module = (new Module())
            ->setCode('Sitemap')
            ->setFullNamespace('Sitemap\\Sitemap')
            ->setVersion('1.0.0')
            ->setType(BaseModule::CLASSIC_MODULE_TYPE)
            ->setCategory('classic')
            ->setActivate(BaseModule::IS_ACTIVATED);
        $module->save($this->getPropelConnection());

        $this->category = $this->factory->category();
        $this->category->setLocale('en_US')->setTitle('Sitemap domain chairs')->save($this->getPropelConnection());
        $this->category->setLocale('fr_FR')->setTitle('Sitemap domain chaises')->save($this->getPropelConnection());
        $this->category->setRewrittenUrl('en_US', 'sitemap-domain-chairs.html');
        $this->category->setRewrittenUrl('fr_FR', 'sitemap-domain-chaises.html');

        $this->product = $this->factory->product($this->category, $this->factory->taxRule(), $this->factory->currency(), ['basePrice' => 10.0, 'baseQuantity' => 5]);
        $this->product->setLocale('en_US')->setTitle('Sitemap domain chair')->save($this->getPropelConnection());
        $this->product->setLocale('fr_FR')->setTitle('Sitemap domain chaise')->save($this->getPropelConnection());
        $this->product->setRewrittenUrl('en_US', 'sitemap-domain-chair.html');
        $this->product->setRewrittenUrl('fr_FR', 'sitemap-domain-chaise.html');
    }

    public function testEveryLanguageOfAProductIsListedOnItsOwnDomain(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '1');

        $entry = $this->entryEndingWith($this->generate('products'), 'sitemap-domain-chaise.html');

        self::assertSame(self::FRENCH_DOMAIN.'/sitemap-domain-chaise.html', $entry['loc']);
        self::assertSame(
            [
                'en' => self::ENGLISH_DOMAIN.'/sitemap-domain-chair.html',
                'fr' => self::FRENCH_DOMAIN.'/sitemap-domain-chaise.html',
                'x-default' => self::ENGLISH_DOMAIN.'/sitemap-domain-chair.html',
            ],
            $entry['alternates'],
        );

        $entry = $this->entryEndingWith($this->generate('products'), 'sitemap-domain-chair.html');

        self::assertSame(self::ENGLISH_DOMAIN.'/sitemap-domain-chair.html', $entry['loc']);
    }

    public function testEveryLanguageOfACategoryIsListedOnItsOwnDomain(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '1');

        $entry = $this->entryEndingWith($this->generate('categories'), 'sitemap-domain-chaises.html');

        self::assertSame(self::FRENCH_DOMAIN.'/sitemap-domain-chaises.html', $entry['loc']);
        self::assertSame(
            [
                'en' => self::ENGLISH_DOMAIN.'/sitemap-domain-chairs.html',
                'fr' => self::FRENCH_DOMAIN.'/sitemap-domain-chaises.html',
                'x-default' => self::ENGLISH_DOMAIN.'/sitemap-domain-chairs.html',
            ],
            $entry['alternates'],
        );
    }

    /**
     * The rewritten addresses are memoized per view, id and language, and a memoized address
     * keeps the domain it was built on: generating a second time must not move any of them.
     */
    public function testGeneratingTwiceKeepsTheDomainOfEachLanguage(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '1');

        $first = $this->generate('products');

        self::assertSame($first, $this->generate('products'));
        self::assertSame(self::FRENCH_DOMAIN.'/sitemap-domain-chaise.html', $this->entryEndingWith($first, 'sitemap-domain-chaise.html')['loc']);
    }

    public function testWithOneDomainForAllLanguagesEveryAddressKeepsTheDomainOfTheRequest(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '0');

        $requestDomain = URL::getInstance()->getBaseUrl();
        $entry = $this->entryEndingWith($this->generate('products'), 'sitemap-domain-chaise.html');

        self::assertSame($requestDomain.'/sitemap-domain-chaise.html', $entry['loc']);
        self::assertSame(
            [
                'en' => $requestDomain.'/sitemap-domain-chair.html',
                'fr' => $requestDomain.'/sitemap-domain-chaise.html',
                'x-default' => $requestDomain.'/sitemap-domain-chair.html',
            ],
            $entry['alternates'],
        );
    }

    public function testALanguageWithoutDomainKeepsTheDomainOfTheRequest(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '1');
        $this->language('fr_FR', default: false, url: '');

        $requestDomain = URL::getInstance()->getBaseUrl();
        $entry = $this->entryEndingWith($this->generate('products'), 'sitemap-domain-chaise.html');

        self::assertSame($requestDomain.'/sitemap-domain-chaise.html', $entry['loc']);
        self::assertSame(self::ENGLISH_DOMAIN.'/sitemap-domain-chair.html', $entry['alternates']['en']);
    }

    private function language(string $locale, bool $default, string $url): Lang
    {
        $lang = LangQuery::create()->findOneByLocale($locale, $this->getPropelConnection());
        self::assertInstanceOf(Lang::class, $lang, 'The test database must carry the '.$locale.' language.');

        $lang->setActive(1)->setVisible(1)->setByDefault($default ? 1 : 0)->setUrl($url)->save($this->getPropelConnection());

        return $lang;
    }

    /**
     * @return array{loc: string, alternates: array<string, string>} the entry whose address ends with $path,
     *                                                               its alternates by hreflang, sorted
     */
    private function entryEndingWith(string $xml, string $path): array
    {
        $document = simplexml_load_string($xml);
        self::assertNotFalse($document, 'The sitemap must be a well-formed document.');

        foreach ($document->url as $url) {
            $loc = (string) $url->loc;

            if (!str_ends_with($loc, '/'.$path)) {
                continue;
            }

            $alternates = [];
            foreach ($url->children('http://www.w3.org/1999/xhtml')->link as $link) {
                $alternates[(string) $link->attributes()->hreflang] = (string) $link->attributes()->href;
            }

            ksort($alternates);

            return ['loc' => $loc, 'alternates' => $alternates];
        }

        self::fail('No entry ends with /'.$path.' in: '.$xml);
    }

    private function generate(string $section): string
    {
        $container = static::getContainer();
        $container->get('thelia.url.manager');

        $template = $container->get(TemplateHelperInterface::class)->getActiveFrontTemplate();
        $parser = $container->get(ParserResolver::class)->getParser($template->getAbsolutePath(), null);
        $parser->setTemplateDefinition($template, true);

        return (string) $container->get(SitemapGenerator::class)->generate($parser, $section, true)->get();
    }
}
