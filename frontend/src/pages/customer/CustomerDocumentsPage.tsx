import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CustomerDocumentsPage() {
  return (
    <CustomerPortalModulePage
      title="Commercial Documents"
      subtitle="Quotations, invoices, and credit notes issued to your account or organisation."
      endpoint="/customer/documents"
      kind="documents"
    />
  );
}
