/**
 * The page lock, shared by every controller that opens a full-screen panel.
 *
 * Locking moves the scroll from the viewport to the body, so the position is carried across
 * by hand or the page jumps to the top.
 */

const LOCK_CLASS = "locked";

// A panel that covers the page while open carries data-page-lock, and its CSS sets
// `--page-lock: 1` at the widths where it covers the page: the same markup is often a
// full-screen overlay below a breakpoint and in-flow above it, where the page must stay
// scrollable. The property is registered as not inherited in app.css, so a panel nested in a
// covering one does not lock on its own. A panel with the marker but without the property in
// its CSS never locks.
const PANEL_SELECTOR = "[data-page-lock].is-open";

// The former criterion, for the panels of a child theme that overrides these templates without
// the marker. Obsolete: it goes once child themes have had a release to add data-page-lock.
const LEGACY_SELECTOR = ".MobileDrawer.is-open, .Header-menu.is-open, .MobilePanel.is-open, .Modal[open]";

function coversThePage(panel) {
  return getComputedStyle(panel).getPropertyValue("--page-lock").trim() === "1";
}

// A dialog opened with showModal() locks; one shown by its open attribute (a non-modal card)
// does not. :modal is tested element by element and never put in a querySelectorAll list: on a
// browser without it the whole list would throw. Without it, a modal dialog is the one the UA
// fixes in the top layer.
export function isModal(dialog) {
  try {
    return dialog.matches(":modal");
  } catch {
    return getComputedStyle(dialog).position === "fixed";
  }
}

function isFixed(element) {
  return getComputedStyle(element).position === "fixed";
}

/**
 * Derived from what is open, so any number of writers may call this in any order. Anything
 * that adds or removes the is-open class of a panel has to call this right after, including
 * from a Stimulus disconnect() or after a LiveComponent re-render. A dialog does it through
 * assets/scripts/modal_dialog.js.
 */
export function syncBodyLock() {
  const shouldLock =
    [...document.querySelectorAll(PANEL_SELECTOR)].some(coversThePage) ||
    [...document.querySelectorAll("dialog[open]")].some(isModal) ||
    [...document.querySelectorAll(LEGACY_SELECTOR)].some(isFixed);

  // Without this, a second call while already locked would read window.scrollY — which is 0
  // once the body is capped — and overwrite the body scroll position with it.
  if (shouldLock === document.body.classList.contains(LOCK_CLASS)) {
    return;
  }

  if (shouldLock) {
    // Read before the class lands: afterwards the body is the scroller and this reads 0.
    const scrollTop = window.scrollY;
    document.body.classList.add(LOCK_CLASS);
    document.body.scrollTop = scrollTop;

    return;
  }

  const scrollTop = document.body.scrollTop;
  document.body.classList.remove(LOCK_CLASS);
  window.scrollTo(0, scrollTop);
}

// Crossing a breakpoint with a panel open may turn it from a cover into in-flow content, or
// back: the lock follows, once per frame.
let resizeFrame = 0;

window.addEventListener("resize", () => {
  cancelAnimationFrame(resizeFrame);
  resizeFrame = requestAnimationFrame(syncBodyLock);
});
