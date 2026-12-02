import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminIntelligenceAssistantPage() {
  return (
    <AdminWorkspaceModule
      title="Operations Briefing Summary"
      subtitle="Structured daily summary of kitchen readiness, stock alerts, and revenue pace."
      rows={[
        { id: 1, primary: "Daily Prep Briefing", secondary: "305 institutional + event covers scheduled today", metric: "On Schedule", status: "ready", tone: "success" },
        { id: 2, primary: "Procurement Follow-up", secondary: "Confirm Accra Fresh Seafood Co. tilapia delivery before 15:00", metric: "1 open PR", status: "attention", tone: "warning" },
      ]}
      columns={["Briefing Topic", "Summary", "Metric", "Status"]}
    />
  );
}
