import {
  cloneElement,
  isValidElement,
  useCallback,
  useEffect,
  useId,
  useRef,
  useState,
  type FocusEvent,
  type MouseEvent,
  type ReactElement,
  type ReactNode,
} from "react";
import { createPortal } from "react-dom";

type Side = "top" | "bottom";

type Props = {
  /** The action, described plainly: "Edit customer", "Go to next page". */
  label: string;
  children: ReactElement<Record<string, unknown>>;
  side?: Side;
  /** Extra class names for the tooltip bubble (not the trigger). */
  className?: string;
  disabled?: boolean;
};

const SHOW_DELAY_MS = 60;

/**
 * One tooltip for the whole app: hover and keyboard focus, dismissible with
 * Escape, rendered in a portal so a scrolling table or a modal never clips it.
 *
 * The trigger keeps its own accessible name (an `aria-label` on icon-only
 * buttons); the tooltip adds a description for assistive technology while it
 * is visible. Touch users get the same words through that accessible name,
 * because a tooltip must never be the only place an action is explained.
 */
export default function Tooltip({ label, children, side = "top", className = "", disabled = false }: Props) {
  const id = useId();
  const [open, setOpen] = useState(false);
  const [position, setPosition] = useState<{ top: number; left: number; placement: Side }>({ top: 0, left: 0, placement: side });
  const triggerRef = useRef<HTMLElement | null>(null);
  const timer = useRef<number | null>(null);

  const clearTimer = useCallback(() => {
    if (timer.current !== null) {
      window.clearTimeout(timer.current);
      timer.current = null;
    }
  }, []);

  useEffect(() => clearTimer, [clearTimer]);

  const show = useCallback(() => {
    clearTimer();
    timer.current = window.setTimeout(() => setOpen(true), SHOW_DELAY_MS);
  }, [clearTimer]);

  const hide = useCallback(() => {
    clearTimer();
    setOpen(false);
  }, [clearTimer]);

  useEffect(() => {
    if (!open) return;
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") setOpen(false);
    };
    // A scroll or resize moves the trigger, so the bubble is dismissed rather
    // than left floating over unrelated content.
    window.addEventListener("keydown", onKeyDown);
    window.addEventListener("scroll", hide, true);
    window.addEventListener("resize", hide);
    return () => {
      window.removeEventListener("keydown", onKeyDown);
      window.removeEventListener("scroll", hide, true);
      window.removeEventListener("resize", hide);
    };
  }, [open, hide]);

  useEffect(() => {
    if (!open) return;
    const trigger = triggerRef.current;
    if (!trigger) return;
    const rect = trigger.getBoundingClientRect();
    const prefersBottom = side === "bottom";
    setPosition({
      top: prefersBottom ? rect.bottom + 8 : rect.top - 8,
      left: Math.min(Math.max(rect.left + rect.width / 2, 96), Math.max(96, window.innerWidth - 96)),
      placement: prefersBottom ? "bottom" : "top",
    });
  }, [open, side]);

  if (!isValidElement(children)) return children;

  const childProps = children.props as {
    onMouseEnter?: (event: MouseEvent) => void;
    onMouseLeave?: (event: MouseEvent) => void;
    onFocus?: (event: FocusEvent) => void;
    onBlur?: (event: FocusEvent) => void;
    "aria-describedby"?: string;
    ref?: unknown;
  };

  const trigger = cloneElement(children, {
    ref: (node: HTMLElement | null) => {
      triggerRef.current = node;
      const original = childProps.ref as ((instance: HTMLElement | null) => void) | { current: HTMLElement | null } | undefined;
      if (typeof original === "function") original(node);
      else if (original && typeof original === "object") original.current = node;
    },
    "aria-describedby": open ? id : childProps["aria-describedby"],
    onMouseEnter: (event: MouseEvent) => {
      childProps.onMouseEnter?.(event);
      if (!disabled) show();
    },
    onMouseLeave: (event: MouseEvent) => {
      childProps.onMouseLeave?.(event);
      hide();
    },
    onFocus: (event: FocusEvent) => {
      childProps.onFocus?.(event);
      if (!disabled) show();
    },
    onBlur: (event: FocusEvent) => {
      childProps.onBlur?.(event);
      hide();
    },
  } as Record<string, unknown>);

  return (
    <>
      {trigger}
      {open && !disabled && typeof document !== "undefined"
        ? createPortal(
            <span
              id={id}
              role="tooltip"
              className={`sd-tooltip ${className}`}
              data-placement={position.placement}
              style={{ top: position.top, left: position.left }}
            >
              {label}
            </span>,
            document.body,
          )
        : null}
    </>
  );
}

/** Shorthand for a tooltip that wraps arbitrary content without cloning handlers. */
export function TooltipHint({ label, children }: { label: string; children: ReactNode }) {
  return (
    <Tooltip label={label}>
      <span tabIndex={0} className="sd-tooltip-trigger">
        {children}
      </span>
    </Tooltip>
  );
}
