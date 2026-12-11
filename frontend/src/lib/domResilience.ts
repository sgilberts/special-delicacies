/**
 * Keeps the application rendered when something outside React edits the page.
 *
 * Browser translation, extensions and password managers move or remove nodes
 * React owns. React then asks the DOM to remove or insert a node that is no
 * longer where it left it, and the browser throws `NotFoundError` — shown as
 * "The object can not be found here." in Safari/Firefox and "The node to be
 * removed is not a child of this node" in Chrome. That exception unmounts the
 * whole tree, which is what leaves a blank page (or a recovery card) after a
 * reload, on every reload, because the same edit happens again.
 *
 * Both operations only need their effect:
 *  - removing a node that is already detached has already happened, so it is
 *    success rather than an error;
 *  - inserting before a reference that is no longer a child of the parent
 *    still has a valid meaning: put the node inside that parent.
 *
 * Treating exactly those two cases as success lets React keep working on a
 * document another actor has edited, instead of crashing the whole screen.
 * Every other DOM error still propagates, so real defects stay visible.
 */

const INSTALLED_KEY = "__sdDomResilienceInstalled";
const WARNED_KEY = "__sdDomResilienceWarned";

type ResilienceWindow = Window & {
  [INSTALLED_KEY]?: boolean;
  [WARNED_KEY]?: boolean;
};

function warnOnce(child: Node): void {
  const scope = window as ResilienceWindow;
  if (scope[WARNED_KEY]) return;
  scope[WARNED_KEY] = true;
  console.warn(
    "[dom] A node React owned was changed by the browser or an extension; the change was tolerated instead of crashing the page.",
    child,
  );
}

export function installDomResilience(): void {
  if (typeof window === "undefined" || typeof Node === "undefined") return;
  const scope = window as ResilienceWindow;
  if (scope[INSTALLED_KEY]) return;
  scope[INSTALLED_KEY] = true;

  const nativeRemoveChild = Node.prototype.removeChild;
  Node.prototype.removeChild = function removeChild<T extends Node>(this: Node, child: T): T {
    if (!child || child.parentNode !== this) {
      if (child) warnOnce(child);
      return child;
    }
    return nativeRemoveChild.call(this, child) as T;
  };

  const nativeInsertBefore = Node.prototype.insertBefore;
  Node.prototype.insertBefore = function insertBefore<T extends Node>(
    this: Node,
    node: T,
    reference: Node | null,
  ): T {
    if (reference && reference.parentNode !== this) {
      warnOnce(reference);
      return this.appendChild(node);
    }
    return nativeInsertBefore.call(this, node, reference) as T;
  };
}
