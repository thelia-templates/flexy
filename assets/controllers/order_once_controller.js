import { Controller } from "@hotwired/stimulus";

// How long the button waits for the next page before it can be used again: a buyer who stops the
// loading stays on this one.
const RELEASE_AFTER = 30000;

/* stimulusFetch: 'lazy' */
// Sends the order once: the first click follows the link, the next ones do nothing while the page
// says the order is on its way. Without this script the link works as any link, and the server gives
// a second request the answer of the first.
export default class extends Controller {
  static targets = ["button", "status"];

  static values = { message: String };

  connect() {
    this.release = this.release.bind(this);
    // Back from the payment page, the browser may show this one as it was left.
    window.addEventListener("pageshow", this.release);
    this.release();
  }

  disconnect() {
    window.removeEventListener("pageshow", this.release);
    this.release();
  }

  send(event) {
    if (this.sent) {
      event.preventDefault();

      return;
    }

    // Opened in another tab: this page stays.
    if (event.ctrlKey || event.metaKey || event.shiftKey) {
      return;
    }

    this.sent = true;
    this.timer = setTimeout(this.release, RELEASE_AFTER);
    this.buttonTarget.setAttribute("aria-busy", "true");
    this.buttonTarget.setAttribute("aria-disabled", "true");
    this.statusTarget.textContent = this.messageValue;
  }

  release() {
    clearTimeout(this.timer);
    this.sent = false;

    if (this.hasButtonTarget) {
      this.buttonTarget.removeAttribute("aria-busy");
      this.buttonTarget.removeAttribute("aria-disabled");
    }

    if (this.hasStatusTarget) {
      this.statusTarget.textContent = "";
    }
  }
}
