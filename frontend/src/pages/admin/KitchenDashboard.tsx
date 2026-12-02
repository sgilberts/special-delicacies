import { OrderQueueWorkspace } from "./AdminOrdersPage";

export default function KitchenDashboard() {
  return (
    <OrderQueueWorkspace
      title="Kitchen Dashboard"
      subtitle="Move incoming tickets through preparation to pass-ready status."
      filterType="kitchen"
    />
  );
}
