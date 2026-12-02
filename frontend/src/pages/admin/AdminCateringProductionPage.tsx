import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminCateringProductionPage() {
  return (
    <AdminWorkspaceModule
      title="Catering Production"
      subtitle="Chafing tray prep, banquet plating runs, and event loadout readiness."
      rows={[
        { id: 1, primary: "CAT-2026-8810", secondary: "Corporate Summit · Osu Conference Centre", metric: "80 guests", status: "scheduled", tone: "info" },
      ]}
      columns={["Reference", "Event & Venue", "Headcount", "Stage"]}
    />
  );
}
