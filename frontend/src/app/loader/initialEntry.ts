/**
 * True until the first screen of this document has been prepared and shown.
 *
 * Ordinary SPA navigation keeps the quiet route feedback; only the initial
 * document entry uses the full branded loader, so moving between tabs never
 * flashes a full-screen cover again.
 */
let initialEntryActive = true;

export function isInitialEntry(): boolean {
  return initialEntryActive;
}

export function markInitialEntryComplete(): void {
  initialEntryActive = false;
}
