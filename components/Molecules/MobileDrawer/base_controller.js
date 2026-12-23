import { Controller } from "@hotwired/stimulus";
import { syncBodyLock } from "page_lock";

const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

// How long after the last resize event the sheet animates again, in milliseconds.
const RESIZE_SETTLE_DELAY = 200;

// Never made inert: the veil has to take the click that closes the drawer.
const LEFT_ALONE = ".MobileDrawer-overlay, script, style, template, link";

/**
 * A bottom sheet below its breakpoint, plain inline content past it (Base.css). While open as a
 * sheet it is a modal dialog: role and name, the rest of the page inert, focus inside it,
 * Escape closes it and the focus goes back to what opened it. Past the breakpoint none of that
 * applies, and an open sheet closes when the viewport crosses it.
 *
 * The panel is rendered by the server, inside a LiveComponent for some hosts: the controller
 * only adds attributes the server never renders, and takes off only what it added.
 */
export default class extends Controller {
  static targets = ["drawer"];

  initialize() {
    this.onResize = this.onResize.bind(this);
    this.onKeydown = this.onKeydown.bind(this);
    this.closeBeforeCache = this.closeBeforeCache.bind(this);
    this.inerted = [];
    this.addedAttributes = [];
  }

  connect() {
    window.addEventListener("resize", this.onResize);
    document.addEventListener("turbo:before-cache", this.closeBeforeCache);
  }

  disconnect() {
    clearTimeout(this.resizeTimer);
    window.removeEventListener("resize", this.onResize);
    document.removeEventListener("turbo:before-cache", this.closeBeforeCache);
    document.removeEventListener("keydown", this.onKeydown, { capture: true });
    // A panel reconnected later must not come back open without its dialog semantics.
    this.drawerTarget.classList.remove("is-open");
    this.release();
    syncBodyLock();
  }

  // Closing keeps the default of the event: in FilterSelect, the click that picks an option
  // bubbles up to the trigger, and preventing it would undo the choice.
  toggle(event) {
    if (this.isOpen()) {
      this.close();

      return;
    }

    this.open(event);
  }

  open(event) {
    // A consumer may hide this instance above a breakpoint (FilterSelect's mobile drawer, replaced
    // by its own dropdown) while its trigger stays wired to this action.
    if (this.isStatic() || getComputedStyle(this.drawerTarget).display === "none") {
      return;
    }

    // Bound to keydown.space too by some triggers: the default would scroll the page.
    event?.preventDefault();

    // Kept from the event, not from document.activeElement: Safari does not focus a clicked
    // button, so the active element is the body. Molecules/MobileDrawer/open_controller.js passes
    // its own event on.
    this.trigger = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;

    this.drawerTarget.classList.add("is-open");
    this.capture();
    syncBodyLock();
    // In the capture phase, so that it runs before the header's own Escape listener, which then
    // sees the event handled (Layouts/Header/base_controller.js).
    document.addEventListener("keydown", this.onKeydown, { capture: true });

    const firstControl =
      this.drawerTarget.querySelector(".MobileDrawer-close") ?? this.drawerTarget.querySelector(FOCUSABLE);

    (firstControl ?? this.drawerTarget).focus({ preventScroll: true });
  }

  close() {
    if (!this.isOpen()) {
      return;
    }

    // Inside, or nowhere: a click on the veil leaves the focus on the body or on an ancestor.
    const active = document.activeElement;
    const focusWasInside =
      !active || active === document.body || active.contains(this.drawerTarget) || this.drawerTarget.contains(active);

    this.drawerTarget.classList.remove("is-open");
    document.removeEventListener("keydown", this.onKeydown, { capture: true });
    this.release();
    syncBodyLock();

    if (focusWasInside && this.trigger?.isConnected) {
      this.trigger.focus({ preventScroll: true });
    }

    this.trigger = null;
  }

  // Turbo clones the page for its cache one task after this event (Turbo 8: setTimeout 0), before
  // the controller disconnects: an open sheet would come back from the history with the page
  // inert and locked. The scroll event has Turbo read the position again once the lock has given
  // it back to the window.
  closeBeforeCache() {
    if (!this.isOpen()) {
      return;
    }

    this.trigger = null;
    this.close();
    window.dispatchEvent(new Event("scroll"));
  }

  onKeydown(event) {
    if (event.key === "Escape" && !event.defaultPrevented) {
      event.preventDefault();
      this.close();
    }
  }

  // The resize steps run before the style update of the frame, so the class lands in time to
  // cancel the transition the breakpoint would start (Base.css `.is-resizing`).
  onResize() {
    this.drawerTarget.classList.add("is-resizing");
    clearTimeout(this.resizeTimer);
    this.resizeTimer = setTimeout(() => this.drawerTarget.classList.remove("is-resizing"), RESIZE_SETTLE_DELAY);

    if (this.isOpen() && this.isStatic()) {
      this.close();
    }
  }

  /**
   * Called by a LiveComponent host after it re-renders (Layouts/ProductListing): nodes it added
   * next to the open sheet are made inert too. Nothing else needs it: the attributes added here
   * survive a re-render.
   */
  resync() {
    if (this.isOpen()) {
      this.inertSiblings();
    }
  }

  // Former name of resync(), for a child theme that still calls it.
  syncInertness() {
    this.resync();
  }

  isOpen() {
    return this.drawerTarget.classList.contains("is-open");
  }

  // Past its static breakpoint (Base.css `all: revert`, staticFrom="md"|"lg") the drawer is no
  // longer fixed. Read from the CSS rather than duplicating the breakpoint here.
  isStatic() {
    return getComputedStyle(this.drawerTarget).position !== "fixed";
  }

  capture() {
    const drawer = this.drawerTarget;
    const name = drawer.dataset.drawerLabelledby
      ? ["aria-labelledby", drawer.dataset.drawerLabelledby]
      : drawer.dataset.drawerLabel
        ? ["aria-label", drawer.dataset.drawerLabel]
        : null;

    // A click on a part of the sheet that takes no focus focuses the sheet itself, as in a
    // <dialog>, instead of the nearest focusable ancestor outside it.
    [["role", "dialog"], ["aria-modal", "true"], ["tabindex", "-1"], ...(name ? [name] : [])].forEach(
      ([attribute, value]) => {
        if (!drawer.hasAttribute(attribute)) {
          drawer.setAttribute(attribute, value);
          this.addedAttributes.push(attribute);
        }
      },
    );

    // A child theme may still render the former template, inert on the panel itself.
    if (drawer.inert) {
      drawer.inert = false;
      this.wasInert = true;
    }

    this.inertSiblings();
  }

  // Everything around the sheet, up to the body, so nothing outside it is reachable. What was
  // already inert (the header makes its bar inert on its own) is left as it is, and so is the
  // veil, which must keep its click.
  inertSiblings() {
    for (let node = this.drawerTarget; node.parentElement && node !== document.body; node = node.parentElement) {
      for (const sibling of node.parentElement.children) {
        if (sibling === node || sibling.inert || sibling.matches(LEFT_ALONE)) {
          continue;
        }

        sibling.inert = true;
        this.inerted.push(sibling);
      }
    }
  }

  release() {
    this.inerted.forEach((element) => {
      element.inert = false;
    });
    this.inerted = [];
    this.addedAttributes.forEach((attribute) => this.drawerTarget.removeAttribute(attribute));
    this.addedAttributes = [];

    if (this.wasInert) {
      this.drawerTarget.inert = true;
      this.wasInert = false;
    }
  }
}
