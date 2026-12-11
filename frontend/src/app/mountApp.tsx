import type { ReactNode } from "react";
import { createRoot, type Root } from "react-dom/client";

let root: Root | null = null;
let tree: ReactNode = null;

/**
 * Mounts the application into a container this module owns.
 *
 * A fresh `<div id="root">` is created on every mount instead of reusing the
 * existing one: after an external agent has edited the page, the old container
 * can hold leftover markup React no longer knows about, and mounting into it
 * would render the app next to that debris.
 */
export function mountApp(element: ReactNode): void {
  tree = element;

  const existing = document.getElementById("root");
  const host = existing ?? document.body.appendChild(document.createElement("div"));

  const container = document.createElement("div");
  container.id = "root";
  host.replaceWith(container);

  root = createRoot(container);
  root.render(element);
}

/**
 * Rebuilds the whole application tree without reloading the document.
 *
 * This is the recovery for the one failure React cannot repair in place: when
 * React's record of the document no longer matches the page (a node it owns was
 * moved or removed by the browser), re-rendering the same tree fails again. A
 * brand-new container and root discard the broken tree completely, so the
 * visitor gets a working page instead of a reload loop or a blank screen.
 */
export function remountApp(): void {
  if (!tree) return;
  try {
    root?.unmount();
  } catch {
    // The previous tree is already broken; abandoning it is the point.
  }
  root = null;
  mountApp(tree);
}
