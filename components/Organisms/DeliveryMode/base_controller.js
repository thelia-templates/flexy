import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/**
 * Marks the delivery card the buyer chooses on the click (mouse, space bar or enter key), and only
 * the server takes the mark off. Waiting for the server to mark it is two round trips: the step
 * writes the carrier on the cart, then each card reads the cart again; seconds on a busy shop.
 *
 * The mark is the `selected` class on the root of the card, the root of its live component: only
 * a render of the card itself puts its server classes back there. A render of the card is the
 * answer to the last choice when it carries the number of that choice, which the step hands back
 * with DELIVERY_MODULE_OPTION_SAVED or _REFUSED: that answer is the server's word, a refusal
 * included. A render that comes before it was asked before the last choice was written, and the
 * mark of that choice is put back over it, in the same task, before the page is painted.
 */

// Shared by every card of the page: the last choice of the buyer, numbered, and the cards.
const choice = { number: 0, card: null };
const cards = new Set();

/* stimulusFetch: 'lazy' */
export default class extends Controller {
  initialize() {
    this.stamp = this.stamp.bind(this);
    this.settle = this.settle.bind(this);
    this.ready = getComponent(this.element).then((component) => {
      this.component = component;
    });
  }

  async connect() {
    this.disconnected = false;
    // A card drawn after the last choice was drawn from the cart: it owes that choice nothing.
    this.answered = choice.number;
    cards.add(this);

    await this.ready;

    // Same guard as the other controllers waiting for their component: Stimulus keeps the
    // instance across a disconnect, and a subscription made after it would never be dropped.
    if (this.disconnected) {
      return;
    }

    this.component.on('request:started', this.stamp);
    this.component.on('render:finished', this.settle);
  }

  disconnect() {
    this.disconnected = true;
    cards.delete(this);
    this.component?.off('request:started', this.stamp);
    this.component?.off('render:finished', this.settle);
  }

  /**
   * The radio keeps `live#emit` and its parameters (the tests of the shop find it by them): a click
   * made before this lazy controller arrived still reaches the step that way, marked once the step
   * answered. Once the controller is there, it sends the choice with the same parameters and its
   * number, and `live#emit`, after it on the radio, is not run.
   */
  choose(event) {
    event.stopImmediatePropagation();
    const { dataset } = event.currentTarget;
    choice.number += 1;
    choice.card = this.element;
    cards.forEach((card) => card.mark());

    const number = choice.number;
    const args = { optionCode: dataset.liveOptionCodeParam, moduleId: Number(dataset.liveModuleIdParam), choice: number };
    this.ready.then(() => this.component.emit(dataset.liveEventParam, args));
  }

  mark() {
    this.element.classList.toggle('selected', this.element === choice.card);
    this.announce();
  }

  /** A screen reader is told what the mark shows: set by a script, the attribute outlives a render of the card. */
  announce() {
    this.element.querySelector('.RadioButton')?.setAttribute('aria-checked', String(this.element.classList.contains('selected')));
  }

  /** The choice the request of the card answers, read from the events it carries. */
  stamp({ actions }) {
    this.answering = actions.some(({ args }) => args?.choice === choice.number) ? choice.number : null;
  }

  settle() {
    if (this.answering === choice.number) {
      this.answered = choice.number;
    }

    if (this.answered !== choice.number) {
      this.mark();
    }

    this.announce();
  }
}
