import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminPurchasingSuggestionsPage() {
  return (
    <AdminWorkspaceModule
      title="Purchasing Suggestions"
      subtitle="Recommended supplier orders calculated from par thresholds and upcoming event bookings."
      rows={[
        { id: 1, primary: "Fresh Tilapia · Accra Fresh Seafood Co.", secondary: "Covers weekend reservations + 7-day buffer", metric: "40 kg · Est. GH₵ 1,920", status: "recommended", tone: "warning" },
      ]}
      columns={["Item & Supplier", "Rationale", "Suggested Order", "Priority"]}
    />
  );
}
