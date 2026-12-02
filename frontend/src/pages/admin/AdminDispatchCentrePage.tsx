import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminDispatchCentrePage() {
  return (
    <AdminWorkspaceModule
      title="Dispatch Command Centre"
      subtitle="Live assignment of orders and institutional meal runs to Accra delivery riders."
      endpoint="/admin/orders"
      columns={["Dispatch / Order", "Destination", "Value", "Status"]}
    />
  );
}
