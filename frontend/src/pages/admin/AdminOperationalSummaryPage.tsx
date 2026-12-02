import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminOperationalSummaryPage() {
  return (
    <AdminWorkspaceModule
      title="Financial Operational Summary"
      subtitle="Margin, collections, and expense overview across all active service streams."
      stats={[
        { label: "Gross Receipts", value: "GH₵ 76,550.00", tone: "success" },
        { label: "Ingredient Spend", value: "GH₵ 26,400.00", tone: "info" },
        { label: "Fulfilment Costs", value: "GH₵ 6,150.00", tone: "neutral" },
      ]}
      rows={[
        { id: 1, primary: "Dine-In & Takeaway", secondary: "Table QR + Counter POS", metric: "GH₵ 28,100.00", status: "healthy", tone: "success" },
        { id: 2, primary: "Home Delivery", secondary: "Accra Zones 1-6", metric: "GH₵ 17,100.00", status: "healthy", tone: "success" },
        { id: 3, primary: "Catering & Institutional", secondary: "Events, Corporate & Schools", metric: "GH₵ 31,350.00", status: "healthy", tone: "success" },
      ]}
      columns={["Revenue Stream", "Channel", "Total", "Performance"]}
    />
  );
}
