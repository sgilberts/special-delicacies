import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminSalesInsightPage() {
  return (
    <AdminWorkspaceModule
      title="Sales Insights"
      subtitle="Channel mix, average ticket size, and peak hour performance across Accra."
      stats={[
        { label: "Avg Delivery Ticket", value: "GH₵ 215.00", tone: "info" },
        { label: "Avg Dine-In Ticket", value: "GH₵ 340.00", tone: "success" },
        { label: "Repeat Guest Share", value: "64%", tone: "info" },
      ]}
      rows={[
        { id: 1, primary: "Osu & Cantonments Delivery", secondary: "Highest evening order density", metric: "42% of delivery", status: "growing", tone: "success" },
        { id: 2, primary: "Friday & Saturday Courtyard Dining", secondary: "Live grill & hibiscus cocktails", metric: "92% occupancy", status: "peak", tone: "info" },
      ]}
      columns={["Segment", "Insight", "Share", "Trend"]}
    />
  );
}
