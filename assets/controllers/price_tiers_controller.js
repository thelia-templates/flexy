/* stimulusFetch: 'lazy' */
import { Controller } from "@hotwired/stimulus";
import { getComponent } from "@symfony/ux-live-component";

// Makes the price of a product sheet follow the quantity typed: the amount of the tier in force
// is shown and that tier is marked in the table, from the tiers the block already printed. No
// request is made, and the quantity field is only read: its own minimum, maximum and step stay in
// charge of what can be bought. What is shown is a hint, the cart prices the line.
export default class extends Controller {
  static targets = ["amount", "tier", "status", "original"];

  static values = { quantityField: String, baseAmount: String, activeLabel: String, announcement: String };

  connect() {
    this.form = this.element.closest("form");
    this.onQuantityChange = (event) => {
      if (event.target && event.target.name === this.quantityFieldValue) {
        this.refresh(true);
      }
    };
    // The live component draws the block again with the amounts of the server: say it again.
    this.liveElement = this.element.closest("[data-controller~='live']");
    this.onRender = () => this.refresh();
    this.disconnected = false;

    if (this.form) {
      this.form.addEventListener("input", this.onQuantityChange);
      this.form.addEventListener("change", this.onQuantityChange);
    }

    this.refresh();

    // On the component object, not the DOM: the package dispatches no live:render event.
    if (this.liveElement) {
      getComponent(this.liveElement).then((component) => {
        if (this.disconnected) {
          return;
        }

        this.component = component;
        component.on("render:finished", this.onRender);
      });
    }
  }

  disconnect() {
    if (this.form) {
      this.form.removeEventListener("input", this.onQuantityChange);
      this.form.removeEventListener("change", this.onQuantityChange);
    }

    this.disconnected = true;
    this.component?.off("render:finished", this.onRender);
    this.component = null;
  }

  // `announce`: the amount changed because the buyer typed, so a screen reader is told. Drawing the page again
  // or connecting says nothing: the amount was not asked for.
  refresh(announce = false) {
    const quantity = this.quantity();
    let active = null;

    // The tier in force is the one with the largest minimum the quantity reaches.
    for (const tier of this.tierTargets) {
      const minimum = Number(tier.dataset.minQuantity);

      if (quantity !== null && quantity >= minimum && (active === null || minimum > Number(active.dataset.minQuantity))) {
        active = tier;
      }
    }

    // The row in force is told in words as well as in bold: the label is text, read as the row is.
    for (const tier of this.tierTargets) {
      const isActive = tier === active;
      const label = tier.querySelector("[data-price-tiers-label]");

      tier.dataset.active = isActive ? "true" : "false";

      if (isActive && !label) {
        const text = document.createElement("span");

        text.dataset.priceTiersLabel = "";
        text.className = "PriceBlock-tierActive";
        text.textContent = ` ${this.activeLabelValue}`;
        tier.append(text);
      } else if (!isActive && label) {
        label.remove();
      }
    }

    const amount = active ? active.dataset.amount : this.baseAmountValue;

    if (this.hasAmountTarget) {
      this.amountTarget.textContent = amount;
    }

    this.followReferencePrice(active);
    this.followOriginalPrice(active);

    if (announce && this.hasStatusTarget && amount !== this.announced) {
      this.statusTarget.textContent = this.announcementValue.replace("{price}", amount);
    }

    this.announced = amount;
  }

  // The price per unit of measure is the one of the price charged: the form holds a text for each tier,
  // worked out by the server, and the text printed first comes back below the first tier.
  followReferencePrice(active) {
    const reference = this.form ? this.form.querySelector("[data-price-tiers-reference]") : null;

    if (!reference) {
      return;
    }

    let texts = {};

    try {
      texts = JSON.parse(reference.dataset.textByMinimumQuantity || "{}");
    } catch {
      texts = {};
    }

    const text = (active && texts[`from${active.dataset.minQuantity}`]) || reference.dataset.baseText;

    if (text && reference.textContent.trim() !== text) {
      reference.textContent = text;
    }
  }

  // The struck price stays the catalog's; it goes away once it is no higher than the price charged.
  followOriginalPrice(active) {
    if (!this.hasOriginalTarget) {
      return;
    }

    const charged = active ? Number(active.dataset.amountNumber) : NaN;
    const original = Number(this.originalTarget.dataset.originalAmount);

    const gone = !Number.isNaN(charged) && !Number.isNaN(original) && original <= charged;

    this.originalTarget.style.display = gone ? "none" : "";
  }

  // The quantity the field holds, brought within its own bounds without rewriting it; null when empty.
  quantity() {
    const field = this.form ? this.form.elements[this.quantityFieldValue] : null;

    if (!field || typeof field.value !== "string") {
      return null;
    }

    const quantity = parseFloat(field.value.trim().replace(",", "."));

    if (Number.isNaN(quantity)) {
      return null;
    }

    const minimum = parseFloat(field.min);
    const maximum = parseFloat(field.max);
    let bounded = quantity;

    if (!Number.isNaN(minimum) && bounded < minimum) {
      bounded = minimum;
    }

    if (!Number.isNaN(maximum) && bounded > maximum) {
      bounded = maximum;
    }

    return bounded;
  }
}
