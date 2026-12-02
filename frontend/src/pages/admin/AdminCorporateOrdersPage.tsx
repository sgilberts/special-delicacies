import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminCorporateOrdersPage() {
  return (
    <AdminWorkspaceModule
      title="Corporate Orders"
      subtitle="Coordinator-approved office meal orders scheduled for kitchen preparation and delivery."
      rows={[
        { id: 1, primary: "CORP-2026-304", secondary: "Gold Coast Ventures Ltd · Airport Residential", metric: "45 meals · GH₵ 3,600.00", status: "approved", tone: "success" },
      ]}
      columns={["Order #", "Organisation", "Volume & Value", "Status"]}
    />
  );
}
