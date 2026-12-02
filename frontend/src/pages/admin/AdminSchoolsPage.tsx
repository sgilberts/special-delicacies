import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminSchoolsPage() {
  return (
    <AdminWorkspaceModule
      title="School Partner Accounts"
      subtitle="Manage partner schools, bursar contacts, and dietary oversight settings."
      rows={[
        { id: 1, primary: "Ridge International Academy", secondary: "North Ridge, Accra · Bursar: E. Mensah", metric: "180 enrolled", status: "active", tone: "success" },
      ]}
      columns={["School", "Campus & Contact", "Enrolment", "Status"]}
    />
  );
}
