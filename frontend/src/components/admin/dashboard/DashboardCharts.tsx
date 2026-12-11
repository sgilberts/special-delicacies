import { useId } from "react";
import {
  Area,
  AreaChart,
  Bar,
  BarChart,
  CartesianGrid,
  Cell,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts";
import { ResponsivePie } from "@nivo/pie";
import { useTheme } from "@/app/providers/useTheme";
import { useAccent } from "@/app/providers/useAccent";
import { buildAccentTokens } from "@/lib/color";

type Tone = "light" | "dark" | "high-contrast";

function palette(resolved: Tone, accentHex: string) {
  const tokens = buildAccentTokens(accentHex, resolved);
  if (resolved === "high-contrast") {
    return {
      accent: tokens.accent,
      success: "#5EEAD4",
      warning: "#FFE17D",
      danger: "#FCA5A5",
      gold: "#FFE17D",
      info: "#93C5FD",
      grid: "rgba(255,255,255,0.35)",
      text: "#FFFFFF",
      surface: "#0E0E0E",
      border: "#FFFFFF",
    };
  }
  return resolved === "dark"
    ? {
        accent: tokens.accent,
        success: "#34d399",
        warning: "#fbbf24",
        danger: "#f87171",
        gold: tokens.highlight,
        info: "#6b8fa8",
        grid: "rgba(255,255,255,0.10)",
        text: "#b5a99e",
        surface: "#1e1916",
        border: "rgba(255,255,255,0.14)",
      }
    : {
        accent: tokens.accent,
        success: "#15803d",
        warning: "#d97706",
        danger: "#dc2626",
        gold: tokens.highlight,
        info: "#6b8fa8",
        grid: "rgba(27,20,16,0.08)",
        text: "#685b51",
        surface: "#ffffff",
        border: "rgba(27,20,16,0.12)",
      };
}

function ChartEmpty({ message }: { message: string }) {
  return (
    <div className="grid min-h-[220px] place-items-center rounded-xl border border-dashed border-[var(--color-border)] p-6 text-center">
      <p className="text-sm text-[var(--color-text-secondary)]">{message}</p>
    </div>
  );
}

function moneyTick(value: number) {
  if (value >= 1000) return `GH₵${(value / 1000).toFixed(value >= 10000 ? 0 : 1)}k`;
  return `GH₵${value}`;
}

export type TrendPoint = { date: string; orders: number; revenue: string | null };
export type SlicePoint = { label: string; count: number };

export function SalesTrendChart({ data, showRevenue }: { data: TrendPoint[]; showRevenue: boolean }) {
  const { resolvedTheme } = useTheme();
  const { accent } = useAccent();
  const colors = palette(resolvedTheme, accent);
  const gradientId = useId().replace(/:/g, "");
  const hasData = data.some((point) => point.orders > 0);

  if (!hasData) return <ChartEmpty message="No orders were recorded in this period yet." />;

  const chartData = data.map((point) => ({
    ...point,
    label: new Date(`${point.date}T00:00:00`).toLocaleDateString(undefined, { day: "2-digit", month: "short" }),
    revenueValue: Number(point.revenue ?? 0),
  }));

  return (
    <div className="h-[260px] w-full">
      <ResponsiveContainer width="100%" height="100%">
        <AreaChart data={chartData} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
          <defs>
            <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor={colors.accent} stopOpacity={0.38} />
              <stop offset="100%" stopColor={colors.accent} stopOpacity={0.02} />
            </linearGradient>
          </defs>
          <CartesianGrid stroke={colors.grid} vertical={false} />
          <XAxis dataKey="label" tick={{ fill: colors.text, fontSize: 11 }} tickLine={false} axisLine={{ stroke: colors.grid }} minTickGap={18} />
          <YAxis
            tick={{ fill: colors.text, fontSize: 11 }}
            tickLine={false}
            axisLine={false}
            width={showRevenue ? 64 : 36}
            tickFormatter={showRevenue ? moneyTick : undefined}
            allowDecimals={false}
          />
          <Tooltip
            contentStyle={{ background: colors.surface, border: `1px solid ${colors.border}`, borderRadius: 12, color: colors.text, fontSize: 12 }}
            formatter={(value: number | string, name: string) =>
              name === "revenueValue" ? [`GH₵ ${Number(value).toFixed(2)}`, "Revenue"] : [value, "Orders"]
            }
          />
          {showRevenue ? (
            <Area type="monotone" dataKey="revenueValue" stroke={colors.accent} strokeWidth={2.5} fill={`url(#${gradientId})`} />
          ) : (
            <Area type="monotone" dataKey="orders" stroke={colors.accent} strokeWidth={2.5} fill={`url(#${gradientId})`} />
          )}
        </AreaChart>
      </ResponsiveContainer>
    </div>
  );
}

const SLICE_COLORS = (colors: ReturnType<typeof palette>) => [colors.accent, colors.success, colors.warning, colors.gold, colors.danger, colors.info];

export function CompositionDonut({ data }: { data: SlicePoint[] }) {
  const { resolvedTheme } = useTheme();
  const { accent } = useAccent();
  const colors = palette(resolvedTheme, accent);
  const slices = data.filter((point) => point.count > 0).map((point, index) => ({
    id: point.label,
    label: point.label,
    value: point.count,
    color: SLICE_COLORS(colors)[index % SLICE_COLORS(colors).length],
  }));

  if (!slices.length) return <ChartEmpty message="Nothing to break down in this period yet." />;

  return (
    <div className="h-[260px] w-full">
      <ResponsivePie
        data={slices}
        margin={{ top: 12, right: 12, bottom: 12, left: 12 }}
        innerRadius={0.58}
        padAngle={1.5}
        cornerRadius={4}
        colors={slices.map((slice) => slice.color)}
        borderWidth={0}
        enableArcLinkLabels={false}
        arcLabelsSkipAngle={18}
        arcLabelsTextColor={resolvedTheme === "light" ? "#ffffff" : "#050505"}
        theme={{
          text: { fill: colors.text, fontSize: 11 },
          tooltip: { container: { background: colors.surface, color: colors.text, border: `1px solid ${colors.border}`, borderRadius: 10 } },
        }}
        legends={[
          {
            anchor: "bottom",
            direction: "row",
            justify: false,
            translateX: 0,
            translateY: 28,
            itemsSpacing: 10,
            itemWidth: 92,
            itemHeight: 14,
            itemTextColor: colors.text,
            symbolSize: 9,
            symbolShape: "circle",
          },
        ]}
      />
    </div>
  );
}

export function TopItemsBar({ data, showRevenue }: { data: Array<{ name: string; quantity: number; revenue: string | null }>; showRevenue: boolean }) {
  const { resolvedTheme } = useTheme();
  const { accent } = useAccent();
  const colors = palette(resolvedTheme, accent);
  if (!data.length) return <ChartEmpty message="No menu items have been ordered in this period yet." />;

  const chartData = data.map((item) => ({ ...item, revenueValue: Number(item.revenue ?? 0) }));

  return (
    <div className="h-[280px] w-full">
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={chartData} layout="vertical" margin={{ top: 4, right: 16, left: 0, bottom: 0 }}>
          <CartesianGrid stroke={colors.grid} horizontal={false} />
          <XAxis type="number" tick={{ fill: colors.text, fontSize: 11 }} tickLine={false} axisLine={false} allowDecimals={false} />
          <YAxis type="category" dataKey="name" width={128} tick={{ fill: colors.text, fontSize: 11 }} tickLine={false} axisLine={false} />
          <Tooltip
            contentStyle={{ background: colors.surface, border: `1px solid ${colors.border}`, borderRadius: 12, color: colors.text, fontSize: 12 }}
            formatter={(value: number | string, name: string) =>
              name === "revenueValue" ? [`GH₵ ${Number(value).toFixed(2)}`, "Revenue"] : [value, "Quantity"]
            }
          />
          <Bar dataKey={showRevenue ? "revenueValue" : "quantity"} radius={[0, 6, 6, 0]} fill={colors.accent}>
            {chartData.map((entry, index) => (
              <Cell key={entry.name} fill={index === 0 ? colors.accent : colors.gold} />
            ))}
          </Bar>
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

export function CategorySalesBar({ data }: { data: Array<{ category: string; quantity: number }> }) {
  const { resolvedTheme } = useTheme();
  const { accent } = useAccent();
  const colors = palette(resolvedTheme, accent);
  if (!data.length) return <ChartEmpty message="No category sales in this period yet." />;

  return (
    <div className="h-[260px] w-full">
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={data} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
          <CartesianGrid stroke={colors.grid} vertical={false} />
          <XAxis dataKey="category" tick={{ fill: colors.text, fontSize: 11 }} tickLine={false} axisLine={{ stroke: colors.grid }} interval={0} angle={-18} textAnchor="end" height={54} />
          <YAxis tick={{ fill: colors.text, fontSize: 11 }} tickLine={false} axisLine={false} allowDecimals={false} />
          <Tooltip contentStyle={{ background: colors.surface, border: `1px solid ${colors.border}`, borderRadius: 12, color: colors.text, fontSize: 12 }} />
          <Bar dataKey="quantity" name="Items sold" radius={[6, 6, 0, 0]} fill={colors.success} />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}
