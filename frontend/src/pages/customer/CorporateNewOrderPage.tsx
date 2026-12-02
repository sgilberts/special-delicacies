import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CorporateNewOrderPage() {
  return (
    <CustomerPortalModulePage
      title="New Corporate Meal Order"
      subtitle="Select dishes from your weekly corporate cycle and assign department portions."
      endpoint="/menu"
      backTo="/account/corporate"
      backLabel="Back to corporate dashboard"
      kind="corporate"
    />
  );
}
