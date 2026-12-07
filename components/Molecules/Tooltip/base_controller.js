import { Controller } from "@hotwired/stimulus";

const OPEN = "Tooltip-text--show";
const TRIGGER = '[data-action*="Molecules--Tooltip--base#toggle"]';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ["text"];

  // The trigger is the element of the content that toggles the tooltip; the close button of the bubble is not one.
  connect() {
    this.trigger = [...this.element.querySelectorAll(TRIGGER)].find((element) => !this.textTarget.contains(element)) ?? null;
    this.expand(false);
  }

  toggle() {
    this.show(!this.textTarget.classList.contains(OPEN));
  }

  // Escape dismisses an open tooltip without moving the pointer or the focus elsewhere (WCAG 1.4.13); a closed one lets
  // the key through, to a dialog around it for instance.
  close(event) {
    if (!this.textTarget.classList.contains(OPEN)) {
      return;
    }

    event.preventDefault();
    event.stopPropagation();
    this.show(false);
  }

  show(open) {
    this.textTarget.classList.toggle(OPEN, open);
    this.expand(open);

    // Closed from its own button or with Escape inside, the bubble would leave the focus on a hidden element.
    if (!open && this.textTarget.contains(document.activeElement)) {
      this.trigger?.focus();
    }
  }

  expand(open) {
    if (this.trigger?.matches('button, [role="button"]')) {
      this.trigger.setAttribute("aria-expanded", String(open));
    }
  }
}
