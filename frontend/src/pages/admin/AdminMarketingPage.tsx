import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminMarketingPage() {
  return (
    <AdminWorkspaceModule
      title="Marketing & Campaigns"
      subtitle="Opted-in audience segments and seasonal tasting announcements."
      rows={[
        { id: 1, primary: "Festive Jollof & Grill Hampers", secondary: "Email + SMS opted-in VIP diners", metric: "Scheduled", status: "ready", tone: "success" },
      ]}
      columns={["Campaign", "Audience", "Channel", "Status"]}
    />
  );
}
