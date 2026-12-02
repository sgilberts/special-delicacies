import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function SchoolOrdersPage() {
  return (
    <CustomerPortalModulePage
      title="School Meal Orders"
      subtitle="Track term meal batches, kitchen preparation, and school drop-offs."
      endpoint="/customer/orders"
      backTo="/account/schools"
      backLabel="Back to school portal"
      kind="school"
    />
  );
}
