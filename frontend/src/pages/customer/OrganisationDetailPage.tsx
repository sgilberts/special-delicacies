import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function OrganisationDetailPage() {
  return (
    <CustomerPortalModulePage
      title="Organisation Workspace"
      subtitle="View team dining approvals, contracts, and billing members."
      endpoint="/customer/organisations"
      backTo="/account/organisations"
      backLabel="Back to organisations"
      kind="corporate"
    />
  );
}
