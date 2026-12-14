import { Controller } from "@hotwired/stimulus";

// The dialog carries Molecules--Modal--base; CSS matches attribute names
// case-insensitively in HTML documents, so the lowercase form is safe here.
const CONFIRM_SELECTOR = '[data-molecules--modal--base-target~="confirm"]';

// Not lazy: a click on "Delete" or "Set as default" that comes before a lazily fetched controller is connected
// has no action bound and is lost. LazyControllersTest keeps it in the start-up graph.
export default class extends Controller {
  openModal(event) {
    const trigger = event.currentTarget;
    const dialog = document.getElementById(trigger.dataset.modal);

    if (!dialog) {
      return;
    }

    // The confirm target is a POST form: point it at the action carried by the trigger.
    const confirm = dialog.querySelector(CONFIRM_SELECTOR);

    if (confirm) {
      confirm.action = trigger.dataset.confirm;
    }

    dialog.showModal();
  }
}
