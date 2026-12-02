import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminLoyaltyPage() {
  return (
    <AdminWorkspaceModule
      title="Loyalty Programme"
      subtitle="Point earning rules, member tier thresholds, and reward redemptions."
      stats={[
        { label: "Active Members", value: 1, tone: "info" },
        { label: "Points Issued", value: "1,450", tone: "success" },
        { label: "Reward Value", value: "GH₵ 0.05 / pt", tone: "neutral" },
      ]}
      rows={[
        { id: 1, primary: "Ama Serwaa (CUST-0001)", secondary: "Gold Member Tier", metric: "1,450 pts", status: "active", tone: "success" },
      ]}
      columns={["Member", "Tier", "Balance", "Status"]}
    />
  );
}
