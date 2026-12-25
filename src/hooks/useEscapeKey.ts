import { useEffect, useRef } from 'react';

// Stack of open dialogs: Escape closes only the topmost one, so a
// nested modal (e.g. Void inside Invoice Lookup) does not also close
// the modal underneath it.
const dialogStack: symbol[] = [];

/**
 * Close a modal/dialog with the Escape key (keyboard users had no way
 * out of most modals except tabbing to the X button). Pass
 * `enabled=false` while the modal is closed.
 */
export function useEscapeKey(onClose: () => void, enabled = true): void {
  const idRef = useRef<symbol | null>(null);
  if (idRef.current === null) idRef.current = Symbol('dialog');
  const closeRef = useRef(onClose);
  closeRef.current = onClose;

  useEffect(() => {
    if (!enabled) return;
    const id = idRef.current as symbol;
    dialogStack.push(id);
    const handler = (e: KeyboardEvent) => {
      if (e.key === 'Escape' && dialogStack[dialogStack.length - 1] === id) {
        closeRef.current();
      }
    };
    window.addEventListener('keydown', handler);
    return () => {
      window.removeEventListener('keydown', handler);
      const idx = dialogStack.indexOf(id);
      if (idx !== -1) dialogStack.splice(idx, 1);
    };
  }, [enabled]);
}
