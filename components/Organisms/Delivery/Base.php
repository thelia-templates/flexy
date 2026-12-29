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

namespace FlexyBundle\Components\Organisms\Delivery;

use FlexyBundle\Event\CheckoutEvents;
use FlexyBundle\Service\CheckoutStockHold;
use FlexyBundle\Service\DeliveryAddressCopy;
use FlexyBundle\Service\DeliveryDateBridge;
use FlexyBundle\Service\DeliveryEstimate;
use FlexyBundle\Service\DeliveryOptionChoice;
use FlexyBundle\Service\GuestCheckoutGate;
use FlexyBundle\Service\GuestDeliveryAddress;
use FlexyBundle\Service\PriceDisplay;
use FlexyBundle\Service\QuoteDeliveryTerms;
use Propel\Runtime\Exception\PropelException;
use Psr\Log\LoggerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Thelia\Api\Resource\DeliveryModuleOption;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Addressing\Exception\AddressNotFoundException;
use Thelia\Domain\Addressing\Service\AddressService;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\Exception\DestinationRestrictedException;
use Thelia\Domain\Checkout\Exception\QuoteDeliveryImposedException;
use Thelia\Domain\Company\Exception\CompanyException;
use Thelia\Domain\Customer\Exception\CustomerException;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\Shipping\ShippingFacade;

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

    #[LiveProp]
    public ?int $deliveryModuleId = null;

    #[LiveProp]
    public ?string $deliveryModuleOptionCode = null;

    #[LiveProp]
    public ?int $deliveryAddressId = null;

    #[LiveProp]
    public ?int $invoiceAddressId = null;

    #[LiveProp]
    public bool $showNewAddressForm = false;

    #[LiveProp]
    public ?int $editingAddressId = null;

    /**
     * Said once, after an address change took away the delivery day the buyer had picked:
     * `date_gone` when the carrier stays and the day is no longer offered, `carrier_gone`
     * when the carrier no longer serves the address. Worded by the template, which reads the
     * catalogues of the theme.
     */
    #[LiveProp]
    public ?string $deliveryDateNotice = null;

    /**
     * The products of the cart that cannot ship to the address the buyer just picked (or to the
     * default one the step selected on its own), each as the core labels it: title and reason.
     * Data only: the template words and translates the warning. The address is refused before it
     * is written, so the cart keeps the one it had.
     *
     * @var list<string>
     */
    #[LiveProp]
    public array $restrictedProducts = [];

    /**
     * The sentence said when the core refused a carrier or an address because the cart is the cart of a quote,
     * which ships the way the quote was agreed: the sentence of the core, translated by the template.
     */
    #[LiveProp]
    public ?string $quoteDeliveryRefusal = null;

    /**
     * Said when the line another cart holds keeps the stock from being held for this buyer after their choice. Not live
     * state: it is read by the render that follows the choice.
     */
    public ?string $stockRefusal = null;

    public function __construct(
        private readonly Session $session,
        private readonly ShippingFacade $shippingFacade,
        private readonly CartFacade $cartFacade,
        private readonly AddressService $addressService,
        private readonly LangService $langService,
        private readonly LoggerInterface $logger,
        private readonly GuestCheckoutGate $guestCheckoutGate,
        private readonly DeliveryDateBridge $deliveryDates,
        private readonly DeliveryAddressCopy $deliveryAddressCopy,
        private readonly PriceDisplay $priceDisplay,
        private readonly CheckoutStockHold $stockHold,
        private readonly QuoteDeliveryTerms $quoteTerms,
        private readonly GuestDeliveryAddress $guestDeliveryAddress,
    ) {
    }

    public function mount(): void
    {
        $cart = $this->cartFacade->getOrCreateFromSession();
        $isQuoteCart = $this->quoteTerms->isQuoteCart($cart);
        $quoteAddress = $this->quoteTerms->addressToApply($cart);

        if (null !== $quoteAddress) {
            // The quote names where it ships: the cart is given that address, never the default one.
            $this->applyDeliveryAddress($quoteAddress);
        }

        $this->deliveryAddressId = $this->cartFacade->getDeliveryAddressId();

        if (null !== $this->deliveryAddressId) {
            // Edited since it was chosen, from the account or another step: the cart follows.
            $this->followTheDeliveryAddress($this->deliveryAddressId);
        } elseif (!$isQuoteCart) {
            // A quote that names no address asks the buyer for it once: no default one is chosen for them.
            $default = $this->defaultAddressId();

            if (null !== $default) {
                $this->applyDeliveryAddress($default);
            }
        }

        $this->invoiceAddressId = $this->cartFacade->getInvoiceAddressId();
        $this->deliveryModuleId = $this->cartFacade->getDeliveryModuleId();

        $quoteCarrier = $this->quoteTerms->carrierToApply($this->cartFacade->getOrCreateFromSession());

        if (null !== $quoteCarrier) {
            $this->applyQuoteCarrier($quoteCarrier);
        }
    }

    /**
     * The carrier the quote names is written on the cart as the one option the cart is offered.
     */
    private function applyQuoteCarrier(int $moduleId): void
    {
        foreach ($this->getDeliveryModulesOptions() as $option) {
            if ($option['moduleId'] === $moduleId) {
                $this->selectDeliveryModuleOption($option['code'], $moduleId);

                return;
            }
        }
    }

    public function isQuoteCart(): bool
    {
        return $this->quoteTerms->isQuoteCart($this->cartFacade->getOrCreateFromSession());
    }

    public function getImposedCarrierId(): ?int
    {
        return $this->quoteTerms->imposedCarrierId($this->cartFacade->getOrCreateFromSession());
    }

    /**
     * The address of a quote cart as the buyer reads it, once it can no longer be chosen.
     *
     * @return array{name: string, company: string, lines: list<string>, zipcode: string, city: string, country: string}|null
     */
    public function getImposedAddress(): ?array
    {
        $address = $this->quoteTerms->imposedAddress($this->cartFacade->getOrCreateFromSession());

        if (null === $address) {
            return null;
        }

        return [
            'name' => trim($address->getFirstname().' '.$address->getLastname()),
            'company' => (string) $address->getCompany(),
            'lines' => array_values(array_filter([$address->getAddress1(), $address->getAddress2(), $address->getAddress3()], static fn (?string $line): bool => null !== $line && '' !== $line)),
            'zipcode' => (string) $address->getZipcode(),
            'city' => (string) $address->getCity(),
            'country' => (string) $address->getCountry()?->setLocale($this->langService->getLocale())->getTitle(),
        ];
    }

    #[LiveListener('cancelAddressForm')]
    public function resetAddressForm(): void
    {
        $this->showNewAddressForm = false;
        $this->editingAddressId = null;
    }

    #[LiveListener(CheckoutEvents::ADD_NEW_DELIVERY_ADDRESS)]
    public function addressSaved(): void
    {
        $edited = $this->editingAddressId;
        $this->resetAddressForm();

        if (null !== $edited && $edited === $this->cartFacade->getDeliveryAddressId()) {
            $this->followTheDeliveryAddress($edited);
        }
    }

    /**
     * An edit of the delivery address reaches the cart, on this step or once back on it: a
     * new place is chosen again, which asks the carriers and their postage again.
     */
    private function followTheDeliveryAddress(int $addressId): void
    {
        if ($this->deliveryAddressCopy->followUnlessMoved($addressId)) {
            $this->selectDeliveryAddress($addressId);
        }
    }

    #[LiveListener(CheckoutEvents::EDIT_DELIVERY_ADDRESS)]
    public function setEditingAddress(#[LiveArg] int $addressId): void
    {
        $this->guestCheckoutGate->assertVisible($addressId);

        $this->editingAddressId = $addressId;
    }

    #[LiveListener(CheckoutEvents::DELETE_DELIVERY_ADDRESS)]
    public function deleteAddress(#[LiveArg] int $addressId): void
    {
        // Ahead of the try: the deletion below turns a refusal into a logged line and a
        // silent no-op, which is the right answer to a race and the wrong one to an
        // address this checkout was never given.
        $this->guestCheckoutGate->assertVisible($addressId);

        // Read ahead: the deletion unties the copy the cart holds from the address book.
        $wasDeliveryAddress = $addressId === $this->cartFacade->getDeliveryAddressId();
        $wasInvoiceAddress = $addressId === $this->cartFacade->getInvoiceAddressId();

        try {
            $this->addressService->deleteAddress($addressId);
        } catch (PropelException|AddressNotFoundException|CustomerException|CompanyException $e) {
            $this->logger->error(\sprintf('Error during address deletion: %s', $e->getMessage()));

            return;
        }

        if ($wasInvoiceAddress) {
            // Written on the cart: a null handed to the facade keeps the address the cart already bills.
            $this->cartFacade->getOrCreateFromSession()->setAddressInvoiceId(null)->save();
            $this->invoiceAddressId = null;
        }

        if ($wasDeliveryAddress) {
            $this->leaveTheDeletedDeliveryAddress();
        } elseif ($wasInvoiceAddress) {
            $this->emit('syncSummary');
            $this->emit('updateNextButton');
        }
    }

    /**
     * The cart would keep shipping to its copy of an address the buyer just deleted: it is taken off with the
     * carrier priced for it, and the default address takes its place, as on a first visit of the step.
     */
    private function leaveTheDeletedDeliveryAddress(): void
    {
        $cart = $this->cartFacade->getOrCreateFromSession();
        $isQuoteCart = $this->quoteTerms->isQuoteCart($cart);
        $cart->setAddressDeliveryId(null);

        // The carrier of a quote and its postage are the quote's, whatever the address.
        if (!$isQuoteCart) {
            $cart
                ->setDeliveryModuleId(null)
                ->setPostage(null)
                ->setPostageTax('0')
                ->setPostageTaxRuleTitle(null);
        }

        $cart->save();
        $this->deliveryAddressId = null;
        $this->deliveryModuleId = $cart->getDeliveryModuleId();

        // A quote cart is never given an address the buyer did not choose.
        $default = $isQuoteCart ? null : $this->defaultAddressId();

        if (null !== $default) {
            $this->selectDeliveryAddress($default);

            return;
        }

        $this->emit('syncSummary');
        $this->emit('updateNextButton');
    }

    private function defaultAddressId(): ?int
    {
        $defaultAddresses = array_filter(
            $this->getAddressList(),
            static fn (array $address): bool => (bool) $address['isDefault'],
        );

        $defaultAddress = reset($defaultAddresses);

        return false === $defaultAddress ? null : (int) $defaultAddress['id'];
    }

    #[LiveAction]
    public function toggleNewAddressForm(): void
    {
        $this->showNewAddressForm = !$this->showNewAddressForm;
    }

    /**
     * The address book of whoever is checking out — never the whole of the row's own.
     *
     * A guest shares their customer row with everyone who ever ordered on that address,
     * so the gate narrows the list down to the addresses of this identification. A
     * signed-in customer gets theirs, whole.
     */
    public function getAddressList(): array
    {
        return $this->guestCheckoutGate->visibleAddresses();
    }

    public function getDeliveryModulesOptions(): array
    {
        $cart = $this->cartFacade->getOrCreateFromSession();
        $deliveryModulesWithOption = $this->shippingFacade->listValidMethods($cart);
        $locale = $this->langService->getLocale();
        $deliveryOptions = [];
        $display = $this->priceDisplay->forVisitor();

        foreach ($deliveryModulesWithOption as $deliveryModuleWithOptionDTO) {
            $options = $deliveryModuleWithOptionDTO->getDeliveryModuleOption();
            $module = $deliveryModuleWithOptionDTO->getDeliveryModule();
            $i18ns = $module->getI18ns()->i18ns;
            $i18n = $i18ns[$locale] ?? $i18ns['en_US'] ?? null;

            if (null === $i18n && [] !== $i18ns) {
                $i18n = $i18ns[array_key_first($i18ns)];
            }

            // A module with no translation row at all must not take the whole step down with
            // it: reset() returned false here, and getTitle() on false is fatal for every
            // module on the page. Falling back to the code keeps the option selectable —
            // losing the only delivery method would block the order outright.
            $title = $i18n?->getTitle() ?? $module->getCode();

            foreach ($options as $option) {
                $code = $option->getCode();
                $estimate = DeliveryEstimate::of($option->getMinimumDeliveryDate(), $option->getMaximumDeliveryDate());
                $deliveryOptions[$code] = [
                    'code' => $code,
                    'title' => $title,
                    'moduleId' => $module->getId(),
                    'deliveryMode' => $module->getDeliveryMode(),
                    'postage' => $option->getPostage(),
                    // What the buyer reads: the postage the carrier quoted, with or without its taxes.
                    'price' => $this->priceDisplay->ofDeliveryOption($display, $option)?->amount,
                    // What the module tells the buyer about the option: the pickup hours of a
                    // store, the delay of a carrier. Plain text, escaped where it is printed.
                    'description' => self::descriptionOf($option),
                    // What the buyer picks with this carrier: none, a day, or a slot. A core
                    // that predates delivery dates answers nothing, which is none.
                    'deliveryDateChoice' => method_exists($module, 'getDeliveryDateChoice') ? $module->getDeliveryDateChoice() : 'none',
                    // The days the parcel is expected between, when something filled the two
                    // dates of the option; empty otherwise, and the card then says nothing.
                    'earliestDelivery' => $estimate['earliest'] ?? '',
                    'latestDelivery' => $estimate['latest'] ?? '',
                ];
            }
        }

        return $deliveryOptions;
    }

    /**
     * The titles of the products that leave the cart with no carrier at all, to be named in
     * place of the generic "no delivery method" sentence. Data only: the template words and
     * translates the sentence, as a translation made here would not see the catalogues of
     * the theme. Empty while a carrier is left, and with a core that predates the shipping
     * rules of a product.
     *
     * @return list<string>
     */
    public function getProductsBlockingEveryCarrier(): array
    {
        if (!method_exists(ShippingFacade::class, 'productsBlockingEveryCarrier')) {
            return [];
        }

        $cart = $this->cartFacade->getOrCreateFromSession();
        $country = $this->shippingFacade->getCountryForCart($cart);

        if (null === $country) {
            return [];
        }

        $state = $cart->getCartAddressRelatedByAddressDeliveryId()?->getState();

        return array_values($this->shippingFacade->productsBlockingEveryCarrier($cart, $country, $state, $this->langService->getLocale()));
    }

    /**
     * The core option declares its description without a default, so a module that never
     * sets one leaves a property PHP refuses to read: that option gets no description
     * rather than taking the delivery step down.
     */
    private static function descriptionOf(DeliveryModuleOption $option): string
    {
        try {
            return $option->getDescription();
        } catch (\Error) {
            return '';
        }
    }

    /**
     * The postal code of the delivery address when it is why no carrier is offered, so that
     * the step says so instead of only showing an empty list. Null on a core that does not
     * know postal code rules yet.
     */
    public function getPostalCodeWithoutCarrier(): ?string
    {
        if (!method_exists($this->shippingFacade, 'postalCodeWithoutCarrier')) {
            return null;
        }

        return $this->shippingFacade->postalCodeWithoutCarrier($this->cartFacade->getOrCreateFromSession());
    }

    /**
     * @param int|null $choice the number the card gave the choice, handed back to the cards with the answer so that
     *                         they tell it from the answer to an earlier choice
     */
    #[LiveListener(CheckoutEvents::SET_DELIVERY_MODULE_OPTION)]
    public function selectDeliveryModuleOption(#[LiveArg] string $optionCode, #[LiveArg] int $moduleId, #[LiveArg] ?int $choice = null): void
    {
        // The option and the module come from the page: only one the cart can be shipped
        // with is written to it.
        if (!DeliveryOptionChoice::isOffered($this->getDeliveryModulesOptions(), $optionCode, $moduleId)) {
            $this->logger->warning(\sprintf('Delivery option %s of module #%d is not offered for this cart', $optionCode, $moduleId));
            // The card marked itself on the click: it takes the mark off once it read the cart again.
            $this->emit(CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED, ['choice' => $choice]);

            return;
        }

        $isQuoteCart = $this->quoteTerms->isQuoteCart($this->cartFacade->getOrCreateFromSession());

        try {
            $this->cartFacade->setDeliveryAddress(new CheckoutDTO($this->cartFacade->getOrCreateFromSession()));

            $this->invoiceAddressId = null;

            $this->cartFacade->setDeliveryModule(new CheckoutDTO(
                cart: $this->cartFacade->getOrCreateFromSession(),
                deliveryModuleId: $moduleId,
            ));
        } catch (QuoteDeliveryImposedException $refusal) {
            $this->quoteDeliveryRefusal = $refusal->getMessage();
            $this->invoiceAddressId = $this->cartFacade->getInvoiceAddressId();
            $this->deliveryModuleId = $this->cartFacade->getDeliveryModuleId();
            $this->emit(CheckoutEvents::DELIVERY_MODULE_OPTION_REFUSED, ['choice' => $choice]);
            $this->emit('updateNextButton');

            return;
        }

        $this->quoteDeliveryRefusal = null;

        $this->session->set('deliveryModuleOption', $optionCode);
        $this->deliveryDateNotice = null;

        $this->deliveryModuleId = $moduleId;
        $this->deliveryModuleOptionCode = $optionCode;

        if (strtolower($optionCode) === 'localpickup' && !$isQuoteCart) {
            $this->putTheBuyersAddressOnAPickup($moduleId);
        }

        $this->stockRefusal = $this->stockHold->extend($this->cartFacade->getOrCreateFromSession());

        $this->emit(CheckoutEvents::DELIVERY_MODULE_OPTION_SAVED, ['choice' => $choice]);
        $this->emit('syncSummary');
        $this->emit('updateNextButton');
    }

    /**
     * A pickup still puts an address on the cart, which the order is built from. A customer
     * with an account gets the default address of the account. A guest gets an address of
     * their own identification (GuestDeliveryAddress), never the default one of the guest
     * row, which may be another buyer's. The carrier was priced on the address the cart had:
     * once it changed, the carrier is chosen again to price it on the new one, as choosing
     * an address does, and goes when it cannot quote it.
     */
    private function putTheBuyersAddressOnAPickup(int $moduleId): void
    {
        $cart = $this->cartFacade->getOrCreateFromSession();
        // Read before the address changes, as selectDeliveryAddress() does: the notice of a
        // carrier gone speaks of the delivery day it took away.
        $hadADeliveryDay = null !== $this->deliveryDates->chosenOn($cart, null);

        if (true === $cart->getCustomer()?->isGuest()) {
            $changed = $this->guestDeliveryAddress->keepAnAddressOfTheGuest($cart);
        } else {
            $copyBefore = [$cart->getAddressDeliveryId(), $cart->getCartAddressRelatedByAddressDeliveryId()?->getAddressId()];
            // A core that tells whether the place of the copy changed answers a boolean. An
            // older one answers nothing, and the copy is compared: one rewritten in place keeps
            // its id, its source tells. Called by name: the static analysis of either core
            // would otherwise rule one branch out.
            $moved = \call_user_func([$this->shippingFacade, 'setCustomerDefaultDeliveryAddress'], $cart);
            $changed = \is_bool($moved)
                ? $moved
                : $copyBefore !== [$cart->getAddressDeliveryId(), $cart->getCartAddressRelatedByAddressDeliveryId()?->getAddressId()];
        }

        if (!$changed) {
            return;
        }

        $this->cartFacade->setDeliveryModule(new CheckoutDTO(cart: $cart, deliveryModuleId: $moduleId));
        $this->deliveryAddressId = $this->cartFacade->getDeliveryAddressId();
        $this->deliveryModuleId = $cart->getDeliveryModuleId();

        if (null === $this->deliveryModuleId) {
            // The pickup could not quote the address it now carries: it went, as a carrier
            // goes when the buyer picks an address it does not serve. The notice speaks of the
            // delivery day cleared with it: said only when there was one.
            $this->deliveryModuleOptionCode = null;
            $this->session->remove('deliveryModuleOption');

            if ($hadADeliveryDay) {
                $this->deliveryDateNotice = 'carrier_gone';
            }
        }
    }

    #[LiveListener(CheckoutEvents::SET_DELIVERY_ORDER_ADDRESS_ID)]
    public function selectDeliveryAddress(#[LiveArg] int $addressId): void
    {
        $this->applyDeliveryAddress($addressId);
        $this->stockRefusal = $this->stockHold->extend($this->cartFacade->getOrCreateFromSession());
    }

    private function applyDeliveryAddress(int $addressId): void
    {
        $this->guestCheckoutGate->assertVisible($addressId);

        $cart = $this->cartFacade->getOrCreateFromSession();
        $carrierOfTheDay = null === $this->deliveryDates->chosenOn($cart, null) ? null : $cart->getDeliveryModuleId();

        try {
            $this->cartFacade->setDeliveryAddress(new CheckoutDTO(
                cart: $cart,
                deliveryAddressId: $addressId,
            ));
        } catch (QuoteDeliveryImposedException $refusal) {
            $this->quoteDeliveryRefusal = $refusal->getMessage();
            $this->deliveryAddressId = $this->cartFacade->getDeliveryAddressId();
            $this->emit('updateNextButton');

            return;
        } catch (DestinationRestrictedException $exception) {
            // The buyer's business, not a server error: nothing was written, the step names what to remove.
            $this->restrictedProducts = array_map(static fn ($line): string => $line->label(), $exception->lines);
            $this->deliveryAddressId = $this->cartFacade->getDeliveryAddressId();
            $this->emit('updateNextButton');

            return;
        }

        $this->restrictedProducts = [];
        $this->quoteDeliveryRefusal = null;
        $this->deliveryAddressId = $this->cartFacade->getDeliveryAddressId();
        $this->deliveryDateNotice = null;

        if ($this->quoteTerms->isQuoteCart($cart)) {
            // The carrier and its postage are the quote's: an address that is the quote's changes neither.
            $this->emit('syncSummary');
            $this->emit('updateNextButton');

            return;
        }

        if (null !== $carrierOfTheDay && $this->offersModule($carrierOfTheDay)) {
            // The buyer picked a day: it stays as long as the carrier serves the new address
            // and the day is still offered. Choosing the carrier again requotes its postage
            // for that address, and takes it off if it cannot quote.
            $this->cartFacade->setDeliveryModule(new CheckoutDTO(cart: $cart, deliveryModuleId: $carrierOfTheDay));
            $this->deliveryModuleId = $cart->getDeliveryModuleId();

            if (null === $this->deliveryModuleId) {
                // The carrier could not quote the new address after all: it went, and the day with it.
                $this->deliveryDateNotice = 'carrier_gone';
            } elseif ($this->deliveryDates->dropIfNoLongerPossible($cart)) {
                $this->deliveryDateNotice = 'date_gone';
            }
        } else {
            // The carrier goes, and the postage it was priced with: the core prices the carrier the cart still had for the
            // new address, and the summary reads that column, so a carrier nobody chose would be charged.
            $cart
                ->setDeliveryModuleId(null)
                ->setPostage(null)
                ->setPostageTax('0')
                ->setPostageTaxRuleTitle(null)
                ->save();
            $this->deliveryModuleId = null;

            if (null !== $carrierOfTheDay) {
                $this->deliveryDateNotice = 'carrier_gone';
            }
        }

        $this->emit('syncSummary');
        $this->emit('updateNextButton');
    }

    private function offersModule(int $moduleId): bool
    {
        foreach ($this->getDeliveryModulesOptions() as $option) {
            if ($option['moduleId'] === $moduleId) {
                return true;
            }
        }

        return false;
    }

    #[LiveListener(CheckoutEvents::DELIVERY_DATE_CHOSEN)]
    public function forgetTheDeliveryDateNotice(): void
    {
        $this->deliveryDateNotice = null;
    }

    #[LiveListener(CheckoutEvents::SET_INVOICE_ORDER_ADDRESS_ID)]
    public function selectInvoiceAddress(#[LiveArg] ?int $addressId): void
    {
        // Null is "bill me where you ship me", and names no address to check.
        if (null !== $addressId) {
            $this->guestCheckoutGate->assertVisible($addressId);
        }

        $this->cartFacade->setInvoiceAddress(new CheckoutDTO(
            cart: $this->cartFacade->getOrCreateFromSession(),
            invoiceAddressId: $addressId,
        ));
        $this->invoiceAddressId = $this->cartFacade->getInvoiceAddressId();
        $this->stockRefusal = $this->stockHold->extend($this->cartFacade->getOrCreateFromSession());

        $this->emit('syncSummary');
    }
}
