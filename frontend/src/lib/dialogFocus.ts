/**
 * Keyboard focus for a modal dialog.
 *
 * A dialog keeps focus on its own controls: Tab from the container enters the
 * first control, the last control wraps to the first, and Shift+Tab wraps the
 * other way. The selector is the standard tabbable set; elements hidden with
 * `display: none` are filtered out by the caller.
 */
export const FOCUSABLE_SELECTOR = [
  "a[href]",
  "button:not([disabled])",
  "textarea:not([disabled])",
  "input:not([disabled])",
  "select:not([disabled])",
  '[tabindex]:not([tabindex="-1"])',
].join(",");

/** Index of the control Tab should move to; -1 when the dialog has none. */
export function nextFocusIndex(count: number, current: number, backwards: boolean): number {
  if (count <= 0) return -1;
  if (current < 0 || current >= count) return backwards ? count - 1 : 0;
  return (current + (backwards ? -1 : 1) + count) % count;
}
