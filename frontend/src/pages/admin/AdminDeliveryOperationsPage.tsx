import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminDeliveryOperationsPage() {
  return (
    <AdminWorkspaceModule
      title="Delivery Operations"
      subtitle="Dispatch performance, average drop times, and zone coverage metrics."
      stats={[
        { label: "Active Zones", value: 6, tone: "info" },
        { label: "On-Time Rate", value: "96%", tone: "success" },
        { label: "Avg Delivery Time", value: "34 mins", tone: "neutral" },
      ]}
      endpoint="/admin/delivery-zones"
      columns={["Zone", "Coverage", "Fee", "Status"]}
    />
  );
}
