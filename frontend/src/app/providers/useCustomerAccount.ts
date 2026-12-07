import { useContext } from "react";
import { CustomerAccountContext } from "./CustomerAccountContext";

/** The account cache and its controls. Safe to call outside the provider. */
export function useCustomerAccount() {
  const value = useContext(CustomerAccountContext);
  if (!value) {
    throw new Error("useCustomerAccount must be used inside CustomerAccountProvider");
  }
  return value;
}
