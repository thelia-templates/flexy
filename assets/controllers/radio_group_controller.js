import { Controller } from "@hotwired/stimulus";

const STEPS = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 };

/* stimulusFetch: 'lazy' */
// The arrow keys of a group of radios drawn as buttons (Molecules:RadioButton). They move the focus
// and choose nothing: a choice is written on the cart, so it takes the space bar or the enter key.
// Each radio stays in the tab order, which is how the group is used until this script is there.
export default class extends Controller {
  connect() {
    this.move = this.move.bind(this);
    this.element.addEventListener("keydown", this.move);
  }

  disconnect() {
    this.element.removeEventListener("keydown", this.move);
  }

  move(event) {
    const step = STEPS[event.key];

    // A group can hold another one (the relay points of a carrier), and radios that are form inputs.
    if (!step || !this.owns(event.target)) {
      return;
    }

    const radios = [...this.element.querySelectorAll('[role="radio"]')].filter((radio) => this.owns(radio));

    event.preventDefault();
    radios[(radios.indexOf(event.target) + step + radios.length) % radios.length].focus();
  }

  owns(element) {
    return element.getAttribute("role") === "radio" && element.closest('[role="radiogroup"]') === this.element;
  }
}
