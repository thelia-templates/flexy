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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\ConfigQuery;
use Thelia\Tools\URL;
use Twig\Environment;

/**
 * The logo and the favicon saved in the store information are the ones the storefront shows;
 * without them, the theme keeps its own mark and its own icons.
 */
final class StoreMediaRenderTest extends KernelTestCase
{
    private const string LOGO = 'flexy-test-logo.png';

    private const string FAVICON = 'flexy-test-favicon.png';

    private const string ICO_FAVICON = 'flexy-test-favicon.ico';

    private const string JPEG_FAVICON = 'flexy-test-favicon.jpg';

    protected function setUp(): void
    {
        parent::setUp();

        self::bootKernel();

        // A page request makes the URL service; the cache url of the images is built from it.
        self::getContainer()->get(URL::class);
    }

    protected function tearDown(): void
    {
        foreach ([self::LOGO, self::FAVICON, self::ICO_FAVICON, self::JPEG_FAVICON] as $file) {
            @unlink($this->storeDirectory().\DIRECTORY_SEPARATOR.$file);
        }

        // The processed copies are kept under the name of their source: a later run must not read them.
        array_map(unlink(...), glob(THELIA_WEB_DIR.'cache'.\DIRECTORY_SEPARATOR.'images'.\DIRECTORY_SEPARATOR.'store'.\DIRECTORY_SEPARATOR.'*flexy-test*') ?: []);

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheHeaderShowsTheLogoOfTheStore(): void
    {
        $this->saveStoreMedia(logo: self::LOGO);

        $header = $this->render('Layouts:Header:Base');

        self::assertStringContainsString(self::LOGO, (string) $header->filter('.Header-logo img')->first()->attr('src'));
        self::assertCount(0, $header->filter('.Header-logo svg'));
    }

    public function testTheCheckoutHeaderShowsTheLogoOfTheStore(): void
    {
        $this->saveStoreMedia(logo: self::LOGO);

        $header = $this->render('Layouts:Header:Checkout');

        self::assertStringContainsString(self::LOGO, (string) $header->filter('.HeaderCheckout-logo img')->attr('src'));
        self::assertCount(0, $header->filter('.HeaderCheckout-logo svg'));
    }

    public function testWithoutALogoTheHeadersKeepTheMarkOfTheTheme(): void
    {
        $this->saveStoreMedia();

        foreach ([['Layouts:Header:Base', '.Header-logo'], ['Layouts:Header:Checkout', '.HeaderCheckout-logo']] as [$component, $link]) {
            $header = $this->render($component);

            self::assertCount(0, $header->filter($link.' img'), $component);
            self::assertGreaterThan(0, \count($header->filter($link.' svg')), $component);
        }
    }

    public function testTheTabShowsTheFaviconOfTheStore(): void
    {
        $this->saveStoreMedia(favicon: self::FAVICON);

        $icons = $this->favicons();

        self::assertCount(1, $icons->filter('link[rel="icon"]'));
        self::assertStringContainsString(self::FAVICON, (string) $icons->filter('link[rel="icon"]')->attr('href'));
        self::assertSame('image/png', $icons->filter('link[rel="icon"]')->attr('type'));
        self::assertStringContainsString(self::FAVICON, (string) $icons->filter('link[rel="shortcut icon"]')->attr('href'));
    }

    public function testWithoutAFaviconTheTabKeepsTheIconsOfTheTheme(): void
    {
        $this->saveStoreMedia();

        $icons = $this->favicons();

        self::assertCount(2, $icons->filter('link[rel="icon"]'));
        self::assertStringContainsString('favicon-96x96', (string) $icons->filter('link[rel="icon"]')->first()->attr('href'));
        self::assertStringContainsString('favicon', (string) $icons->filter('link[rel="shortcut icon"]')->attr('href'));
        self::assertStringNotContainsString('flexy-test', $icons->html());
    }

    public function testTheTouchIconIsTheFaviconOfTheStoreAt180Pixels(): void
    {
        $this->saveStoreMedia(favicon: self::FAVICON);

        $touch = $this->favicons()->filter('link[rel="apple-touch-icon"]');

        self::assertCount(1, $touch);
        self::assertSame('180x180', $touch->attr('sizes'));
        self::assertStringContainsString(self::FAVICON, (string) $touch->attr('href'));
        self::assertStringNotContainsString('apple-touch-icon.png', (string) $touch->attr('href'));
        self::assertSame([180, 180], \array_slice(getimagesize($this->publishedFile((string) $touch->attr('href'))), 0, 2));
    }

    public function testTheManifestIsTheOneOfTheStoreWhenItHasAPngFavicon(): void
    {
        $this->saveStoreMedia(favicon: self::FAVICON);

        $manifest = $this->favicons()->filter('link[rel="manifest"]');

        self::assertCount(1, $manifest);
        self::assertStringEndsWith('/site.webmanifest', (string) $manifest->attr('href'));
        self::assertStringNotContainsString('/assets/', (string) $manifest->attr('href'));
    }

    /** An .ico cannot be resized, a JPEG can but is not the PNG the manifest declares: neither is used. */
    #[DataProvider('faviconsThatAreNotPng')]
    public function testAFaviconThatIsNotAPngLeavesTheTouchIconAndTheManifestToTheTheme(string $favicon): void
    {
        $this->saveStoreMedia(favicon: $favicon);

        $icons = $this->favicons();

        self::assertMatchesRegularExpression('#favicons/apple-touch-icon(-[A-Za-z0-9_-]+)?\.png$#', (string) $icons->filter('link[rel="apple-touch-icon"]')->attr('href'));
        self::assertMatchesRegularExpression('#favicons/site(-[A-Za-z0-9_-]+)?\.webmanifest$#', (string) $icons->filter('link[rel="manifest"]')->attr('href'));
        self::assertStringNotContainsString('flexy-test', (string) $icons->filter('link[rel="apple-touch-icon"]')->attr('href').$icons->filter('link[rel="manifest"]')->attr('href'));
    }

    /** @return iterable<string, array{string}> */
    public static function faviconsThatAreNotPng(): iterable
    {
        yield 'ico' => [self::ICO_FAVICON];
        yield 'jpeg' => [self::JPEG_FAVICON];
    }

    public function testWithoutAFaviconTheTouchIconAndTheManifestStayThoseOfTheTheme(): void
    {
        $this->saveStoreMedia();

        $icons = $this->favicons();

        self::assertCount(1, $icons->filter('link[rel="apple-touch-icon"]'));
        self::assertSame('180x180', $icons->filter('link[rel="apple-touch-icon"]')->attr('sizes'));
        self::assertMatchesRegularExpression('#favicons/apple-touch-icon(-[A-Za-z0-9_-]+)?\.png$#', (string) $icons->filter('link[rel="apple-touch-icon"]')->attr('href'));
        self::assertCount(1, $icons->filter('link[rel="manifest"]'));
        self::assertMatchesRegularExpression('#favicons/site(-[A-Za-z0-9_-]+)?\.webmanifest$#', (string) $icons->filter('link[rel="manifest"]')->attr('href'));
    }

    private function saveStoreMedia(?string $logo = null, ?string $favicon = null): void
    {
        $directory = $this->storeDirectory();
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $configs = ConfigQuery::findAllAsMap();
        unset($configs['logo_file'], $configs['favicon_file']);

        foreach (['logo_file' => $logo, 'favicon_file' => $favicon] as $name => $file) {
            if (null === $file) {
                continue;
            }

            if (str_ends_with($file, '.ico')) {
                // A 1x1 icon: the image processing cannot read the format, as for any real .ico.
                file_put_contents($directory.\DIRECTORY_SEPARATOR.$file, pack('vvv', 0, 1, 1).pack('CCCCvvVV', 1, 1, 0, 0, 1, 32, 48, 22).pack('VVVvvVVVVVV', 40, 1, 2, 1, 32, 0, 4, 0, 0, 0, 0).pack('V', 0xFF0000FF).pack('V', 0));

                $configs[$name] = $file;

                continue;
            }

            // The favicon is large enough to be resized down to every size a page asks for.
            $side = 'favicon_file' === $name ? 600 : 64;
            $image = imagecreatetruecolor($side, $side);
            str_ends_with($file, '.jpg')
                ? imagejpeg($image, $directory.\DIRECTORY_SEPARATOR.$file)
                : imagepng($image, $directory.\DIRECTORY_SEPARATOR.$file);
            $configs[$name] = $file;
        }

        // The configuration is read through a cache the kernel warms from the database: the
        // files are named in that cache only, so the database is left as it was.
        ConfigQuery::initCache($configs);
    }

    private function storeDirectory(): string
    {
        $library = ConfigQuery::read('images_library_path');

        return (\is_string($library) && '' !== $library ? THELIA_ROOT.$library : THELIA_LOCAL_DIR.'media'.\DIRECTORY_SEPARATOR.'images').\DIRECTORY_SEPARATOR.'store';
    }

    private function render(string $component): Crawler
    {
        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        return new Crawler($renderer->createAndRender($component));
    }

    /** The file a cache URL of the image processing points to, under the public directory. */
    private function publishedFile(string $url): string
    {
        return THELIA_WEB_DIR.ltrim((string) parse_url($url, \PHP_URL_PATH), '/');
    }

    private function favicons(): Crawler
    {
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        return new Crawler('<div>'.$twig->load('@theme_flexy/base.html.twig')->renderBlock('favicons').'</div>');
    }
}
