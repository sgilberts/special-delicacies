import customerApi from "@/lib/customerApi";
import { readStoredCustomer, storeCustomer, type CustomerProfileRecord } from "@/lib/customerProfile";
import { CustomerAccountStore, type DatasetKey } from "./customerAccountCore";

export type {
  AccountStats,
  CustomerAccountSnapshot,
  DatasetKey,
  DatasetState,
  DatasetStatus,
} from "./customerAccountCore";
export { DATASET_KEYS, VERIFIED_ONLY_DATASETS } from "./customerAccountCore";

/** The authenticated endpoints behind each cached account dataset. */
const ENDPOINTS: Record<DatasetKey, string> = {
  profile: "/customer/profile",
  portals: "/customer/portals",
  orders: "/customer/orders",
  addresses: "/customer/addresses",
  reservations: "/customer/reservations?per_page=50",
  notifications: "/customer/notifications?per_page=20",
  loyalty: "/customer/loyalty",
  quotations: "/customer/quotations?per_page=50",
  invoices: "/customer/invoices?per_page=50",
  payments: "/customer/payments?per_page=50",
  deposits: "/customer/deposits",
  credit: "/customer/credit",
  catering: "/customer/catering?per_page=50",
};

/** One shared store for the signed-in customer, wired to the customer API. */
export const customerAccount = new CustomerAccountStore(
  async <T,>(key: DatasetKey) => {
    const response = await customerApi.get<{ data: T }>(ENDPOINTS[key]);
    return response.data?.data;
  },
  (profile: CustomerProfileRecord) => storeCustomer(profile),
);

/** Restore the session cache after a reload without waiting for a route visit. */
export function restoreCustomerAccount(): void {
  const stored = readStoredCustomer();
  if (!stored?.id) return;
  if (customerAccount.getSnapshot().customerId === stored.id) return;
  customerAccount.start(stored.id);
  customerAccount.set("profile", stored);
}
