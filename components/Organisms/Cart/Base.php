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

namespace FlexyBundle\Components\Organisms\Cart;

use FlexyBundle\DTO\CartItemDto;
use FlexyBundle\Event\CheckoutEvents;
use FlexyBundle\Service\BundleLines;
use FlexyBundle\Service\CartItemCount;
use FlexyBundle\Service\CartQuantity;
use FlexyBundle\Service\CartStockService;
use FlexyBundle\Service\QuantitySuggestion;
use FlexyBundle\Service\SaleElementQuantityRules;
use Propel\Runtime\Map\TableMap;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Thelia\Api\Service\DataAccess\AttributeAccessService;
use Thelia\Core\Form\FormServiceInterface;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Cart\DTO\CartItemAddDTO;
use Thelia\Domain\Cart\DTO\CartItemDeleteDTO;
use Thelia\Domain\Cart\DTO\CartItemUpdateQuantityDTO;
use Thelia\Domain\Cart\Exception\CartQuantityRefusedException;
use Thelia\Domain\Cart\Exception\InvalidCartException;
use Thelia\Domain\Cart\Exception\NotEnoughStockException;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Form\Definition\FrontForm;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductImageQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsProductImageQuery;
use Thelia\Model\ProductSaleElementsQuery;

#[AsLiveComponent]
class Base
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    /**
     * The tag this step's title is written with.
     *
     * A page that stacks the whole tunnel carries three of these organisms at once, and
     * three h1 tell a screen reader it is looking at three documents: that page hands
     * over 'h2'. A checkout of one screen per step keeps the h1 it has always had.
     */
    #[LiveProp]
    public string $headingLevel = 'h1';

    /**
     * The line just removed, kept for the "undo" offer. A LiveProp so that it comes back signed with the next
     * request: the undo can only put back what this component removed, in the quantity it removed.
     *
     * @var array{title: string, productId: int, pseId: int, quantity: int|float, imageId: int|null, bundleComposition?: string|null}|null
     */
    #[LiveProp]
    public ?array $pendingDelete = null;

    /** @var CartItemDto[] */
    #[LiveProp(writable: true)]
    public array $items = [];

    public bool $itemHasNoStockMessage = false;

    public bool $itemHasInsufficientStockMessage = false;

    /**
     * Labels of the promotions the shop could not apply to this cart — the gift they carry
     * is out of stock. Published by the core; the theme only prints them.
     *
     * @var list<string>
     */
    public array $unavailablePromotionMessages = [];

    /**
     * What the cart refused in this request: 'quantity' (a module rule), 'stock' (gone since the
     * cart was rendered) or 'restore' (a removed line that could not be put back). Not a
     * LiveProp: the message answers the action that was refused, and the next render forgets it.
     */
    public ?string $refusal = null;

    /**
     * The reason a module gave with its refusal, printed escaped. Never the core's stock
     * message, which names the product reference and is not translated.
     */
    public string $refusalReason = '';

    /** The title of the line whose quantity was refused, so the message says which one. */
    public string $refusalProduct = '';

    public ?float $refusalSuggestion = null;

    public ?int $refusalItemId = null;

    /** @var array{id: int, product: string, requested: string, quantity: string}|null */
    public ?array $adjustment = null;

    public function __construct(
        private readonly CartFacade $cartFacade,
        private readonly FormServiceInterface $formService,
        private readonly CartStockService $cartStockService,
        private readonly AttributeAccessService $attributeAccessService,
        private readonly LangService $langService,
        // Optional so that a child theme calling this constructor keeps working: without it the
        // lines are read with the rule built from their own sale element all the same.
        private readonly ?SaleElementQuantityRules $quantityRules = null,
    ) {
    }

    public function mount(): void
    {
        $this->fetchCart();
    }

    #[LiveListener('cross_selling_add_to_cart')]
    #[LiveListener(CheckoutEvents::ADD_ITEM_EVENT)]
    public function sync(): void
    {
        $this->fetchCart();
    }

    /**
     * `items` is a LiveProp, so a re-render hydrates it from the DOM and mount() never runs
     * again: without this the component would redisplay whatever the browser still held —
     * stale quantities, stale stock — which is exactly what the focus resync must avoid.
     */
    #[PreReRender]
    public function refreshBeforeRender(): void
    {
        $this->fetchCart();
    }

    public function fetchCart(): void
    {
        $this->items = [];
        $this->itemHasNoStockMessage = false;
        $this->itemHasInsufficientStockMessage = false;
        $this->unavailablePromotionMessages = [];
        $cart = $this->cartFacade->getCartFromSession();

        if (null === $cart) {
            return;
        }

        $this->unavailablePromotionMessages = $this->readUnavailablePromotions();
        $locale = $this->langService->getLocale();
        $cartLines = $this->readCartLinesAttribute();
        $linePrices = $this->readLinePrices($cartLines);
        $bundleComponents = $this->readBundleComponents($cartLines);
        $unorderableBundles = $this->readUnorderableBundles($cartLines);

        // TYPE_CAMELNAME, so `is_offered` reaches the DTO as `isOffered` along with every
        // other column of the line.
        $lines = $cart->getCartItems();
        $combinations = $this->readCombinations($lines, $locale);

        // The sale element of a bundle never holds its stock: its components do, read for every line at once (CartStockService).
        $stockedLines = [];
        foreach ($lines as $cartItemModel) {
            if (null !== ($pse = $combinations[(int) $cartItemModel->getProductSaleElementsId()] ?? null)) {
                $stockedLines[(int) $cartItemModel->getId()] = [$cartItemModel, $pse];
            }
        }
        $stocks = $this->cartStockService->stocksOf($stockedLines, $cart);
        $quantityRules = ($this->quantityRules ?? new SaleElementQuantityRules())->ofMany(
            array_column($stockedLines, 1),
            null === $cart->getCustomerId() ? null : $cart->getCustomer(),
        );

        foreach ($lines as $cartItemModel) {
            $item = $cartItemModel->toArray(TableMap::TYPE_CAMELNAME, true, [], true);
            $pse = $combinations[(int) $item['productSaleElementsId']] ?? null;

            if (null === $pse) {
                continue;
            }

            ['stock' => $stock, 'managed' => $stockManaged, 'preorder' => $isPreorder] = $stocks[(int) $item['id']];
            $restockDate = $isPreorder ? $pse->getRestockDate('Y-m-d') : null;
            $quantityRule = $quantityRules[(int) $pse->getId()] ?? [];

            $cartItem = CartItemDto::fromArray([
                ...$item,
                // toArray() dumps any relation a previous evaluation happened to load on the
                // line, and a dumped product does not survive LiveComponent dehydration.
                // This path never carried one: the line is priced by its own columns.
                'product' => null,
                // A whole number for a line sold without decimals, unless the stock holds a fraction of one; a float otherwise.
                'stock' => $stockManaged && ($quantityRule['quantityDecimals'] ?? 0) > 0 ? (float) $stock : $stock,
                // The rule of the sale element moves the stepper of the line by its step.
                'quantityRule' => $quantityRule,
                'stockManaged' => $stockManaged,
                'isPreorder' => $isPreorder,
                'restockDate' => $restockDate,
                'bundleComponents' => $bundleComponents[(int) $item['id']] ?? [],
                'bundleOrderable' => !isset($unorderableBundles[(int) $item['id']]),
                'bundleRefusal' => $unorderableBundles[(int) $item['id']] ?? '',
                // The product read with the combination is handed to the line, so that the rule of the core
                // (CartItem::getProduct: the default language for a product not translated) runs without a query.
                'title' => $cartItemModel->setProduct($pse->getProduct())->getProduct(null, $locale)->getTitle(),
                ...($linePrices[(int) $item['id']] ?? []),
            ]);

            $this->items[] = $cartItem;

            if ($this->cartStockService->isOutOfStock($cartItem)) {
                $this->itemHasNoStockMessage = true;
            } elseif ($this->cartStockService->isInsufficient($cartItem)) {
                $this->itemHasInsufficientStockMessage = true;
            }
        }
    }

    /**
     * The combinations the lines point at, indexed by id, each with its product and the
     * translation of that product in the language of the session, in one query: a query per
     * line would make every render of the cart (the cart page, the cart step of the checkout)
     * cost more with each product in it.
     *
     * The translation is joined with a LEFT JOIN, so a product with no translation in that
     * language stays in the cart: `CartItem::getProduct()` then falls back to the default
     * language of the shop, at the cost of a query for that product only.
     *
     * @param iterable<CartItem> $lines
     *
     * @return array<int, ProductSaleElements>
     */
    private function readCombinations(iterable $lines, string $locale): array
    {
        $combinationIds = [];

        foreach ($lines as $line) {
            $combinationIds[(int) $line->getProductSaleElementsId()] = (int) $line->getProductSaleElementsId();
        }

        $combinationIds = array_values($combinationIds);

        if ([] === $combinationIds) {
            return [];
        }

        $combinations = [];

        foreach (ProductSaleElementsQuery::create()
            ->filterById($combinationIds)
            ->joinWithProduct()
            ->useProductQuery()
                ->joinWithI18n($locale)
            ->endUse()
            ->find() as $combination) {
            $combinations[$combination->getId()] = $combination;
        }

        return $combinations;
    }

    /**
     * A core that predates automatic promotions answers an attribute it does not know with
     * an empty string, so the shape is checked rather than assumed.
     *
     * @return list<string>
     */
    private function readUnavailablePromotions(): array
    {
        $labels = $this->attributeAccessService->attributeCart('unavailable_promotions');

        if (!\is_array($labels)) {
            return [];
        }

        $messages = [];

        foreach ($labels as $label) {
            if (!\is_scalar($label)) {
                continue;
            }

            $label = trim((string) $label);

            if ('' !== $label) {
                $messages[] = $label;
            }
        }

        return $messages;
    }

    /**
     * The lines of the cart as the core describes them beyond their columns (`attr('cart', 'cart_items')`),
     * read once for the figures below. A core that predates what it carries answers nothing usable,
     * so the shape is checked rather than assumed.
     *
     * @return array<int, array<string, mixed>> by line id
     */
    private function readCartLinesAttribute(): array
    {
        $items = $this->attributeAccessService->attributeCart('cart_items');

        if (!\is_array($items)) {
            return [];
        }

        $lines = [];

        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }

            $id = (int) ($item['id'] ?? $item['ID'] ?? 0);

            if (0 !== $id) {
                $lines[$id] = $item;
            }
        }

        return $lines;
    }

    /**
     * What the core publishes about the price of each line besides its columns, indexed by the
     * id of the line: the discount the promotion owning an offered line takes off (the figure
     * the cart page strikes the gift's price with), what the line is worth, and what it is worth
     * once that discount is taken off, each with and without its taxes. The theme prints them
     * and works none of them out.
     *
     * The lines come from the model above, which only carries columns; these are not columns,
     * and only the core can price them.
     *
     * @param array<int, array<string, mixed>> $cartLines
     *
     * @return array<int, array<string, float>> by line id, the figures under the keys of CartItemDto::fromArray()
     */
    private function readLinePrices(array $cartLines): array
    {
        $linePrices = [];

        foreach ($cartLines as $id => $item) {
            $effectiveTaxed = $item['offered_effective_taxed'] ?? null;

            if (!is_numeric($effectiveTaxed)) {
                continue;
            }

            $linePrices[$id] = [
                'offeredEffectiveTaxed' => (float) $effectiveTaxed,
                'offeredEffectiveUntaxed' => (float) ($item['offered_effective_untaxed'] ?? 0.0),
                'lineTotalTaxed' => (float) ($item['line_total_taxed'] ?? 0.0),
                'lineTotalUntaxed' => (float) ($item['line_total_untaxed'] ?? 0.0),
                'lineTotalAfterDiscountTaxed' => (float) ($item['line_total_after_discount_taxed'] ?? 0.0),
                'lineTotalAfterDiscountUntaxed' => (float) ($item['line_total_after_discount_untaxed'] ?? 0.0),
            ];
        }

        return $linePrices;
    }

    /**
     * What each bundle line holds, for one bundle, indexed by the id of the line: a title and a
     * quantity per component, in the language of the page. A line that is not a bundle is not in the
     * answer, and a core that predates the bundles publishes nothing.
     *
     * @param array<int, array<string, mixed>> $cartLines
     *
     * @return array<int, list<array{title: string, quantity: string}>>
     */
    private function readBundleComponents(array $cartLines): array
    {
        $components = [];

        foreach ($cartLines as $id => $item) {
            $lines = BundleLines::fromCartComponents($item['bundle_components'] ?? $item['bundleComponents'] ?? null);

            if ([] !== $lines) {
                $components[$id] = $lines;
            }
        }

        return $components;
    }

    /**
     * The pack lines the core says the order can no longer take (`bundle_orderable` false under
     * `attr('cart', 'cart_items')`), by line id, with the reason the core words (`bundle_refusal`, already
     * translated; empty when the core publishes none). A core that predates the verdict publishes none, and every
     * line then reads as orderable.
     *
     * @param array<int, array<string, mixed>> $cartLines
     *
     * @return array<int, string>
     */
    private function readUnorderableBundles(array $cartLines): array
    {
        $unorderable = [];

        foreach ($cartLines as $id => $item) {
            if (false === ($item['bundle_orderable'] ?? $item['bundleOrderable'] ?? null)) {
                $unorderable[$id] = (string) ($item['bundle_refusal'] ?? $item['bundleRefusal'] ?? '');
            }
        }

        return $unorderable;
    }

    /**
     * The sum of the quantities, as it always was, until a line is sold by measure: 1.25 kg
     * and two bottles are no "3.25 items", and the cart then counts its lines.
     */
    public function getTotalItems(): int
    {
        return CartItemCount::count(array_map(
            static fn (CartItemDto $item): array => ['quantity' => $item->quantity, 'decimals' => $item->rule()->decimals],
            $this->items,
        ));
    }

    /**
     * The line a quantity or delete action may act on.
     *
     * An offered line belongs to the promotion, not to the buyer: the template hides its
     * controls, but the index still travels in the request and a replayed action names any
     * line it likes. The core refuses the write too; this guard puts the refusal where the
     * action is read.
     */
    public function lineIndexOf(?int $cartItemId): ?int
    {
        foreach ($this->items as $index => $item) {
            if (null !== $cartItemId && $item->id === $cartItemId) {
                return $index;
            }
        }

        return null;
    }

    private function findCartItemByIndex(int $index): ?CartItemDto
    {
        $cartItem = $this->items[$index] ?? null;

        if (null === $cartItem || $cartItem->isOffered) {
            return null;
        }

        return $cartItem;
    }

    /**
     * The quantity the shopper typed, already written on the line by the data-model binding
     * ("1.5" for a line sold by measure: the stepper's controller hands the binding a point).
     */
    #[LiveAction]
    public function onQuantityChanged(#[LiveArg] int $index, #[LiveArg] float $baseQuantity): void
    {
        $cartItem = $this->findCartItemByIndex($index);

        if (null === $cartItem) {
            return;
        }

        // Quantity already updated on the DTO by the data-model binding.
        $newQuantity = $cartItem->quantity;

        // The actions below tell the page what the line gained or lost, from the quantity the line holds: put back the one
        // it had before the binding wrote the new one.
        $cartItem->quantity = $baseQuantity;

        if ($newQuantity <= 0) {
            $this->remove($index);

            return;
        }

        if ($newQuantity > $baseQuantity) {
            $this->plus($index, $newQuantity);
        } elseif ($newQuantity < $baseQuantity) {
            $this->minus($index, $newQuantity);
        }
    }

    /**
     * One step down, by the step of the line's rule: a lot of six loses six, a kilogram sold by
     * the quarter loses a quarter. Below the smallest quantity sold the line goes, as a line of
     * one always went on its "minus".
     */
    #[LiveAction]
    public function minus(#[LiveArg] int $index, ?float $quantity = null): void
    {
        $cartItem = $this->findCartItemByIndex($index);

        if (null === $cartItem) {
            return;
        }

        $rule = $cartItem->rule();
        $newQuantity = max(0.0, $quantity ?? $rule->moveBy($cartItem->quantity, -1));

        // The core rejects any quantity still above the remaining stock
        // (Thelia\Model\CartItem::updateQuantity), so a line that already exceeds it could not be
        // decremented at all: every intermediate step was refused and the visitor stayed stuck on
        // the very quantity the cart asks them to lower. Brought to the largest quantity the rule
        // accepts under the stock: seven left of a lot of six is six.
        if ($cartItem->stockManaged && $newQuantity > $cartItem->stock) {
            $newQuantity = $rule->largestValidQuantityUpTo($cartItem->stock) ?? 0.0;
        }

        // A step taken from the smallest quantity sold leaves nothing the cart accepts. A quantity
        // the shopper typed is left to the cart, which says why it refuses it.
        if ($newQuantity <= 0.0 || (null === $quantity && $newQuantity < $rule->smallestQuantity())) {
            $this->remove($index);

            return;
        }

        $this->updateQuantity($cartItem, $newQuantity);
    }

    /**
     * One step up, by the step of the line's rule, no further than the largest quantity the
     * rule accepts under the stock.
     */
    #[LiveAction]
    public function plus(#[LiveArg] int $index, ?float $quantity = null): void
    {
        $cartItem = $this->findCartItemByIndex($index);

        if (null === $cartItem) {
            return;
        }

        $rule = $cartItem->rule();
        $newQuantity = $quantity ?? $rule->moveBy($cartItem->quantity, 1);

        if (null !== $quantity) {
            $this->updateQuantity($cartItem, $newQuantity);

            return;
        }

        if ($cartItem->stockManaged) {
            $newQuantity = min($newQuantity, $rule->largestValidQuantityUpTo($cartItem->stock) ?? $cartItem->stock);
        } elseif (null !== ($largest = $rule->largestQuantity())) {
            $newQuantity = min($newQuantity, $largest);
        }

        $this->updateQuantity($cartItem, $newQuantity);
    }

    /**
     * A refusal of the cart is the shopper's business, not a server error: without the catch the
     * live request answered 500. The line the shopper typed into is put back by the re-render,
     * which reads the cart again (refreshBeforeRender()).
     */
    private function updateQuantity(CartItemDto $cartItem, float $quantity): void
    {
        try {
            $line = $this->cartFacade->updateItemQuantity(new CartItemUpdateQuantityDTO(
                cart: $this->cartFacade->getOrCreateFromSession(),
                cartItemId: $cartItem->id,
                quantity: CartQuantity::forTheCart($quantity),
            ));
        } catch (InvalidCartException|NotEnoughStockException $exception) {
            $this->recordRefusal('quantity', $exception);
            $this->refusalProduct = $cartItem->title;
            $this->refusalSuggestion = $this->suggestionFor($cartItem, $quantity, $exception);
            $this->refusalItemId = $cartItem->id;

            return;
        }

        $stored = (float) $line->getQuantity();

        if (!QuantityScale::isTheSameQuantity($stored, $quantity)) {
            $rule = $cartItem->rule();
            $this->adjustment = ['id' => $cartItem->id, 'product' => $cartItem->title, 'requested' => $rule->inputValue($quantity), 'quantity' => $rule->inputValue($stored)];
        }

        $this->emit(CheckoutEvents::UPDATE_ITEM_QUANTITY_EVENT);
        $this->dispatchQuantityChange($cartItem->productSaleElementsId, $stored - $cartItem->quantity);
    }

    private function suggestionFor(CartItemDto $cartItem, float $requested, InvalidCartException|NotEnoughStockException $refusal): ?float
    {
        $rule = $cartItem->rule();
        $suggested = QuantitySuggestion::ofRefusal($refusal);
        $refusedForItsQuantity = $refusal instanceof NotEnoughStockException || (class_exists(CartQuantityRefusedException::class) && $refusal instanceof CartQuantityRefusedException);
        $suggested ??= $refusedForItsQuantity && $requested > $cartItem->quantity
            ? ($cartItem->stockManaged ? $rule->largestValidQuantityUpTo($cartItem->stock) : $rule->largestQuantity())
            : null;

        if (null === $suggested) {
            return null;
        }

        if ($cartItem->stockManaged && $suggested > $cartItem->stock) {
            $suggested = $rule->largestValidQuantityUpTo($cartItem->stock);
        }

        if (null !== $suggested && $requested < $cartItem->quantity && $suggested >= $cartItem->quantity) {
            $suggested = $rule->largestValidQuantityUpTo($requested);
        }

        return null === $suggested || QuantityScale::isTheSameQuantity($suggested, $cartItem->quantity) ? null : $suggested;
    }

    #[LiveAction]
    public function applySuggestion(#[LiveArg] int $index, #[LiveArg] float $quantity): void
    {
        $cartItem = $this->findCartItemByIndex($index);

        if (null === $cartItem || $quantity <= 0.0) {
            return;
        }

        $this->updateQuantity($cartItem, $quantity);
    }

    private function recordRefusal(string $refusal, InvalidCartException|NotEnoughStockException $exception): void
    {
        $this->refusal = $exception instanceof NotEnoughStockException && 'quantity' === $refusal ? 'stock' : $refusal;
        $this->refusalReason = $exception instanceof InvalidCartException ? trim($exception->getMessage()) : '';
    }

    #[LiveAction]
    public function remove(#[LiveArg] int $index): void
    {
        $match = $this->findCartItemByIndex($index);

        if (null === $match) {
            return;
        }

        // `items` is writable from the browser: the declination and the quantity to put back are read from the
        // line stored in the cart of the session, only the title comes from the item.
        $cart = $this->cartFacade->getOrCreateFromSession();
        $line = CartItemQuery::create()->filterByCartId($cart->getId())->filterById($match->id)->findOne();

        if (null === $line) {
            return;
        }

        $this->pendingDelete = [
            'title' => $match->title,
            'productId' => $line->getProductId(),
            'pseId' => $line->getProductSaleElementsId(),
            'quantity' => CartQuantity::wholeWhenWhole((float) $line->getQuantity()),
            'imageId' => $this->resolveImageId($line->getProductId(), $line->getProductSaleElementsId()),
            // Read from the stored line, like the declination and the quantity: the composition a removed
            // bundle comes back with is the one it had, never a browser's word. Null for any other line.
            'bundleComposition' => BundleLines::storedComposition($line),
        ];

        $this->cartFacade->removeItem(new CartItemDeleteDTO(
            cart: $cart,
            cartItemId: $line->getId(),
        ));
        $this->emit(CheckoutEvents::DELETE_ITEM_EVENT);
        $this->dispatchQuantityChange((int) $line->getProductSaleElementsId(), -(float) $line->getQuantity());
    }

    #[LiveAction]
    public function restoreCartItem(#[LiveArg] int $pseId, #[LiveArg] int $productId, #[LiveArg] ?float $quantity = null): void
    {
        // Only the line this component removed comes back, in the quantity it had: the arguments come from the
        // browser, the pending removal is the component's own signed state.
        if (!$pseId || !$productId || null === $this->pendingDelete
            || $this->pendingDelete['pseId'] !== $pseId || $this->pendingDelete['productId'] !== $productId) {
            return;
        }

        // Never more than was removed, and nothing when the browser asks for nothing.
        $quantity = min($quantity ?? (float) $this->pendingDelete['quantity'], (float) $this->pendingDelete['quantity']);

        if ($quantity <= 0.0) {
            return;
        }

        // The cart form is replayed below for its side effects only (its CSRF token cannot be given from a live
        // action), so the stock rule it holds is applied here: a line is not put back above what is left.
        $composition = $this->pendingDeleteComposition();

        if (false === $composition || $this->isShortOfStock($pseId, $quantity, $composition)) {
            $this->pendingDelete = null;

            return;
        }

        $cart = $this->cartFacade->getOrCreateFromSession();

        // Replay the front cart form build/submit for its side effects (module
        // form events). Its validity is NOT checked: the CSRF token cannot be
        // provided from a live action, so the form always reports invalid.
        $form = $this->formService->getFormByName(FrontForm::CART_ADD);
        $form->submit([
            'product' => $productId,
            'product_sale_elements_id' => $pseId,
            'quantity' => CartQuantity::forTheCart($quantity),
            'append' => 1,
            'newness' => 0,
        ]);

        try {
            $this->cartFacade->addItem(new CartItemAddDTO(...[
                'cart' => $cart,
                'productId' => $productId,
                'productSaleElementId' => $pseId,
                'quantity' => CartQuantity::forTheCart($quantity),
                // A bundle comes back with the composition it was removed with, not the default one.
                ...(null === $composition ? [] : ['bundleComposition' => $composition]),
            ]));
        } catch (InvalidCartException|NotEnoughStockException $exception) {
            // pendingDelete is kept (a signed LiveProp): the undo tile stays, and the message tells the
            // shopper the line was not put back.
            $this->recordRefusal('restore', $exception);

            return;
        }

        $this->pendingDelete = null;

        $this->emit(CheckoutEvents::ADD_ITEM_EVENT, ['pseId' => $pseId]);
        $this->dispatchQuantityChange($pseId, $quantity);
    }

    /**
     * Tells the page, through a DOM event, what the line just gained or lost (CheckoutEvents::BROWSER_ADD_PSE and
     * BROWSER_REMOVE_PSE). A change of nothing is not told.
     */
    protected function dispatchQuantityChange(int $pseId, float $difference): void
    {
        // Rounded at the micro unit, the precision of the columns: 1.5 - 1.25 is no 0.2500001.
        $difference = round($difference, 6);

        if (0.0 === $difference) {
            return;
        }

        $this->dispatchBrowserEvent(
            $difference > 0 ? CheckoutEvents::BROWSER_ADD_PSE : CheckoutEvents::BROWSER_REMOVE_PSE,
            ['pse' => $pseId, 'quantity' => CartQuantity::wholeWhenWhole(abs($difference))],
        );
    }

    private function isShortOfStock(int $pseId, float $quantity, ?BundleComposition $composition = null): bool
    {
        if (!ConfigQuery::checkAvailableStock()) {
            return false;
        }

        $productSaleElements = ProductSaleElementsQuery::create()->findPk($pseId);

        if (null === $productSaleElements) {
            return true;
        }

        if (null !== $composition) {
            // A bundle is supplied by its components: the stock of its own sale element is never the answer.
            ['stock' => $stock, 'managed' => $managed] = $this->cartStockService->stockFor($productSaleElements, $composition);

            return $managed && $stock < $quantity;
        }

        // The number the core publishes for the line (its sale mode included), for the cart of the visitor.
        ['stock' => $stock, 'managed' => $managed] = $this->cartStockService->stockFor($productSaleElements, null, $this->cartFacade->getCartFromSession());

        return $managed && $stock < $quantity;
    }

    /**
     * The composition of the line this component removed, read from its own signed state: null for a
     * line that is not a bundle, false for a composition that cannot be read (the line is not put back).
     */
    private function pendingDeleteComposition(): BundleComposition|false|null
    {
        $json = $this->pendingDelete['bundleComposition'] ?? null;

        if (!\is_string($json) || '' === $json) {
            return null;
        }

        try {
            return BundleComposition::fromJson($json);
        } catch (InvalidCartException) {
            return false;
        }
    }

    /**
     * getImages() renders visible images only, so an image hidden by the merchant must
     * not win the slot here: it would come back as the placeholder.
     */
    private function resolveImageId(int $productId, int $pseId): ?int
    {
        $pseImageId = ProductSaleElementsProductImageQuery::create()
            ->filterByProductSaleElementsId($pseId)
            ->useProductImageQuery()
                ->filterByVisible(true)
                ->orderByPosition()
            ->endUse()
            ->findOne()
            ?->getProductImageId();

        if (null !== $pseImageId) {
            return $pseImageId;
        }

        return ProductImageQuery::create()
            ->filterByProductId($productId)
            ->filterByVisible(true)
            ->orderByPosition()
            ->findOne()
            ?->getId();
    }
}
