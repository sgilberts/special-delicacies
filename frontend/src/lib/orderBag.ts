import { useCallback, useEffect, useState } from "react";
import type { MenuItem } from "@/types/api";

/** The delivery bag has always lived in sessionStorage under this key. */
export const ORDER_BAG_KEY = "sd_delivery_cart";

/** Fired after any write so the header badge, drawer and menu stay in step. */
export const ORDER_BAG_EVENT = "sd:order-bag-updated";

export interface OrderBagLine {
  item: MenuItem;
  quantity: number;
}

export function readOrderBag(): OrderBagLine[] {
  if (typeof window === "undefined") return [];
  try {
    const raw = sessionStorage.getItem(ORDER_BAG_KEY);
    if (!raw) return [];
    const parsed = JSON.parse(raw);
    return Array.isArray(parsed) ? (parsed as OrderBagLine[]) : [];
  } catch {
    return [];
  }
}

export function writeOrderBag(lines: OrderBagLine[]): void {
  if (typeof window === "undefined") return;
  sessionStorage.setItem(ORDER_BAG_KEY, JSON.stringify(lines));
  window.dispatchEvent(new CustomEvent(ORDER_BAG_EVENT));
}

/**
 * Shared bag state for every surface that shows or edits it. The storage key
 * remains the single source of truth, so the existing checkout page keeps
 * reading the same payload it always has.
 */
export function useOrderBag() {
  const [lines, setLines] = useState<OrderBagLine[]>(readOrderBag);

  useEffect(() => {
    const sync = () => setLines(readOrderBag());
    window.addEventListener(ORDER_BAG_EVENT, sync);
    window.addEventListener("storage", sync);
    return () => {
      window.removeEventListener(ORDER_BAG_EVENT, sync);
      window.removeEventListener("storage", sync);
    };
  }, []);

  const addItem = useCallback((item: MenuItem, delta = 1) => {
    const current = readOrderBag();
    const existing = current.find((line) => line.item.id === item.id);
    if (existing) {
      writeOrderBag(
        current
          .map((line) => (line.item.id === item.id ? { ...line, quantity: line.quantity + delta } : line))
          .filter((line) => line.quantity > 0),
      );
      return;
    }
    if (delta > 0) {
      writeOrderBag([...current, { item, quantity: delta }]);
    }
  }, []);

  const updateQuantity = useCallback((itemId: number, delta: number) => {
    writeOrderBag(
      readOrderBag()
        .map((line) => (line.item.id === itemId ? { ...line, quantity: line.quantity + delta } : line))
        .filter((line) => line.quantity > 0),
    );
  }, []);

  const removeLine = useCallback((itemId: number) => {
    writeOrderBag(readOrderBag().filter((line) => line.item.id !== itemId));
  }, []);

  const clear = useCallback(() => writeOrderBag([]), []);

  return { lines, addItem, updateQuantity, removeLine, clear };
}
