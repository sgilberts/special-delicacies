import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminSuppliersPage() {
  return (
    <AdminWorkspaceModule
      title="Approved Suppliers"
      subtitle="Farms, fisheries, and wholesale distributors supplying Special Delicacies kitchens."
      rows={[
        { id: 1, primary: "Volta Basin Farms Ltd", secondary: "Rice, produce, plantains · Net 14", metric: "98% On-Time", status: "approved", tone: "success" },
        { id: 2, primary: "Accra Fresh Seafood Co.", secondary: "Daily catch tilapia & prawns · COD", metric: "95% On-Time", status: "approved", tone: "success" },
      ]}
      columns={["Supplier", "Categories & Terms", "Reliability", "Status"]}
    />
  );
}
