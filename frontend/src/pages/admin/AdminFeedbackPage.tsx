import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminFeedbackPage() {
  return (
    <AdminWorkspaceModule
      title="Customer Feedback"
      subtitle="Guest dining ratings, delivery comments, and service follow-up."
      rows={[
        { id: 1, primary: "Ama Serwaa · Dining Experience (5/5 ★)", secondary: "Smoky Party Jollof and grilled tilapia were exceptional.", metric: "5.0 / 5", status: "reviewed", tone: "success" },
      ]}
      columns={["Guest & Topic", "Comment", "Rating", "Status"]}
    />
  );
}
