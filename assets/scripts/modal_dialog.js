/**
 * What every native <dialog> opened with showModal() shares, whichever component renders it.
 *
 * - The page lock follows its open attribute. A MutationObserver also sees a showModal()
 *   called from elsewhere, Escape and method="dialog" buttons.
 * - It closes before Turbo caches the page. Turbo clones the page one task after
 *   turbo:before-cache (Turbo 8: setTimeout 0): a dialog still open then would come back from
 *   the history open outside the top layer. Once the lock has moved the scroll to the body,
 *   Turbo would also record 0 for the history entry: the scroll event has it read the real
 *   position again once unlocked.
 * - Optionally, a click on its backdrop closes it. A click in its padding targets the dialog
 *   too, hence the comparison with its box; and the press has to start on the backdrop, or a
 *   text selection released outside would close it. closedby="any" is not used: Safari
 *   ignores it.
 */
import { syncBodyLock } from "page_lock";

/**
 * Binds the shared behaviour to one dialog and returns what unbinds it, for the disconnect()
 * of its controller. closeOnBackdrop is read at each click, so a Stimulus value can drive it.
 */
export function bindModalDialog(dialog, { closeOnBackdrop = () => false } = {}) {
  const observer = new MutationObserver(syncBodyLock);
  let pressedOnBackdrop = false;

  const isOnBackdrop = (event) => {
    if (event.target !== dialog) {
      return false;
    }

    const box = dialog.getBoundingClientRect();

    return (
      event.clientX < box.left ||
      event.clientX > box.right ||
      event.clientY < box.top ||
      event.clientY > box.bottom
    );
  };

  const onPointerDown = (event) => {
    pressedOnBackdrop = event.button === 0 && isOnBackdrop(event);
  };

  const onClick = (event) => {
    if (closeOnBackdrop() && pressedOnBackdrop && isOnBackdrop(event)) {
      dialog.close();
    }

    pressedOnBackdrop = false;
  };

  const closeBeforeCache = () => {
    if (!dialog.open) {
      return;
    }

    dialog.close();
    syncBodyLock();
    window.dispatchEvent(new Event("scroll"));
  };

  observer.observe(dialog, { attributeFilter: ["open"] });
  document.addEventListener("turbo:before-cache", closeBeforeCache);
  dialog.addEventListener("pointerdown", onPointerDown);
  dialog.addEventListener("click", onClick);
  // Controllers load lazily: the dialog may already be open.
  syncBodyLock();

  return () => {
    observer.disconnect();
    document.removeEventListener("turbo:before-cache", closeBeforeCache);
    dialog.removeEventListener("pointerdown", onPointerDown);
    dialog.removeEventListener("click", onClick);
    syncBodyLock();
  };
}
