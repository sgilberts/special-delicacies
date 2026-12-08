import { createRealtime, type Realtime } from './realtime';
import { customerToken } from './customerProfile';

function getToken(): string {
  return customerToken() ?? '';
}

/**
 * A second realtime client, authenticated with the customer token.
 *
 * The staff client in `lib/echo.ts` always sends the staff bearer token, and a
 * browser can hold a staff session and a customer session at the same time.
 * Customer account channels therefore use their own socket so a private channel
 * authorises as the customer it belongs to, never as the signed-in staff member.
 */
let instance: Realtime | null = null;

/** The customer realtime client, created on first use. */
export function getCustomerEcho(): Realtime {
  instance ??= createRealtime(getToken);
  return instance;
}

/** Close the customer socket and forget it (used on sign-out). */
export function resetCustomerEcho(): void {
  if (!instance) return;
  try {
    instance.disconnect();
  } catch {
    // A socket that never connected needs no teardown.
  }
  instance = null;
}

/** Convenience client for hooks that always subscribe as the signed-in customer. */
const customerEcho = getCustomerEcho();

export default customerEcho;
