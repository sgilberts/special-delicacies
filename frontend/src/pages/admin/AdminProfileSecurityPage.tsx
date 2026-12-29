import { useEffect } from "react";
import { Link } from "react-router-dom";
import LoginDevicesPanel from "@/components/account/LoginDevicesPanel";
import { PageHeader } from "@/components/inventory/InventoryUi";
import { useRestaurantName } from "@/hooks/useRestaurantName";

/**
 * Staff self-service security page. It shows only the signed-in staff member's
 * own devices, sessions, history and alerts; the API scopes every request to
 * that account. Managing another staff member's devices is not possible here.
 */
export default function AdminProfileSecurityPage() {
  const restaurantName = useRestaurantName();

  useEffect(() => {
    document.title = `Login & Security | ${restaurantName} Admin`;
  }, [restaurantName]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Login & Security"
        subtitle="Review the devices and sessions signed in to your staff account, confirm sign-ins you recognise and end anything you do not."
        actions={
          <Link to="/admin/profile" className="sd-btn sd-btn--ghost sd-btn--sm">
            Back to my profile
          </Link>
        }
      />

      <LoginDevicesPanel accountType="staff" />
    </div>
  );
}
