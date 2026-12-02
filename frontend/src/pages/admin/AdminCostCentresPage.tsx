import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminCostCentresPage() {
  return (
    <AdminWorkspaceModule
      title="Cost Centres"
      subtitle="Departmental cost attribution across dining room, main kitchen, catering, and fleet."
      rows={[
        { id: 1, primary: "CC-KITCHEN", secondary: "Main Kitchen & Grill Line", metric: "Primary Production", status: "active", tone: "success" },
        { id: 2, primary: "CC-CATERING", secondary: "Events & Offsite Banquet Team", metric: "Events", status: "active", tone: "success" },
        { id: 3, primary: "CC-DISPATCH", secondary: "Accra Delivery Fleet", metric: "Logistics", status: "active", tone: "info" },
      ]}
      columns={["Code", "Department", "Function", "Status"]}
    />
  );
}
