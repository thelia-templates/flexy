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

namespace FlexyBundle\Controller;

use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Model\ConfigQuery;
use TwigEngine\Service\StoreMediaService;

/**
 * The web app manifest of the shop.
 *
 * With a PNG favicon saved in the store information, the manifest announces that image at the
 * two sizes a browser asks for, under the name of the shop. In any other case (no favicon, an
 * .ico, an .svg) the page links the manifest of the theme and this route sends to it: its icon
 * paths are relative to the compiled file, so it cannot be served from here.
 */
final readonly class WebManifestController
{
    private const array ICON_SIZES = [192, 512];

    public function __construct(private StoreMediaService $storeMedia, private Packages $assets)
    {
    }

    #[Route('/site.webmanifest', name: 'front_web_manifest', methods: ['GET'])]
    public function __invoke(): Response
    {
        $icons = $this->storeIcons();
        if ([] === $icons) {
            return new RedirectResponse($this->assets->getUrl('favicons/site.webmanifest'));
        }

        $manifest = json_decode((string) file_get_contents(__DIR__.'/../../assets/favicons/site.webmanifest'), true, 512, \JSON_THROW_ON_ERROR);
        $manifest['icons'] = $icons;

        $name = trim((string) ConfigQuery::read('store_name'));
        if ('' !== $name) {
            $manifest['name'] = $manifest['short_name'] = $name;
        }

        $response = new JsonResponse($manifest);
        $response->headers->set('Content-Type', 'application/manifest+json');

        return $response;
    }

    /**
     * @return list<array{src: string, sizes: string, type: string, purpose: string}>
     */
    private function storeIcons(): array
    {
        $favicon = trim((string) ConfigQuery::read('favicon_file'));
        if ('png' !== strtolower(pathinfo($favicon, \PATHINFO_EXTENSION))) {
            return [];
        }

        $icons = [];
        foreach (self::ICON_SIZES as $size) {
            $url = $this->storeMedia->url('favicon', ['width' => $size, 'height' => $size]);
            if ('' === $url) {
                return [];
            }

            $icons[] = ['src' => $url, 'sizes' => $size.'x'.$size, 'type' => 'image/png', 'purpose' => 'any'];
        }

        return $icons;
    }
}
