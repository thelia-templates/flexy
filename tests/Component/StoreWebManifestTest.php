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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\ConfigQuery;
use Thelia\Tools\URL;

/**
 * The web app manifest announces the icon saved in the store information when it is a PNG, and
 * is the one of the theme otherwise.
 */
final class StoreWebManifestTest extends KernelTestCase
{
    private const string FAVICON = 'flexy-test-manifest-favicon.png';

    private const string ICO_FAVICON = 'flexy-test-manifest-favicon.ico';

    private const string JPEG_FAVICON = 'flexy-test-manifest-favicon.jpg';

    private const string STORE_NAME = 'Flexy Test Store';

    protected function setUp(): void
    {
        parent::setUp();

        self::bootKernel();

        self::getContainer()->get(URL::class);
    }

    protected function tearDown(): void
    {
        foreach ([self::FAVICON, self::ICO_FAVICON, self::JPEG_FAVICON] as $file) {
            @unlink($this->storeDirectory().\DIRECTORY_SEPARATOR.$file);
        }

        // The processed copies are kept under the name of their source: a later run must not read them.
        array_map(unlink(...), glob(THELIA_WEB_DIR.'cache'.\DIRECTORY_SEPARATOR.'images'.\DIRECTORY_SEPARATOR.'store'.\DIRECTORY_SEPARATOR.'*flexy-test*') ?: []);

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAPngFaviconIsAnnouncedAt192And512Pixels(): void
    {
        $this->saveFavicon(self::FAVICON);

        $response = $this->request();
        $manifest = $this->decode($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('application/manifest+json', (string) $response->headers->get('Content-Type'));
        self::assertSame(['192x192', '512x512'], array_column($manifest['icons'], 'sizes'));
        self::assertSame(['image/png', 'image/png'], array_column($manifest['icons'], 'type'));

        foreach ($manifest['icons'] as $icon) {
            self::assertStringContainsString(self::FAVICON, $icon['src']);
            self::assertStringStartsWith('http', $icon['src'], 'absolute, whatever the URL of the manifest');
            [$width] = explode('x', $icon['sizes']);
            self::assertSame([(int) $width, (int) $width], \array_slice(getimagesize(THELIA_WEB_DIR.ltrim((string) parse_url($icon['src'], \PHP_URL_PATH), '/')), 0, 2));
        }
    }

    public function testTheManifestOfTheStoreKeepsTheRestOfTheManifestOfTheTheme(): void
    {
        $this->saveFavicon(self::FAVICON);

        $manifest = $this->decode($this->request());
        $theme = $this->themeManifest();

        self::assertSame(self::STORE_NAME, $manifest['name']);
        self::assertSame(self::STORE_NAME, $manifest['short_name']);

        foreach (['theme_color', 'background_color', 'display'] as $key) {
            self::assertSame($theme[$key], $manifest[$key], $key);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function faviconsThatAreNotPng(): iterable
    {
        yield 'ico' => [self::ICO_FAVICON];
        yield 'jpeg' => [self::JPEG_FAVICON];
    }

    #[DataProvider('faviconsThatAreNotPng')]
    public function testAFaviconThatIsNotAPngSendsToTheManifestOfTheTheme(string $favicon): void
    {
        $this->saveFavicon($favicon);

        $this->assertRedirectsToTheThemeManifest($this->request());
    }

    public function testWithoutAFaviconTheManifestRouteSendsToTheManifestOfTheTheme(): void
    {
        $this->saveFavicon(null);

        $this->assertRedirectsToTheThemeManifest($this->request());
    }

    private function assertRedirectsToTheThemeManifest(Response $response): void
    {
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertMatchesRegularExpression('#/favicons/site(-[A-Za-z0-9_-]+)?\.webmanifest$#', (string) $response->headers->get('Location'));
    }

    private function request(): Response
    {
        $request = Request::create('/site.webmanifest');
        $request->setSession(new Session(new MockArraySessionStorage()));

        return self::$kernel->handle($request);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function themeManifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../assets/favicons/site.webmanifest'), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function saveFavicon(?string $favicon): void
    {
        $directory = $this->storeDirectory();
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $configs = ConfigQuery::findAllAsMap();
        unset($configs['favicon_file']);
        $configs['store_name'] = self::STORE_NAME;

        if (null !== $favicon) {
            if (str_ends_with($favicon, '.ico')) {
                // A 1x1 icon: the image processing cannot read the format, as for any real .ico.
                file_put_contents($directory.\DIRECTORY_SEPARATOR.$favicon, pack('vvv', 0, 1, 1).pack('CCCCvvVV', 1, 1, 0, 0, 1, 32, 48, 22).pack('VVVvvVVVVVV', 40, 1, 2, 1, 32, 0, 4, 0, 0, 0, 0).pack('V', 0xFF0000FF).pack('V', 0));
            } elseif (str_ends_with($favicon, '.jpg')) {
                imagejpeg(imagecreatetruecolor(600, 600), $directory.\DIRECTORY_SEPARATOR.$favicon);
            } else {
                imagepng(imagecreatetruecolor(600, 600), $directory.\DIRECTORY_SEPARATOR.$favicon);
            }

            $configs['favicon_file'] = $favicon;
        }

        // Read through a cache the kernel warms from the database: the database is left as it was.
        ConfigQuery::initCache($configs);
    }

    private function storeDirectory(): string
    {
        $library = ConfigQuery::read('images_library_path');

        return (\is_string($library) && '' !== $library ? THELIA_ROOT.$library : THELIA_LOCAL_DIR.'media'.\DIRECTORY_SEPARATOR.'images').\DIRECTORY_SEPARATOR.'store';
    }
}
