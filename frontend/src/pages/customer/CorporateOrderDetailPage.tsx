import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CorporateOrderDetailPage() {
  return (
    <CustomerPortalModulePage
      title="Corporate Order Detail"
      subtitle="Inspect meal selections, quantities, approval audit trail, and dispatch timing."
      endpoint="/customer/orders"
      backTo="/account/corporate"
      backLabel="Back to corporate dashboard"
      kind="corporate"
    />
  );
}
