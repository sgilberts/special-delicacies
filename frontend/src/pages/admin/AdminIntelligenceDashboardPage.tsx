import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminIntelligenceDashboardPage() {
  return (
    <AdminWorkspaceModule
      title="Business Intelligence & Forecasting"
      subtitle="Demand projections, menu performance, and anomaly signals across restaurant channels."
      stats={[
        { label: "7-Day Demand Forecast", value: "1,420 covers", tone: "info" },
        { label: "Top Dish", value: "Party Jollof", tone: "success" },
        { label: "Active Anomalies", value: 1, tone: "warning" },
      ]}
      rows={[
        { id: 1, primary: "Weekend Grill & Dining Surge", secondary: "Cantonments & Courtyard expected 92% occupancy", metric: "+18% vs avg", status: "high_confidence", tone: "success" },
        { id: 2, primary: "Tilapia Reorder Advisory", secondary: "Current cold-room stock below 3-day cover", metric: "+35 kg suggested", status: "action_needed", tone: "warning" },
      ]}
      columns={["Signal", "Operational Insight", "Impact", "Confidence"]}
      actionLink={{ label: "Sales Insights", to: "/admin/intelligence/sales" }}
    />
  );
}
