import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminContractsPage() {
  return (
    <AdminWorkspaceModule
      title="Service Contracts"
      subtitle="Active corporate and institutional meal agreements with recurring delivery schedules."
      rows={[
        { id: 1, primary: "CTR-2026-001", secondary: "Gold Coast Ventures Ltd · Weekday Executive Lunch", metric: "45 meals / day", status: "active", tone: "success" },
        { id: 2, primary: "CTR-2026-002", secondary: "Ridge International Academy · Term 1 Meals", metric: "180 meals / day", status: "active", tone: "success" },
      ]}
      columns={["Contract #", "Partner & Scope", "Volume", "Status"]}
    />
  );
}
