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

namespace FlexyBundle\Components\Organisms\ProductCard;

use FlexyBundle\DTO\DisplayedPrice;
use FlexyBundle\DTO\OrderProductDTO;
use FlexyBundle\DTO\ProductDTO;
use FlexyBundle\Service\OrderProductResolver;
use FlexyBundle\Service\PriceDisplay;
use FlexyBundle\Service\ProductImageResolver;
use FlexyBundle\Service\TaxDisplay;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\PostMount;
use Thelia\Api\Service\DataAccess\DataAccessService;
use Thelia\Model\Currency;
use Thelia\Model\OrderProductQuery;

#[AsTwigComponent]
class Order extends AbstractProductCard
{
    public OrderProductDTO $orderProduct;
    /** @var array<string, mixed> the line as the order publishes it */
    private array $line = [];
    private ?array $pse = null;

    /**
     * How the order is read, the one frozen on it when it was placed: a line alone knows
     * nothing of it, and an order placed before the groups existed was taxed.
     */
    public TaxDisplay $display = TaxDisplay::Taxed;

    /** The currency the order was placed in; a page that does not say has it read off the order. */
    public string $currencyCode = '';

    public function __construct(
        DataAccessService $dataAccessService,
        ProductImageResolver $productImageResolver,
        private readonly OrderProductResolver $orderProductResolver,
        private readonly PriceDisplay $priceDisplay,
    ) {
        parent::__construct($dataAccessService, $productImageResolver);
    }

    /**
     * Every lookup is skippable: a caller holding several lines resolves them in one
     * batch (see Layouts/OrderProducts) and hands the results over. Alone, the card
     * still stands on its own.
     */
    public function mount(
        array $orderProduct,
        ProductDTO|array|null $product = null,
        ?array $pse = null,
        ?int $imageId = null,
    ): void {
        $this->line = $orderProduct;
        $this->orderProduct = OrderProductDTO::fromArray($orderProduct);
        $saleElementId = $this->orderProduct->productSaleElementsId;

        // OrderProduct exposes no product id, so `loadProduct()` alone would come back
        // empty: the product has to be reached through the sale element.
        $product ??= $this->orderProductResolver->resolveProduct($saleElementId);
        $this->loadProduct($product, $this->orderProduct->productId ?: null);

        // The sale element may carry its own visual, so this beats the parent's
        // product-level lookup.
        $this->imageId = $imageId
            ?? $this->orderProductResolver->resolveImageId($saleElementId, $this->product?->id);

        $this->pse = $pse ?? $this->dataAccessService->resources(
            '/api/front/product_sale_elements/' . $saleElementId
        );
    }

    #[PostMount]
    public function readCurrencyOfTheOrder(): void
    {
        if ('' !== $this->currencyCode) {
            return;
        }

        $order = OrderProductQuery::create()->findPk((int) ($this->line['id'] ?? 0))?->getOrder();
        // A card drawn for no stored order, as in a story, has the currency of the shop.
        $this->currencyCode = $order?->getCurrency()?->getCode() ?: (string) Currency::getDefaultCurrency()->getCode();
    }

    /**
     * What one unit of the line was charged, as the order froze it.
     */
    public function getDisplayedPrice(): DisplayedPrice
    {
        return $this->priceDisplay->orderLineUnit($this->display, $this->line);
    }

    /**
     * What one unit of a line bought on promotion cost before it, struck beside the price paid.
     */
    public function getDisplayedOriginalPrice(): DisplayedPrice
    {
        return $this->priceDisplay->orderLineOriginalUnit($this->display, $this->line);
    }

    /**
     * The product as the shop sells it today, or the title the line froze when the product is
     * gone: an order outlives the catalog.
     */
    public function getTitle(): string
    {
        return $this->product?->title ?? $this->orderProduct->title;
    }

    /**
     * The attributes of the variant that was bought and their values, as the line publishes them. A
     * sale element handed over with its own combinations (a story) is read when the line has none.
     *
     * @return array<string, string>
     */
    public function getCombination(): array
    {
        $combination = [];

        foreach ($this->line['attribute'] ?? [] as $attribute) {
            $combination += $attribute;
        }

        if ([] !== $combination) {
            return $combination;
        }

        foreach ($this->pse['attributeCombinations'] ?? [] as $attributeCombination) {
            $combination[(string) ($attributeCombination['attribute']['i18ns']['title'] ?? '')] = (string) ($attributeCombination['attributeAv']['i18ns']['title'] ?? '');
        }

        return $combination;
    }

    public function getProductUrl(): ?string
    {
        return $this->orderProductResolver->buildProductUrl(
            $this->product,
            $this->orderProduct->productSaleElementsRef,
        );
    }

    public function getPse(): ?array
    {
        return $this->pse;
    }
}
