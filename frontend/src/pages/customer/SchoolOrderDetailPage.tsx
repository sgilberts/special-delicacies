import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function SchoolOrderDetailPage() {
  return (
    <CustomerPortalModulePage
      title="School Order Detail"
      subtitle="Review student meal counts, allergen notes, and delivery status."
      endpoint="/customer/orders"
      backTo="/account/schools"
      backLabel="Back to school portal"
      kind="school"
    />
  );
}
