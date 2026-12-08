import { createRealtime } from './realtime';

function getToken(): string {
  try {
    return sessionStorage.getItem('special_delicacies_customer_token') ?? '';
  } catch {
    return '';
  }
}

/**
 * The customer's own realtime connection. It authorises with the customer token
 * and may only subscribe to `customer.{id}` channels the backend authorises for
 * that signed-in customer.
 */
const customerEcho = createRealtime(getToken);

export default customerEcho;
