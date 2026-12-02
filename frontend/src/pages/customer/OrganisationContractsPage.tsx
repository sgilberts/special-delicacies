import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function OrganisationContractsPage() {
  return (
    <CustomerPortalModulePage
      title="Service Contracts"
      subtitle="Active recurring meal agreements, SLA terms, and billing frequencies."
      endpoint="/customer/organisations"
      backTo="/account/organisations"
      backLabel="Back to organisations"
      kind="contracts"
    />
  );
}
