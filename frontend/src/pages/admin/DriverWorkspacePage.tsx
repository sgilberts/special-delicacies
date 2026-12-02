import { OrderQueueWorkspace } from "./AdminOrdersPage";

export default function DriverWorkspacePage() {
  return (
    <OrderQueueWorkspace
      title="My Delivery Runs"
      subtitle="View assigned deliveries and update doorstep arrival milestones."
      filterType="delivery"
    />
  );
}
