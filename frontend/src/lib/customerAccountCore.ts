import type { CustomerProfileRecord } from "./customerProfile.ts";
import { verificationGate } from "./verificationGate.ts";

/**
 * Framework-free account data layer for one signed-in customer.
 *
 * The cache is keyed to a single customer id and is never persisted: financial
 * and identity records stay in memory for the life of the session. Switching or
 * signing out resets it, so one customer's records can never be shown to the
 * next. Concurrent reads of the same dataset share one request, already-loaded
 * datasets open instantly, and a background refresh keeps them current without
 * replacing what the customer is looking at.
 *
 * The store takes its dataset loader as a dependency so it can be exercised
 * without the HTTP client or a browser.
 */
export type DatasetKey =
  | "profile"
  | "portals"
  | "orders"
  | "addresses"
  | "reservations"
  | "notifications"
  | "loyalty"
  | "quotations"
  | "invoices"
  | "payments"
  | "deposits"
  | "credit"
  | "catering";

export const DATASET_KEYS: DatasetKey[] = [
  "profile",
  "portals",
  "orders",
  "addresses",
  "reservations",
  "notifications",
  "loyalty",
  "quotations",
  "invoices",
  "payments",
  "deposits",
  "credit",
  "catering",
];

/** Datasets the API gates behind full e-mail and telephone verification. */
export const VERIFIED_ONLY_DATASETS: DatasetKey[] = ["quotations", "invoices", "payments", "deposits", "credit", "catering"];

export type DatasetStatus = "idle" | "loading" | "success" | "error";

export interface DatasetState<T = unknown> {
  data: T | undefined;
  status: DatasetStatus;
  error: string;
  /** The API asked for account verification before this dataset is readable. */
  restricted: boolean;
  updatedAt: number;
}

export interface AccountStats {
  requests: number;
  deduped: number;
  cacheHits: number;
  bootstrapMs: number | null;
  criticalMs: number | null;
}

export interface CustomerAccountSnapshot {
  customerId: number | null;
  datasets: Record<DatasetKey, DatasetState>;
  bootstrapped: boolean;
  bootstrapping: boolean;
  stats: AccountStats;
}

export type DatasetFetcher = <T>(key: DatasetKey) => Promise<T | undefined>;

type Listener = () => void;

function emptyDataset(): DatasetState {
  return { data: undefined, status: "idle", error: "", restricted: false, updatedAt: 0 };
}

function emptyDatasets(): Record<DatasetKey, DatasetState> {
  return DATASET_KEYS.reduce((acc, key) => {
    acc[key] = emptyDataset();
    return acc;
  }, {} as Record<DatasetKey, DatasetState>);
}

function now(): number {
  return typeof performance !== "undefined" ? performance.now() : Date.now();
}

export class CustomerAccountStore {
  private customerId: number | null = null;
  private datasets = emptyDatasets();
  private inflight: Partial<Record<DatasetKey, Promise<unknown>>> = {};
  private listeners = new Set<Listener>();
  private bootstrapping: Promise<void> | null = null;
  private bootstrapped = false;
  private generation = 0;
  private stats: AccountStats = { requests: 0, deduped: 0, cacheHits: 0, bootstrapMs: null, criticalMs: null };
  private snapshot: CustomerAccountSnapshot = this.buildSnapshot();
  private readonly fetchDataset: DatasetFetcher;
  private readonly persistProfile?: (profile: CustomerProfileRecord) => void;

  constructor(fetchDataset: DatasetFetcher, persistProfile?: (profile: CustomerProfileRecord) => void) {
    this.fetchDataset = fetchDataset;
    this.persistProfile = persistProfile;
  }

  private buildSnapshot(): CustomerAccountSnapshot {
    return {
      customerId: this.customerId,
      datasets: { ...this.datasets },
      bootstrapped: this.bootstrapped,
      bootstrapping: this.bootstrapping !== null,
      stats: { ...this.stats },
    };
  }

  subscribe = (listener: Listener): (() => void) => {
    this.listeners.add(listener);
    return () => {
      this.listeners.delete(listener);
    };
  };

  getSnapshot = (): CustomerAccountSnapshot => this.snapshot;

  private emit(): void {
    this.snapshot = this.buildSnapshot();
    for (const listener of this.listeners) listener();
  }

  /** Begin a session for one customer, resetting anything held for another. */
  start(customerId: number | null): void {
    if (this.customerId === customerId && this.datasets.profile.status !== "idle") return;
    this.reset();
    this.customerId = customerId;
    this.emit();
  }

  /** Seed the profile from the login response so the account opens instantly. */
  seedLogin(customer: CustomerProfileRecord): void {
    this.start(customer.id);
    this.patch("profile", { data: customer, status: "success", error: "", updatedAt: Date.now() });
    this.persistProfile?.(customer);
  }

  reset(): void {
    this.generation += 1;
    this.customerId = null;
    this.datasets = emptyDatasets();
    this.inflight = {};
    this.bootstrapping = null;
    this.bootstrapped = false;
    this.stats = { requests: 0, deduped: 0, cacheHits: 0, bootstrapMs: null, criticalMs: null };
    this.emit();
  }

  /** Drop cached data so the next read is authoritative. */
  invalidate(keys?: DatasetKey[]): void {
    const target = keys ?? DATASET_KEYS;
    for (const key of target) {
      this.datasets[key] = emptyDataset();
      delete this.inflight[key];
    }
    this.bootstrapped = false;
    this.emit();
  }

  private patch(key: DatasetKey, patch: Partial<DatasetState>): void {
    this.datasets[key] = { ...this.datasets[key], ...patch };
    this.emit();
  }

  get<T = unknown>(key: DatasetKey): T | undefined {
    return this.datasets[key].data as T | undefined;
  }

  has(key: DatasetKey): boolean {
    return this.datasets[key].status === "success";
  }

  set<T>(key: DatasetKey, data: T): void {
    this.patch(key, { data, status: "success", error: "", restricted: false, updatedAt: Date.now() });
    if (key === "profile" && data) this.persistProfile?.(data as unknown as CustomerProfileRecord);
  }

  /**
   * Read a dataset, reusing a loaded copy, joining an in-flight request, or
   * loading it. `force` re-reads while keeping the current data visible.
   */
  async ensure<T = unknown>(key: DatasetKey, force = false): Promise<T | undefined> {
    // A known-unverified account cannot read the gated datasets. Report the
    // gate instead of spending a request that is certain to be refused.
    if (VERIFIED_ONLY_DATASETS.includes(key)) {
      const profile = this.datasets.profile.data as CustomerProfileRecord | undefined;
      if (profile && !this.isVerified(profile)) {
        this.patch(key, { status: "error", restricted: true, error: "" });
        return undefined;
      }
    }

    const pending = this.inflight[key];
    if (pending) {
      this.stats.deduped += 1;
      this.emit();
      return pending as Promise<T | undefined>;
    }
    if (!force && this.datasets[key].status === "success") {
      this.stats.cacheHits += 1;
      this.emit();
      return this.datasets[key].data as T | undefined;
    }
    const generation = this.generation;
    const promise = this.load<T>(key, generation);
    this.inflight[key] = promise;
    try {
      return await promise;
    } finally {
      if (this.inflight[key] === promise) delete this.inflight[key];
    }
  }

  private async load<T>(key: DatasetKey, generation: number): Promise<T | undefined> {
    const current = this.datasets[key];
    // Keep whatever is already on screen while a background read runs.
    this.patch(key, { status: current.data === undefined ? "loading" : current.status, error: "" });
    this.stats.requests += 1;
    this.emit();

    try {
      const data = await this.fetchDataset<T>(key);
      if (generation !== this.generation) return undefined;
      this.patch(key, { data, status: "success", error: "", restricted: false, updatedAt: Date.now() });
      if (key === "profile" && data) this.persistProfile?.(data as unknown as CustomerProfileRecord);
      return data;
    } catch (cause) {
      if (generation !== this.generation) return undefined;
      const restricted = verificationGate(cause);
      this.patch(key, {
        status: "error",
        restricted,
        // A transient failure keeps the last good copy on screen.
        data: current.data,
        error: restricted || current.data !== undefined ? "" : "This section could not be loaded. Please retry.",
      });
      throw cause;
    }
  }

  /** Progressive login bootstrap: critical identity first, then the rest. */
  async bootstrap(): Promise<void> {
    if (!this.customerId) return;
    if (this.bootstrapping) return this.bootstrapping;

    const started = now();
    this.bootstrapping = (async () => {
      await Promise.allSettled([this.ensure("profile"), this.ensure("portals"), this.ensure("orders")]);
      this.stats.criticalMs = Math.round(now() - started);
      this.emit();

      const profile = this.datasets.profile.data as CustomerProfileRecord | undefined;
      const secondary: DatasetKey[] = ["addresses", "reservations", "notifications", "loyalty"];
      if (this.isVerified(profile)) secondary.push(...VERIFIED_ONLY_DATASETS);
      await Promise.allSettled(secondary.map((key) => this.ensure(key)));

      this.stats.bootstrapMs = Math.round(now() - started);
      this.bootstrapped = true;
      this.bootstrapping = null;
      this.emit();
    })();

    return this.bootstrapping;
  }

  /** Load gated datasets once the account becomes fully verified. */
  private async loadGatedIfEligible(): Promise<void> {
    const profile = this.datasets.profile.data as CustomerProfileRecord | undefined;
    if (!this.isVerified(profile)) return;
    await Promise.allSettled(VERIFIED_ONLY_DATASETS.map((key) => this.ensure(key)));
  }

  private isVerified(profile?: CustomerProfileRecord): boolean {
    return Boolean(profile?.email_verified_at && profile?.phone_verified_at);
  }

  /** Apply a private real-time signal by re-reading only the named dataset. */
  applyRealtime(resource: string): void {
    const mapping: Record<string, DatasetKey[]> = {
      profile: ["profile"],
      addresses: ["addresses"],
      orders: ["orders"],
      reservations: ["reservations"],
      quotations: ["quotations"],
      invoices: ["invoices"],
      payments: ["payments"],
      deposits: ["deposits"],
      credit: ["credit"],
      catering: ["catering"],
      loyalty: ["loyalty"],
      notifications: ["notifications"],
    };

    const keys = mapping[resource] ?? [];
    const refreshes = keys.map((key) => this.ensure(key, true).catch(() => undefined));
    // A profile change may have completed verification, which unlocks the
    // gated financial datasets. Evaluate that once the fresh profile is in.
    if (resource === "profile") {
      void Promise.all(refreshes).then(() => this.loadGatedIfEligible()).catch(() => undefined);
    }
  }

  getStats(): AccountStats {
    return { ...this.stats };
  }
}
