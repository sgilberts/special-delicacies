import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminProductionPage() {
  return (
    <AdminWorkspaceModule
      title="Unified Production Queue"
      subtitle="Master kitchen production pipeline combining catering, corporate, and school batches."
      stats={[
        { label: "Active Jobs", value: 3, tone: "warning" },
        { label: "Total Portions", value: 305, tone: "info" },
        { label: "QA Passed", value: 2, tone: "success" },
      ]}
      rows={[
        { id: 1, primary: "PRD-2026-101", secondary: "Ridge International Academy Lunch", metric: "180 packs", status: "preparing", tone: "warning" },
        { id: 2, primary: "PRD-2026-102", secondary: "Gold Coast Ventures Executive Lunch", metric: "45 packs", status: "quality_check", tone: "info" },
        { id: 3, primary: "PRD-2026-103", secondary: "Corporate Summit Buffet", metric: "80 covers", status: "queued", tone: "neutral" },
      ]}
      columns={["Job", "Assignment", "Output", "Stage"]}
      actionLink={{ label: "Packaging & Labels", to: "/admin/production/packaging" }}
    />
  );
}
