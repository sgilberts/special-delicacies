import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminVouchersPage() {
  return (
    <AdminWorkspaceModule
      title="Promotional Vouchers"
      subtitle="Manage dining and delivery discount codes, validity windows, and redemption caps."
      rows={[
        { id: 1, primary: "AKWAABA10", secondary: "10% off first online delivery order", metric: "10% discount", status: "active", tone: "success" },
        { id: 2, primary: "FRIDAYGRILL", secondary: "Free Sobolo with any grilled platter", metric: "Complimentary drink", status: "active", tone: "info" },
      ]}
      columns={["Code", "Offer", "Benefit", "Status"]}
    />
  );
}
