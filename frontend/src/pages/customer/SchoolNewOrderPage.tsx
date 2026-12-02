import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function SchoolNewOrderPage() {
  return (
    <CustomerPortalModulePage
      title="New School Meal Order"
      subtitle="Submit daily or weekly student meal batches for kitchen scheduling."
      endpoint="/menu"
      backTo="/account/schools"
      backLabel="Back to school portal"
      kind="school"
    />
  );
}
