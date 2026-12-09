import { useCallback, useState } from "react";
import { Outlet } from "react-router-dom";
import PublicHeader from "./PublicHeader";
import PublicFooter from "./PublicFooter";
import MobileBottomNav from "./MobileBottomNav";
import PublicNavDrawer from "./PublicNavDrawer";
import OrderBagDrawer from "./OrderBagDrawer";

export default function PublicLayout() {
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
        <Outlet />
      </main>
      <PublicFooter />
      <MobileBottomNav onOpenMore={openNav} />
      <PublicNavDrawer open={navOpen} onClose={closeNav} />
      <OrderBagDrawer open={bagOpen} onClose={closeBag} />
    </>
  );
}
