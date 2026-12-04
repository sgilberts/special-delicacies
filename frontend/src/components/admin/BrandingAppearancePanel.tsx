import { useCallback, useEffect, useState } from "react";
import { CheckCircle, AlertCircle, Palette, Save, Sparkles, Eye, Mail } from "lucide-react";
import api, { cachedGet } from "@/lib/api";
import type { ApiResponse } from "@/types/api";
import { useAuth } from "@/app/providers/useAuth";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { ACCENT_PRESETS, DEFAULT_ACCENT } from "@/lib/accentPalette";
import { normalizeHex, readableInk } from "@/lib/color";
import BrandedLoader from "@/components/ui/BrandedLoader";

interface SettingItem {
  id: number;
  key: string;
  value: string | null;
  group: string;
}

/**
 * Administrator controls for the two brand-wide surfaces: the bootstrap loader
 * and the default brand accent, plus the restaurant locality the AI culinary
 * workspace researches from.
 *
 * Everything is written through the existing settings endpoint and audited
 * there. After a save the app re-reads the public brand payload, so the public
 * website, the customer portal and every staff screen pick up the change
 * without a reload or a rebuild.
 */
export default function BrandingAppearancePanel() {
  const { user } = useAuth();
  const { content } = useRestaurantContent();

  const canView = hasAnyPermission(user?.permissions, ["settings.view", "settings.manage"], user?.roles);
  const canManage = hasAnyPermission(user?.permissions, ["settings.manage"], user?.roles);

  const [loaderEnabled, setLoaderEnabled] = useState(true);
  const [accent, setAccent] = useState(DEFAULT_ACCENT);
  const [city, setCity] = useState("");
  const [country, setCountry] = useState("");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [previewKey, setPreviewKey] = useState(0);
  const [previewBusy, setPreviewBusy] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  /** Render a shared branded e-mail with sample data. Nothing is sent. */
  const openEmailPreview = async (template: string) => {
    setPreviewBusy(template);
    setError(null);
    try {
      const res = await api.get<string>(`/admin/content/email-preview/${template}`, { responseType: "text" });
      const url = URL.createObjectURL(new Blob([res.data], { type: "text/html" }));
      window.open(url, "_blank", "noopener");
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch {
      setError("The e-mail preview could not be rendered.");
    } finally {
      setPreviewBusy(null);
    }
  };

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await cachedGet<ApiResponse<SettingItem[]>>("/admin/settings", 10_000);
      const map: Record<string, string | null> = {};
      (res.data.data ?? []).forEach((setting) => {
        map[setting.key] = setting.value;
      });
      setLoaderEnabled(map.page_loader_enabled !== "false");
      setAccent(normalizeHex(map.theme_accent_color ?? "") ?? DEFAULT_ACCENT);
      setCity(map.restaurant_city ?? "");
      setCountry(map.restaurant_country ?? "");
    } catch {
      setError("The brand settings could not be loaded.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (canView) void load();
  }, [canView, load]);

  async function save() {
    setSaving(true);
    setError(null);
    setMessage(null);
    try {
      const res = await api.put<ApiResponse<SettingItem[]>>("/admin/settings", {
        settings: [
          { key: "page_loader_enabled", value: loaderEnabled ? "true" : "false", group: "branding" },
          { key: "theme_accent_color", value: normalizeHex(accent) ?? DEFAULT_ACCENT, group: "branding" },
          { key: "restaurant_city", value: city.trim(), group: "general" },
          { key: "restaurant_country", value: country.trim(), group: "general" },
        ],
      });
      if (res.data.success) {
        setMessage("Brand settings saved. Every surface, including the public website, now uses them.");
        // Re-read the public brand payload in this tab and any other open tab.
        window.dispatchEvent(new Event("restaurant-content-updated"));
      }
    } catch (err: unknown) {
      const detail = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(detail ?? "The brand settings could not be saved.");
    } finally {
      setSaving(false);
    }
  }

  if (!canView) return null;

  const accentHex = normalizeHex(accent) ?? DEFAULT_ACCENT;

  return (
    <div className="space-y-4 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xs">
      <div className="flex items-start justify-between gap-3">
        <div>
          <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
            <Palette size={18} className="text-[var(--color-accent)]" />
            Brand Appearance &amp; Loader
          </h2>
          <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
            The default brand colour and the branded loading screen, applied across the public website, the customer
            portal and every staff workspace.
          </p>
        </div>
      </div>

      {message ? (
        <div className="flex items-center gap-2 rounded-xl border border-[var(--color-success)]/30 bg-[var(--color-surface-secondary)] p-3 text-xs font-semibold text-[var(--color-text)]">
          <CheckCircle className="h-4 w-4 shrink-0 text-[var(--color-success)]" aria-hidden="true" />
          {message}
        </div>
      ) : null}
      {error ? (
        <div className="flex items-center gap-2 rounded-xl border border-[var(--color-danger)]/40 p-3 text-xs font-semibold text-[var(--color-text)]">
          <AlertCircle className="h-4 w-4 shrink-0 text-[var(--color-danger)]" aria-hidden="true" />
          {error}
        </div>
      ) : null}

      {loading ? (
        <p className="text-xs text-[var(--color-text-secondary)]">Loading brand settings…</p>
      ) : (
        <>
          {/* Branded loader */}
          <div className="rounded-xl border border-[var(--color-border)] p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="text-xs font-bold text-[var(--color-text)]">Branded page loader</p>
                <p className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">
                  Shows the restaurant logo while the app prepares its first screen. Ordinary page changes keep their
                  quiet route feedback.
                </p>
              </div>
              <label className="inline-flex cursor-pointer items-center gap-2 text-xs font-bold text-[var(--color-text)]">
                <input
                  type="checkbox"
                  checked={loaderEnabled}
                  disabled={!canManage}
                  onChange={(event) => setLoaderEnabled(event.target.checked)}
                  className="h-4 w-4 rounded"
                  aria-label="Enable the branded page loader"
                />
                {loaderEnabled ? "Enabled" : "Disabled"}
              </label>
            </div>

            <div className="mt-3 flex flex-col gap-3 sm:flex-row sm:items-center">
              <div className="min-w-0 flex-1 overflow-hidden rounded-xl border border-[var(--color-border)] bg-[var(--color-background)]">
                {loaderEnabled ? (
                  <div className="relative h-[190px] overflow-hidden">
                    <BrandedLoader
                      key={previewKey}
                      variant="preview"
                      logoUrl={content.restaurant_logo}
                      brandName={content.restaurant_name}
                    />
                  </div>
                ) : (
                  <div className="grid h-[190px] place-items-center px-4 text-center text-[11px] text-[var(--color-text-secondary)]">
                    The branded loader is off. The app still waits for the session, but shows only the plain theme
                    surface.
                  </div>
                )}
              </div>
              <button
                type="button"
                onClick={() => setPreviewKey((key) => key + 1)}
                className="inline-flex items-center justify-center gap-2 rounded-xl border border-[var(--color-border)] px-3.5 py-2 text-xs font-semibold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)]"
              >
                <Eye size={14} aria-hidden="true" /> Preview again
              </button>
            </div>
            <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">
              Preview uses the logo configured above — {content.restaurant_logo ? "your uploaded logo" : "the brand tile, because no logo is uploaded yet"}.
            </p>
          </div>

          {/* Shared branded e-mail templates */}
          <div className="rounded-xl border border-[var(--color-border)] p-4">
            <p className="flex items-center gap-2 text-xs font-bold text-[var(--color-text)]">
              <Mail size={14} className="text-[var(--color-accent)]" aria-hidden="true" />
              Customer e-mail templates
            </p>
            <p className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">
              Every customer e-mail uses the restaurant logo and accent colour above. Open a sample render — nothing is
              sent.
            </p>
            <div className="mt-3 flex flex-wrap gap-2">
              {[
                { id: "otp", label: "Verification code" },
                { id: "password-recovery", label: "Password reset" },
                { id: "notification", label: "Order & account" },
                { id: "reservation", label: "Reservation" },
              ].map((template) => (
                <button
                  key={template.id}
                  type="button"
                  disabled={previewBusy !== null}
                  onClick={() => void openEmailPreview(template.id)}
                  className="inline-flex items-center gap-2 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-semibold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)] disabled:opacity-60"
                >
                  <Eye size={13} aria-hidden="true" />
                  {previewBusy === template.id ? "Opening…" : template.label}
                </button>
              ))}
            </div>
          </div>

          {/* Default brand colour */}
          <div className="rounded-xl border border-[var(--color-border)] p-4">
            <p className="text-xs font-bold text-[var(--color-text)]">Default brand colour</p>
            <p className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">
              Applies to visitors and staff who have not chosen a personal accent. A personal choice always wins.
            </p>
            <div className="mt-3 flex flex-wrap items-center gap-2">
              {ACCENT_PRESETS.map((preset) => {
                const active = accentHex === preset.hex;
                return (
                  <button
                    key={preset.id}
                    type="button"
                    disabled={!canManage}
                    onClick={() => setAccent(preset.hex)}
                    title={preset.name}
                    aria-label={preset.name}
                    aria-pressed={active}
                    className="relative grid h-9 w-9 place-items-center rounded-full transition-transform hover:scale-105 disabled:opacity-50"
                    style={{
                      background: preset.hex,
                      boxShadow: active
                        ? `0 0 0 2px var(--color-surface), 0 0 0 4px ${preset.hex}`
                        : "inset 0 0 0 1px rgba(0,0,0,0.12)",
                    }}
                  >
                    {active ? <CheckCircle className="h-4 w-4" style={{ color: readableInk(preset.hex) }} /> : null}
                  </button>
                );
              })}
              <label className="ml-1 inline-flex items-center gap-2 text-xs font-semibold text-[var(--color-text-secondary)]">
                Custom
                <input
                  type="color"
                  value={accentHex}
                  disabled={!canManage}
                  onChange={(event) => setAccent(event.target.value)}
                  className="h-8 w-10 cursor-pointer rounded-md border border-[var(--color-border)] bg-transparent"
                  aria-label="Default brand colour"
                />
                <span className="font-mono text-[11px] uppercase">{accentHex}</span>
              </label>
            </div>
          </div>

          {/* Culinary locality */}
          <div className="rounded-xl border border-[var(--color-border)] p-4">
            <p className="flex items-center gap-2 text-xs font-bold text-[var(--color-text)]">
              <Sparkles size={14} className="text-[var(--color-accent)]" aria-hidden="true" /> Restaurant locality
            </p>
            <p className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">
              AI Culinary Intelligence researches the local food environment of this place. Leave it blank and the
              workspace asks for it instead of guessing.
            </p>
            <div className="mt-3 grid gap-3 sm:grid-cols-2">
              <label className="block text-[11px] font-semibold text-[var(--color-text-secondary)]">
                City
                <input
                  type="text"
                  value={city}
                  disabled={!canManage}
                  onChange={(event) => setCity(event.target.value)}
                  placeholder="e.g. Accra"
                  className="sd-input mt-1"
                />
              </label>
              <label className="block text-[11px] font-semibold text-[var(--color-text-secondary)]">
                Country
                <input
                  type="text"
                  value={country}
                  disabled={!canManage}
                  onChange={(event) => setCountry(event.target.value)}
                  placeholder="e.g. Ghana"
                  className="sd-input mt-1"
                />
              </label>
            </div>
          </div>

          <div className="flex items-center justify-between gap-3">
            <p className="text-[11px] text-[var(--color-text-secondary)]">
              {canManage ? "Changes are audited and applied without a rebuild." : "You can view these settings but not change them."}
            </p>
            <button
              type="button"
              onClick={() => void save()}
              disabled={!canManage || saving}
              className="inline-flex items-center gap-2 rounded-xl bg-[var(--color-accent)] px-5 py-2.5 text-sm font-semibold text-[var(--color-on-accent)] transition-opacity disabled:opacity-50"
            >
              <Save size={16} aria-hidden="true" />
              {saving ? "Saving…" : "Save brand settings"}
            </button>
          </div>
        </>
      )}
    </div>
  );
}
