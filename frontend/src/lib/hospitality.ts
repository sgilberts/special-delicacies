export interface OrderStatusMeta {
  label: string;
  dotColor: string;
  badgeClass: string;
  stepIndex: number;
  isTerminal: boolean;
}

const ORDER_STATUS_MAP: Record<string, OrderStatusMeta> = {
  pending: {
    label: "Pending",
    dotColor: "#F5A623",
    badgeClass: "bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-500/25",
    stepIndex: 0,
    isTerminal: false,
  },
  confirmed: {
    label: "Confirmed",
    dotColor: "#2BA6B8",
    badgeClass: "bg-cyan-500/15 text-cyan-700 dark:text-cyan-300 border-cyan-500/25",
    stepIndex: 1,
    isTerminal: false,
  },
  preparing: {
    label: "Preparing",
    dotColor: "#FF8A3D",
    badgeClass: "bg-orange-500/15 text-orange-700 dark:text-orange-300 border-orange-500/25",
    stepIndex: 2,
    isTerminal: false,
  },
  ready: {
    label: "Ready",
    dotColor: "#3FA36B",
    badgeClass: "bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-500/25",
    stepIndex: 3,
    isTerminal: false,
  },
  out_for_delivery: {
    label: "Out for Delivery",
    dotColor: "#8E5BD1",
    badgeClass: "bg-purple-500/15 text-purple-700 dark:text-purple-300 border-purple-500/25",
    stepIndex: 4,
    isTerminal: false,
  },
  delivered: {
    label: "Delivered",
    dotColor: "#15803D",
    badgeClass: "bg-emerald-600/15 text-emerald-800 dark:text-emerald-300 border-emerald-600/25",
    stepIndex: 5,
    isTerminal: true,
  },
  completed: {
    label: "Completed",
    dotColor: "#15803D",
    badgeClass: "bg-emerald-600/15 text-emerald-800 dark:text-emerald-300 border-emerald-600/25",
    stepIndex: 5,
    isTerminal: true,
  },
  cancelled: {
    label: "Cancelled",
    dotColor: "#E5484D",
    badgeClass: "bg-rose-500/15 text-rose-700 dark:text-rose-300 border-rose-500/25",
    stepIndex: -1,
    isTerminal: true,
  },
};

export function formatCedis(amount: number | string | null | undefined): string {
  const numeric = typeof amount === "string" ? Number.parseFloat(amount) : Number(amount ?? 0);
  const safe = Number.isFinite(numeric) ? numeric : 0;
  return `GH₵ ${safe.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function getOrderStatusMeta(status?: string | null): OrderStatusMeta {
  const normalized = (status ?? "pending").trim().toLowerCase();
  if (normalized in ORDER_STATUS_MAP) {
    return ORDER_STATUS_MAP[normalized];
  }
  return {
    label: normalized.replace(/_/g, " ").replace(/\b\w/g, (c) => c.toUpperCase()),
    dotColor: "#BD7048",
    badgeClass: "bg-[var(--accent-bg)] text-[var(--color-accent)] border-[var(--accent-border)]",
    stepIndex: 0,
    isTerminal: false,
  };
}

export interface BagLineInput {
  price: number;
  quantity: number;
}

export interface BagSummary {
  itemCount: number;
  subtotal: number;
  deliveryFee: number;
  total: number;
}

export function calculateBagSummary(items: BagLineInput[], deliveryFee = 0): BagSummary {
  let itemCount = 0;
  let subtotal = 0;
  for (const item of items) {
    const qty = Math.max(0, Math.floor(Number(item.quantity) || 0));
    const unit = Math.max(0, Number(item.price) || 0);
    itemCount += qty;
    subtotal += qty * unit;
  }
  const safeFee = Math.max(0, Number(deliveryFee) || 0);
  const roundedSubtotal = Math.round(subtotal * 100) / 100;
  const roundedFee = Math.round(safeFee * 100) / 100;
  return {
    itemCount,
    subtotal: roundedSubtotal,
    deliveryFee: roundedFee,
    total: Math.round((roundedSubtotal + roundedFee) * 100) / 100,
  };
}

const CATEGORY_FALLBACK_IMAGES: Record<number, string> = {
  1: "/images/dish-waakye-kelewele.jpg",
  2: "/images/hero-jollof.jpg",
  3: "/images/dish-tilapia-banku.jpg",
  4: "/images/dish-waakye-kelewele.jpg",
  5: "/images/drink-sobolo-grill.jpg",
};

export function resolveDishImage(imageUrl?: string | null, categoryId?: number, slug?: string): string {
  if (imageUrl && imageUrl.trim()) {
    return imageUrl.trim();
  }
  const normalizedSlug = (slug ?? "").toLowerCase();
  if (normalizedSlug.includes("tilapia") || normalizedSlug.includes("salmon") || normalizedSlug.includes("banku")) {
    return "/images/dish-tilapia-banku.jpg";
  }
  if (normalizedSlug.includes("sobolo") || normalizedSlug.includes("lamb") || normalizedSlug.includes("pineapple")) {
    return "/images/drink-sobolo-grill.jpg";
  }
  if (normalizedSlug.includes("waakye") || normalizedSlug.includes("kelewele") || normalizedSlug.includes("yam")) {
    return "/images/dish-waakye-kelewele.jpg";
  }
  return CATEGORY_FALLBACK_IMAGES[categoryId ?? 2] ?? "/images/hero-jollof.jpg";
}

export const SPICE_TILE_ACCENTS = [
  { bg: "bg-[#BD7048]/14 dark:bg-[#BD7048]/22", text: "text-[#A65E39] dark:text-[#E7A27E]", border: "border-[#BD7048]/25" },
  { bg: "bg-[#F5A623]/14 dark:bg-[#F5A623]/20", text: "text-[#B4690E] dark:text-[#FCD34D]", border: "border-[#F5A623]/25" },
  { bg: "bg-[#3FA36B]/14 dark:bg-[#3FA36B]/20", text: "text-[#15803D] dark:text-[#6EE7B7]", border: "border-[#3FA36B]/25" },
  { bg: "bg-[#2BA6B8]/14 dark:bg-[#2BA6B8]/20", text: "text-[#0E7490] dark:text-[#67E8F9]", border: "border-[#2BA6B8]/25" },
  { bg: "bg-[#FF8A3D]/14 dark:bg-[#FF8A3D]/20", text: "text-[#C2410C] dark:text-[#FDBA74]", border: "border-[#FF8A3D]/25" },
  { bg: "bg-[#8E5BD1]/14 dark:bg-[#8E5BD1]/20", text: "text-[#6D28D9] dark:text-[#C4B5FD]", border: "border-[#8E5BD1]/25" },
] as const;

export function getSpiceTileAccent(index: number) {
  const safeIndex = Math.abs(Math.floor(index)) % SPICE_TILE_ACCENTS.length;
  return SPICE_TILE_ACCENTS[safeIndex];
}
