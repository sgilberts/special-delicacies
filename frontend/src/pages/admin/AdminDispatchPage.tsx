import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminDispatchPage() {
  return (
    <AdminWorkspaceModule
      title="Production Dispatch"
      subtitle="Hand over packaged batch runs to assigned delivery vehicles and riders."
      rows={[
        { id: 1, primary: "DSP-2026-021", secondary: "Vehicle GR-4410-25 · Airport Residential", metric: "45 boxes", status: "assigned", tone: "info" },
      ]}
      columns={["Dispatch #", "Vehicle & Route", "Load", "Status"]}
    />
  );
}
