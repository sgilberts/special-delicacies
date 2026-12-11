import { useCallback, useEffect, useState } from "react";
import { Outlet, useLocation } from "react-router-dom";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import PublicHeader from "./PublicHeader";
import PublicFooter from "./PublicFooter";
import MobileBottomNav from "./MobileBottomNav";
import PublicNavDrawer from "./PublicNavDrawer";
import OrderBagDrawer from "./OrderBagDrawer";
import { MotionPage } from "@/components/ui/MotionPrimitives";

export default function PublicLayout() {
  const { pathname } = useLocation();
  const { content } = useRestaurantContent();

  // The storefront tab is the restaurant's configured name — the cached one
  // immediately, then the confirmed name once /content answers.
  useEffect(() => {
    document.title = content.restaurant_name || "Special Delicacies";
  }, [content.restaurant_name]);

  // One drawer shared by the header button and the bottom bar's "More" action,
  // so both controls open the same navigation and neither can be decorative.
  const [navOpen, setNavOpen] = useState(false);
  const openNav = useCallback(() => setNavOpen(true), []);
  const closeNav = useCallback(() => setNavOpen(false), []);

  // The signed-in order bag lives at layout level so its pane can float above
  // the sticky header and the mobile bottom bar.
  const [bagOpen, setBagOpen] = useState(false);
  const openBag = useCallback(() => setBagOpen(true), []);
  const closeBag = useCallback(() => setBagOpen(false), []);

  return (
    <>
      <PublicHeader onOpenNav={openNav} onOpenBag={openBag} />
      <main className="public-main">
        <MotionPage key={pathname}>
          <Outlet />
        </MotionPage>
      </main>
      <PublicFooter />
      <MobileBottomNav onOpenMore={openNav} />
      <PublicNavDrawer open={navOpen} onClose={closeNav} />
      <OrderBagDrawer open={bagOpen} onClose={closeBag} />
    </>
  );
}
