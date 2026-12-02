import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminReverbPage() {
  return (
    <AdminWorkspaceModule
      title="Realtime Channel Monitor"
      subtitle="Live broadcast channel status for kitchen queues, delivery updates, and chat."
      stats={[
        { label: "Transport Mode", value: "Local Sync", tone: "info" },
        { label: "Order Channel", value: "Active", tone: "success" },
        { label: "Kitchen Queue", value: "Listening", tone: "success" },
      ]}
      rows={[
        { id: 1, primary: "orders.kitchen", secondary: "Kitchen Display & Prep Queue", metric: "Connected", status: "healthy", tone: "success" },
        { id: 2, primary: "orders.delivery", secondary: "Rider Dispatch & Milestones", metric: "Connected", status: "healthy", tone: "success" },
        { id: 3, primary: "chat.support", secondary: "Visitor & Staff Chat Threads", metric: "Connected", status: "healthy", tone: "success" },
      ]}
      columns={["Channel", "Purpose", "Mode", "Status"]}
    />
  );
}
