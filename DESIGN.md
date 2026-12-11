---
name: Special Delicacies — Warm Hospitality Design System
description: Editorial Ghanaian hospitality and operations design system for Special Delicacies across Accra, pairing warm espresso, terracotta copper, and sunset spice accents with Plus Jakarta Sans and Inter across System, Light, Dark, and High Contrast modes.
projectId: projects/487929077525621119
designSystemAsset: assets/canvas_node_node_1482204800457014999
themeModes:
  - system
  - light
  - dark
  - high-contrast
colors:
  # Default (Light) Core Tokens
  background: '#FAF7F2'
  surface: '#FFFFFF'
  surface-secondary: '#F2ECE4'
  surface-elevated: '#FFFFFF'
  input-background: '#FFFFFF'
  border: '#E8DED3'
  text: '#1F1916'
  text-secondary: '#685C53'
  primary: '#2A1E17'
  on-primary: '#FFFFFF'
  accent: '#BD7048'
  on-accent: '#1F1916'
  # Mode 1: Light Mode (Sunlit Warm Alabaster)
  light:
    background: '#FAF7F2'
    surface: '#FFFFFF'
    surface-secondary: '#F2ECE4'
    surface-elevated: '#FFFFFF'
    input-background: '#FFFFFF'
    border: '#E8DED3'
    text: '#1F1916'
    text-secondary: '#685C53'
    primary: '#2A1E17'
    on-primary: '#FFFFFF'
    accent: '#BD7048'
    accent-hover: '#A95D38'
    on-accent: '#1F1916'
    focus-ring: 'rgba(189, 112, 72, 0.35)'
    glass-surface: 'rgba(255, 255, 255, 0.88)'
    glass-border: 'rgba(232, 222, 211, 0.85)'
  # Mode 2: Dark Mode (Deep Roasted Cocoa)
  dark:
    background: '#14110F'
    surface: '#1D1815'
    surface-secondary: '#28211D'
    surface-elevated: '#241E1A'
    input-background: '#171310'
    border: '#362D27'
    text: '#F5F0EA'
    text-secondary: '#B4A89E'
    primary: '#F2EDE6'
    on-primary: '#14110F'
    accent: '#D58C63'
    accent-hover: '#E5A17A'
    on-accent: '#14110F'
    focus-ring: 'rgba(213, 140, 99, 0.40)'
    glass-surface: 'rgba(29, 24, 21, 0.88)'
    glass-border: 'rgba(54, 45, 39, 0.85)'
  # Mode 3: High Contrast Mode (WCAG AAA Obsidian & Ivory)
  high-contrast:
    background: '#050505'
    surface: '#0E0E0E'
    surface-secondary: '#1A1A1A'
    surface-elevated: '#141414'
    input-background: '#000000'
    border: '#FFFFFF'
    text: '#FFFFFF'
    text-secondary: '#E5E5E5'
    primary: '#FFE17D'
    on-primary: '#050505'
    accent: '#FF9E5E'
    accent-hover: '#FFB885'
    on-accent: '#050505'
    focus-ring: '#FFE17D'
    glass-surface: '#0E0E0E'
    glass-border: '#FFFFFF'
  # Brand & Switchable Accent Presets (6)
  brand-copper: '#BD7048'
  highlight-gold: '#D8AA65'
  saffron-gold: '#B8860B'
  herb-emerald: '#15803D'
  spiced-crimson: '#B91C1C'
  coastal-blue: '#1D4ED8'
  velvet-plum: '#7E22CE'
  # Hospitality & Category Accents
  saffron: '#F5A623'
  chili: '#E5484D'
  basil: '#3FA36B'
  ocean: '#2BA6B8'
  plum: '#8E5BD1'
  mango: '#FF8A3D'
  # Operational & Order Status Tokens
  status-pending: '#D97706'
  status-confirmed: '#2563EB'
  status-preparing: '#EA580C'
  status-ready: '#059669'
  status-delivery: '#0891B2'
  status-delivered: '#0D9488'
  status-completed: '#16A34A'
  status-cancelled: '#E11D48'
gradients:
  sunset-spice: 'linear-gradient(135deg, #BD7048 0%, #E08A4F 50%, #D8AA65 100%)'
  sunset-spice-hc: 'linear-gradient(135deg, #FF9E5E 0%, #FFE17D 100%)'
typography:
  display-lg:
    fontFamily: Plus Jakarta Sans
    fontSize: 52px
    fontWeight: '800'
    lineHeight: 58px
    letterSpacing: -1px
  display-lg-mobile:
    fontFamily: Plus Jakarta Sans
    fontSize: 32px
    fontWeight: '800'
    lineHeight: 38px
    letterSpacing: -0.5px
  headline-lg:
    fontFamily: Plus Jakarta Sans
    fontSize: 36px
    fontWeight: '700'
    lineHeight: 42px
    letterSpacing: -0.5px
  headline-lg-mobile:
    fontFamily: Plus Jakarta Sans
    fontSize: 26px
    fontWeight: '700'
    lineHeight: 32px
    letterSpacing: -0.25px
  headline-md:
    fontFamily: Plus Jakarta Sans
    fontSize: 24px
    fontWeight: '700'
    lineHeight: 30px
    letterSpacing: -0.25px
  headline-sm:
    fontFamily: Plus Jakarta Sans
    fontSize: 18px
    fontWeight: '700'
    lineHeight: 24px
    letterSpacing: 0px
  body-lg:
    fontFamily: Inter
    fontSize: 16px
    fontWeight: '400'
    lineHeight: 24px
    letterSpacing: 0px
  body-md:
    fontFamily: Inter
    fontSize: 14px
    fontWeight: '400'
    lineHeight: 21px
    letterSpacing: 0px
  label-lg:
    fontFamily: Inter
    fontSize: 14px
    fontWeight: '600'
    lineHeight: 20px
    letterSpacing: 0px
  label-sm:
    fontFamily: Inter
    fontSize: 12px
    fontWeight: '600'
    lineHeight: 16px
    letterSpacing: 0.25px
rounded:
  sm: 4px
  DEFAULT: 12px
  md: 12px
  lg: 20px
  xl: 28px
  full: 9999px
spacing:
  unit: 4px
  gutter-xs: 4px
  gutter-sm: 8px
  gutter-md: 16px
  gutter-lg: 24px
  gutter-xl: 32px
  section: 56px
  page-margin: 24px
motion:
  state-change:
    duration: 150ms
    delay: 0ms
    timingFunction: ease-out
  surface-enter:
    duration: 250ms
    delay: 0ms
    timingFunction: cubic-bezier(0.2, 0, 0, 1)
  surface-exit:
    duration: 150ms
    delay: 0ms
    timingFunction: cubic-bezier(0.3, 0, 1, 1)
  spring-tactile:
    type: spring
    stiffness: 420
    damping: 30
  sheet-swipe:
    dragElastic: 0.2
    dismissOffsetPx: 110
charts:
  library: Recharts + Nivo Pie
  series-light: ['#BD7048', '#2BA6B8', '#3FA36B', '#F5A623', '#8E5BD1', '#E5484D']
  series-dark: ['#D58C63', '#38BDF8', '#34D399', '#FBBF24', '#A78BFA', '#F87171']
  series-high-contrast: ['#FFE17D', '#5EEAD4', '#FF9E5E', '#93C5FD', '#F9A8D4', '#FCA5A5']
---

# Design System: Special Delicacies Platform Redesign

**Project ID:** `projects/487929077525621119`  
**Design System Asset:** `assets/canvas_node_node_1482204800457014999` (*Special Delicacies — Design System*)

---

## 1. Visual Theme & Atmosphere

Special Delicacies is Accra's premier Ghanaian dining, charcoal grill, takeaway, home delivery, catering, and corporate & school meal platform, paired with a full-spectrum operations admin console. The visual language balances **warm editorial hospitality** on the public storefront (inspired by modern culinary showcase flow—split hero sliders, tabbed dish discovery, quick-add bag drawers, and layered heritage storytelling) with **high-clarity operational precision** inside the staff workspace.

Every theme mode is a first-class citizen across desktop (`1440px`), laptop (`1280px`), tablet (`834px`), and mobile (`390px`) viewports:
- **System Mode (`system`):** Automatically synchronizes with OS `prefers-color-scheme` (`light` or `dark`) and updates live without page reload.
- **Light Mode (`light`):** Sunlit warm alabaster (`#FAF7F2`), crisp porcelain cards (`#FFFFFF`), toasted sand secondary surfaces (`#F2ECE4`), and warm oat borders (`#E8DED3`).
- **Dark Mode (`dark`):** Deep roasted cocoa (`#14110F` — never pure `#000000`), charcoal espresso cards (`#1D1815`), smoked umber secondary surfaces (`#28211D`), and luminous copper accents (`#D58C63`).
- **High Contrast Mode (`high-contrast`):** WCAG AAA obsidian canvas (`#050505`), solid `#0E0E0E` surfaces with crisp `2px` `#FFFFFF` structural borders, high-luminance amber-gold primary (`#FFE17D`) and peach-copper accent (`#FF9E5E`), zero translucent blur leakage, and `2px` `#FFE17D` focus outlines on every interactive element.

---

## 2. Color Palette & Roles

### Primary Foundation (4-Mode System Tokens)

Theme switching updates `data-theme` (`system | light | dark | high-contrast`), `data-resolved-theme` (`light | dark | high-contrast`), and `localStorage` (`special-delicacies-theme` / `sd_theme_mode`).

| Role | Token | Light Mode | Dark Mode | High Contrast Mode | Purpose |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Root Canvas** | `background` | `#FAF7F2` | `#14110F` | `#050505` | Page backdrop |
| **Card Surface** | `surface` | `#FFFFFF` | `#1D1815` | `#0E0E0E` | Cards, headers, sidebars, modals, sheets |
| **Secondary Surface** | `surface-secondary` | `#F2ECE4` | `#28211D` | `#1A1A1A` | Pill tracks, table headers, subtle insets |
| **Input Surface** | `input-background` | `#FFFFFF` | `#171310` | `#000000` | Inputs, selects, textareas |
| **Border / Outline** | `border` | `#E8DED3` (`1px`) | `#362D27` (`1px`) | `#FFFFFF` (`2px`) | Hairlines, dividers, input borders |
| **Primary Text** | `text` | `#1F1916` | `#F5F0EA` | `#FFFFFF` | Headings, dish titles, values |
| **Secondary Text** | `text-secondary` | `#685C53` | `#B4A89E` | `#E5E5E5` | Captions, table headers, helper text |
| **Primary Action** | `primary` | `#2A1E17` | `#F2EDE6` | `#FFE17D` | Solid CTAs, active sidebar links |
| **On Primary** | `on-primary` | `#FFFFFF` | `#14110F` | `#050505` | Ink on `primary` fills |
| **Primary Accent** | `accent` | `#BD7048` | `#D58C63` | `#FF9E5E` | Highlights, active tabs, focus rings |
| **On Accent** | `on-accent` | `#1F1916` | `#14110F` | `#050505` | Ink on accent & Sunset Spice fills |

### Accent & Interactive (Brand, Gradients & 6 Switchable Presets)

The admin **Appearance Customizer** supports 4-mode theme selection (`System`, `Light`, `Dark`, `High Contrast`), **6 accent presets** persisted via `--sd-accent` / `sd_accent_hex`, and custom hex color selection:
- **Sunset Spice (`--sd-sunset`):** `linear-gradient(135deg, #BD7048 0%, #E08A4F 50%, #D8AA65 100%)` (shifts to solid high-contrast `#FFE17D` or `#FF9E5E` with `#050505` ink in `high-contrast` mode).
- **6 Presets:** Brand Copper (`#BD7048`), Saffron Gold (`#B8860B`), Herb Emerald (`#15803D`), Spiced Crimson (`#B91C1C`), Coastal Blue (`#1D4ED8`), Velvet Plum (`#7E22CE`).
- **Highlight Gold (`highlight-gold`):** `#D8AA65`.

### Hospitality, Category & Status Colors

- **Hospitality Accents:** `saffron` (`#F5A623`), `chili` (`#E5484D`), `basil` (`#3FA36B`), `ocean` (`#2BA6B8`), `plum` (`#8E5BD1`), `mango` (`#FF8A3D`) — used at `15%` fill + `30%` border in Light/Dark, and solid `2px` border badges in High Contrast.
- **Order & Operational Statuses:** `status-pending` (`#D97706`), `status-confirmed` (`#2563EB`), `status-preparing` (`#EA580C`), `status-ready` (`#059669`), `status-delivery` (`#0891B2`), `status-delivered` (`#0D9488`), `status-completed` (`#16A34A`), `status-cancelled` (`#E11D48`).

---

## 3. Typography Rules

- **Display & Headings (`Plus Jakarta Sans`, weights `700`/`800`):** `display-lg` (`52px`/`58px`, `-1px`), `display-lg-mobile` (`32px`/`38px`, `-0.5px`), `headline-lg` (`36px`/`42px`, `-0.5px`), `headline-lg-mobile` (`26px`/`32px`, `-0.25px`), `headline-md` (`24px`/`30px`, `-0.25px`), `headline-sm` (`18px`/`24px`).
- **Body & Labels (`Inter`, weights `400`/`500`/`600`):** `body-lg` (`16px`/`24px`), `body-md` (`14px`/`21px`), `label-lg` (`14px`/`20px`, `600`), `label-sm` (`12px`/`16px`, `600`, `0.25px`).
- **Tabular Numerals (`tabular-nums`):** Mandatory on every `GH₵` currency value, order reference (`#SD-*`), KPI stat, timestamp, and chart axis.

---

## 4. Glassmorphism, Elevation & Motion Guidelines

### Glassmorphism & Surface Separation
- **Light & Dark Glass Chrome:** Sticky public header (`72px` desktop / `58px` mobile), admin top bar (`64px`), and floating mobile bottom navigation bar (`.sd-bottom-nav`) use `88%–92%` surface fill (`color-mix(in srgb, var(--color-surface) 88%, transparent)`) with `backdrop-filter: blur(16px) saturate(140%)` and `1px` warm borders (`#E8DED3` / `#362D27`).
- **High Contrast Glass Override:** `backdrop-filter` translucency is disabled (`background: #0E0E0E` solid, `border: 2px solid #FFFFFF`) so overlays and floating bars maintain `>= 14:1` contrast.
- **Modals & Drawers:** Scrim uses `bg-black/55 backdrop-blur-xs` (`bg-black/80` without blur in High Contrast).

### Framer Motion & Tactile Ergonomics
- **Page & Section Entrances:** Subtle opacity + `12px` upward slide (`250ms`, `cubic-bezier(0.2, 0, 0, 1)`), skipped automatically under `prefers-reduced-motion: reduce`.
- **Animated Buttons & Chips:** Tactile `whileHover={{ y: -1 }}` and `whileTap={{ scale: 0.96 }}` spring micro-interactions (`stiffness: 420, damping: 30`), maintaining `>= 44px` minimum hit targets.
- **Swipeable Mobile Drawers (`PublicNavDrawer`, `OrderBagDrawer`, `AdminMobileNav`, `AppearanceCustomizer`):** Vertical bottom sheets (`rounded-t-[28px]`) and right-edge drawers support drag-to-dismiss (`drag="y"` or `drag="x"`, threshold `110px` / velocity trigger) with grab handles (`40px × 4px`).
- **Haptic-Style Mobile Bottom Navigation:** Floating pill bar (`rounded-full`, `h-16`, `bottom-3 inset-x-3`) with spring-animated active indicator pill (`layoutId`), subtle icon scale bounce (`scale: 0.92 → 1.08 → 1.0`), and safe-area bottom clearance (`pb-28`).

---

## 5. Data Visualizations & Real-Time Indicators

- **Chart Libraries:** Recharts (`AreaChart`, `BarChart`) and Nivo (`ResponsivePie` / donut) powered strictly by live backend endpoints (e.g., `/admin/dashboard/analytics`, `/admin/reports`, `/admin/intelligence/*`), never synthetic/hardcoded datasets.
- **Theme-Aware Chart Palettes:**
  - *Light:* `['#BD7048', '#2BA6B8', '#3FA36B', '#F5A623', '#8E5BD1', '#E5484D']`, grid `rgba(27,20,16,0.08)`, tooltip `#FFFFFF`.
  - *Dark:* `['#D58C63', '#38BDF8', '#34D399', '#FBBF24', '#A78BFA', '#F87171']`, grid `rgba(255,255,255,0.10)`, tooltip `#1D1815`.
  - *High Contrast:* `['#FFE17D', '#5EEAD4', '#FF9E5E', '#93C5FD', '#F9A8D4', '#FCA5A5']`, grid `rgba(255,255,255,0.35)`, `2px` solid `#FFFFFF` tooltip border.
- **Empty & Permission-Restricted Chart States:** Dashed border inset (`min-h-[220px]`) displaying clear operational copy (`"No orders were recorded in this period yet"` or `"Financial access is not assigned to your role"`).
- **Live Echo / Reverb Connection Pills:** Live pulse dot (`basil` `#3FA36B` connected, `saffron` `#F5A623` reconnecting, `text-secondary` polling fallback) in KDS, Order Oversight, Waiter, Delivery, Reverb Monitor, and Customer Financial views.

---

## 6. Layout & Spacing Tokens

- **Grid:** `max-w-7xl` (`1280px`) or `max-w-[1440px]` public container; Admin collapsible sidebar (`264px` / `72px` icon rail on `lg:`, mobile bottom launcher `< lg`).
- **Spacing Scale:** `unit: 4px`, `gutter-xs: 4px`, `gutter-sm: 8px`, `gutter-md: 16px`, `gutter-lg: 24px`, `gutter-xl: 32px`, `section: 56px`, `page-margin: 24px`.
- **Border Radii:** `sm: 4px`, `DEFAULT/md: 12px`, `lg: 20px`, `xl: 28px`, `full: 9999px`.
