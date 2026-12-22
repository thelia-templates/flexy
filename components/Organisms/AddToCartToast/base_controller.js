import { Controller } from "@hotwired/stimulus";
import { getComponent } from "@symfony/ux-live-component";
import { bindModalDialog } from "modal_dialog";
import { isModal } from "page_lock";

// --breakpoint-sm of assets/styles/variables.css: below it the confirmation is a modal sheet.
const SMALL_SCREEN = "(width < 40rem)";

/**
 * Opens the confirmation the LiveComponent renders once a product is added (openValue), and
 * tells the server when the visitor closes it.
 *
 * - Below sm, showModal(): veil, page locked, focus on the message. From sm, the open attribute
 *   alone: a card that takes neither the focus nor the page, announced by the live region.
 * - Crossing sm while open closes it and opens it again in the other mode.
 * - Every way of closing it (cross, "Continue shopping", Escape, the veil) ends in the close
 *   event, which sends closeToast once. The event is queued, so it is judged on the state it
 *   finds: nothing is sent when the dialog is open again (crossing sm), when the server already
 *   has it closed (re-render), or when the page is leaving (Turbo cache).
 * - Opened only after a render: on connect, an openValue left true by a page restored from the
 *   Turbo cache must not bring it back.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ["dialog", "message", "announcement"];
  static values = { open: Boolean };

  initialize() {
    this.media = window.matchMedia(SMALL_SCREEN);
  }

  async connect() {
    this.leaving = false;
    this.dialogTarget.addEventListener("close", this.onClose);
    document.addEventListener("turbo:before-cache", this.onBeforeCache);
    this.unbind = bindModalDialog(this.dialogTarget, { closeOnBackdrop: () => true });

    // Without the live controller (it never loaded, or this one left first), the confirmation
    // cannot open: give up quietly rather than keep a hook on a dead element.
    try {
      this.component = await getComponent(this.element);
    } catch {
      return;
    }

    if (!this.element.isConnected) {
      return;
    }

    this.component.on("render:finished", this.sync);
  }

  disconnect() {
    this.component?.off("render:finished", this.sync);
    this.dialogTarget.removeEventListener("close", this.onClose);
    document.removeEventListener("turbo:before-cache", this.onBeforeCache);
    this.media.removeEventListener("change", this.onModeChange);
    this.unbind();
  }

  close() {
    this.dialogTarget.close();
  }

  // Read rather than observed: Stimulus never fires `openValueChanged` for a mixed-case identifier.
  // A field property, not a method: `on` and `off` must be handed the same reference.
  sync = () => {
    if (!this.openValue) {
      this.closeHere();

      return;
    }

    if (this.dialogTarget.open) {
      // Another product added while it is open: its content changed in place.
      this.present();

      return;
    }

    this.show();
  };

  show() {
    if (this.media.matches) {
      this.dialogTarget.showModal();
    } else {
      this.dialogTarget.setAttribute("open", "");
    }

    this.media.addEventListener("change", this.onModeChange);
    this.present();
  }

  present() {
    if (isModal(this.dialogTarget)) {
      this.messageTarget.focus({ preventScroll: true });

      return;
    }

    // Emptied first, so that the same sentence twice in a row is announced twice.
    this.announcementTarget.textContent = "";
    setTimeout(() => {
      this.announcementTarget.textContent = this.messageTarget.textContent.trim();
    }, 100);
  }

  closeHere() {
    if (this.dialogTarget.open) {
      this.dialogTarget.close();
    }
  }

  onModeChange = () => {
    this.closeHere();
    this.show();
  };

  onBeforeCache = () => {
    this.leaving = true;
  };

  onClose = () => {
    if (this.dialogTarget.open) {
      return;
    }

    this.media.removeEventListener("change", this.onModeChange);

    if (this.leaving || !this.openValue) {
      return;
    }

    this.component?.action("closeToast");
  };
}
