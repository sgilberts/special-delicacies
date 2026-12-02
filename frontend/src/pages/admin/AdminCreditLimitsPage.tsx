import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminCreditLimitsPage() {
  return (
    <AdminWorkspaceModule
      title="Customer Credit Limits"
      subtitle="Approved invoice credit ceilings for corporate and school partner accounts."
      rows={[
        { id: 1, primary: "Gold Coast Ventures Ltd", secondary: "Corporate Account · Net 15", metric: "GH₵ 20,000.00", status: "within_limit", tone: "success" },
        { id: 2, primary: "Ridge International Academy", secondary: "School Account · Termly", metric: "GH₵ 35,000.00", status: "within_limit", tone: "success" },
      ]}
      columns={["Organisation", "Terms", "Credit Ceiling", "Status"]}
    />
  );
}
