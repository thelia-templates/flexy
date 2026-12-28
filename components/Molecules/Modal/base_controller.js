import { Controller } from "@hotwired/stimulus";
import { bindModalDialog } from "modal_dialog";

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static targets = ["confirm"];
  static values = { closeOnBackdrop: Boolean };

  // Page lock, closing before the Turbo cache and closing on the backdrop: assets/scripts/modal_dialog.js.
  connect() {
    this.unbind = bindModalDialog(this.element, { closeOnBackdrop: () => this.closeOnBackdropValue });
  }

  disconnect() {
    this.unbind();
  }

  open() {
    this.element.showModal();
  }

  close() {
    this.element.close();
  }
}
