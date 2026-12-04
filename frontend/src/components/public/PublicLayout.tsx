import { useCallback, useEffect, useState } from "react";
import { Outlet } from "react-router-dom";
import PublicHeader from "./PublicHeader";
import PublicFooter from "./PublicFooter";
import MobileBottomNav from "./MobileBottomNav";
import PublicNavDrawer from "./PublicNavDrawer";
import { publicNavLinks } from "./publicNavLinks";
import { preloadOnIdle } from "@/lib/routePreload";

export default function PublicLayout() {
  // One drawer shared by the header button and the bottom bar's "More" action,
  // so both controls open the same navigation and neither can be decorative.
  const [navOpen, setNavOpen] = useState(false);
  const openNav = useCallback(() => setNavOpen(true), []);
  const closeNav = useCallback(() => setNavOpen(false), []);

  // Warm the public pages while the visitor is idle; every link is public.
  useEffect(
    () => preloadOnIdle(publicNavLinks.map((link) => link.to), publicNavLinks.length),
    [],
  );

  return (
    <>
      <PublicHeader onOpenNav={openNav} />
      <main className="public-main">
        <Outlet />
      </main>
      <PublicFooter />
      <MobileBottomNav onOpenMore={openNav} />
      <PublicNavDrawer open={navOpen} onClose={closeNav} />
    </>
  );
}
