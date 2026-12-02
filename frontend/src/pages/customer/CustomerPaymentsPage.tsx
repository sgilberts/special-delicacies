import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CustomerPaymentsPage() {
  return (
    <CustomerPortalModulePage
      title="Payment History"
      subtitle="Settled receipts across delivery, table dining, catering, and advances."
      endpoint="/customer/payments"
      kind="payments"
    />
  );
}
