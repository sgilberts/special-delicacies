import type { ReactNode } from "react";
import { motion, useReducedMotion, type PanInfo } from "framer-motion";

export const SD_SPRING = { type: "spring" as const, stiffness: 420, damping: 30 };
export const SD_EASE_OUT = [0.2, 0, 0, 1] as const;

/** Subtle reduced-motion-safe page entrance wrapper. */
export function MotionPage({ children, className = "" }: { children: ReactNode; className?: string }) {
  const reduce = useReducedMotion();
  return (
    <motion.div
      initial={reduce ? false : { opacity: 0, y: 10 }}
      animate={{ opacity: 1, y: 0 }}
      transition={reduce ? { duration: 0 } : { duration: 0.24, ease: SD_EASE_OUT }}
      className={className}
    >
      {children}
    </motion.div>
  );
}

/** Tactile interactive card wrapper respecting prefers-reduced-motion. */
export function MotionCard({ children, className = "" }: { children: ReactNode; className?: string }) {
  const reduce = useReducedMotion();
  return (
    <motion.div
      whileHover={reduce ? undefined : { y: -2 }}
      whileTap={reduce ? undefined : { scale: 0.99 }}
      transition={SD_SPRING}
      className={className}
    >
      {children}
    </motion.div>
  );
}

/** Swipe-to-dismiss helper for bottom sheets (`y`) and side drawers (`x`). */
export function useSwipeDismiss(axis: "x" | "y", onClose: () => void, threshold = 110) {
  return (_event: MouseEvent | TouchEvent | PointerEvent, info: PanInfo) => {
    const offset = axis === "y" ? info.offset.y : info.offset.x;
    const velocity = axis === "y" ? info.velocity.y : info.velocity.x;
    if (offset > threshold || velocity > 500) {
      onClose();
    }
  };
}
