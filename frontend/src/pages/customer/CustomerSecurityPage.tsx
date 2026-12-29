import { useEffect } from "react";
import { Link } from "react-router-dom";
import PageHeader from "@/components/public/PageHeader";
import LoginDevicesPanel from "@/components/account/LoginDevicesPanel";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import { useRestaurantName } from "@/hooks/useRestaurantName";

/**
 * The customer's own login devices, sessions, history and alerts.
 *
 * Everything on this page is scoped to the signed-in customer by the backend;
 * no identifier in the URL or a request body can widen it to another account.
 */
export default function CustomerSecurityPage() {
  const restaurantName = useRestaurantName();

  useEffect(() => {
    document.title = `Login & Security | ${restaurantName}`;
  }, [restaurantName]);

  return (
    <div>
      <PageHeader
        eyebrow="Guest portal"
        title="Login & security"
        subtitle="See where your account is signed in, review every sign-in attempt and end anything you do not recognise."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            Back to my account
          </Link>
        }
      />

      <MotionPage className="sd-container py-8 sm:py-10">
        <LoginDevicesPanel accountType="customer" />
      </MotionPage>
    </div>
  );
}
