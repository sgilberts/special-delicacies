import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CustomerDocumentDetailPage() {
  return (
    <CustomerPortalModulePage
      title="Document Details"
      subtitle="Review line items, VAT/levy breakdown, and payment status."
      endpoint="/customer/documents"
      backTo="/account/documents"
      backLabel="Back to documents"
      kind="documents"
    />
  );
}
