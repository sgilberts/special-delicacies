import { BookOpen, Check, Plus, Sparkles, ShoppingBag, UtensilsCrossed } from "lucide-react";
import { assetUrl } from "@/lib/assetUrl";
import { formatCedis } from "@/lib/hospitality";
import type { BookletPage } from "@/lib/menuBooklet";
import type { MenuItem } from "@/types/api";

export interface BookletBranding {
  name: string;
  logoUrl: string | null;
  coverImage: string;
  tagline: string;
  hours: string;
}

interface BookletPageViewProps {
  page: BookletPage;
  total: number;
  branding: BookletBranding;
  quantityByItemId: Map<number, number>;
  justAddedId: number | null;
  onAdd: (item: MenuItem) => void;
  onOrderNow: () => void;
}

/** Uploaded photos live on the API host; bundled dish photos stay on the web host. */
function dishPhoto(imageUrl?: string | null): string | null {
  const trimmed = imageUrl?.trim();
  if (!trimmed) return null;
  return trimmed.startsWith("/storage/") ? assetUrl(trimmed) : trimmed;
}

function BrandMark({ branding, className }: { branding: BookletBranding; className: string }) {
  return (
    <span className={className} aria-hidden="true">
      {branding.logoUrl ? <img src={branding.logoUrl} alt="" /> : <UtensilsCrossed />}
    </span>
  );
}

function PageFooter({ page, total, branding }: { page: BookletPage; total: number; branding: BookletBranding }) {
  return (
    <div className="mb-page__footer">
      <span className="truncate">{branding.name}</span>
      {page.number ? (
        <span className="mb-page__number">
          {page.number} / {total}
        </span>
      ) : (
        <span aria-hidden="true">✦</span>
      )}
    </div>
  );
}

function CoverPage({ branding }: { branding: BookletBranding }) {
  return (
    <div className="mb-page mb-page--cover">
      <div className="mb-cover">
        <img className="mb-cover__image" src={branding.coverImage} alt="" aria-hidden="true" />
        <div className="mb-cover__wash" />
        <div className="mb-cover__frame" />
        <div className="mb-cover__inner">
          <BrandMark branding={branding} className="mb-cover__mark" />
          <p className="mb-cover__kicker">Restaurant Menu</p>
          <h2 className="mb-cover__name">{branding.name}</h2>
          <p className="mb-cover__sub">{branding.tagline}</p>
          <div className="mb-cover__divider" aria-hidden="true">
            <Sparkles />
          </div>
          {branding.hours && <p className="mb-cover__hours">{branding.hours}</p>}
          <p className="mb-cover__hint">
            <BookOpen aria-hidden="true" /> Turn the page
          </p>
        </div>
      </div>
    </div>
  );
}

function WelcomePage({ branding, total }: { branding: BookletBranding; total: number }) {
  return (
    <div className="mb-page">
      <div className="mb-plain">
        <BrandMark branding={branding} className="mb-plain__mark" />
        <p className="mb-plain__note">{branding.name}</p>
        <h2 className="mb-plain__title">Our Menu</h2>
        <p className="mb-plain__text">
          A printed menu you can turn by hand. Browse each course, then add a dish straight to your
          delivery order — the pages keep turning while you shop.
        </p>
        <p className="mb-plain__note">{total} pages of dishes</p>
      </div>
      <PageFooter page={{ key: "welcome", kind: "welcome" }} total={total} branding={branding} />
    </div>
  );
}

function CategoryPage({
  page,
  total,
  branding,
  quantityByItemId,
  justAddedId,
  onAdd,
}: BookletPageViewProps) {
  const category = page.category;
  const items = page.items ?? [];
  const parts = page.parts ?? 1;

  return (
    <div className="mb-page">
      <header>
        <p className="mb-eyebrow">{branding.name}</p>
        <h2 className="mb-title">{category?.name}</h2>
        {category?.description && <p className="mb-desc">{category.description}</p>}
        <div className="mb-rule" aria-hidden="true">
          {parts > 1 ? `Part ${page.part} of ${parts}` : "✦"}
        </div>
      </header>

      <div className="mb-items">
        {items.map((item) => {
          const quantity = quantityByItemId.get(item.id) ?? 0;
          const justAdded = justAddedId === item.id;
          const available = item.is_available !== false;
          const photo = dishPhoto(item.image_url);
          return (
            <div key={item.id} className="mb-item">
              {photo && (
                <img
                  className="mb-item__thumb"
                  src={photo}
                  alt=""
                  loading="lazy"
                  onError={(event) => {
                    event.currentTarget.style.visibility = "hidden";
                  }}
                />
              )}
              <div className="mb-item__body">
                <div className="mb-item__head">
                  <h3 className="mb-item__name">{item.name}</h3>
                  <span className="mb-item__leader" aria-hidden="true" />
                  <span className="mb-item__price">{formatCedis(item.price)}</span>
                </div>
                {item.description && <p className="mb-item__desc">{item.description}</p>}
                {(item.dietary_tags ?? []).length > 0 && (
                  <div className="mb-item__tags">
                    {(item.dietary_tags ?? []).slice(0, 3).map((tag) => (
                      <span key={tag} className="mb-tag">
                        {tag}
                      </span>
                    ))}
                  </div>
                )}
              </div>
              <button
                type="button"
                className="mb-add"
                data-added={justAdded || undefined}
                disabled={!available}
                aria-label={
                  available
                    ? `Add ${item.name} to your delivery order${quantity > 0 ? `, ${quantity} already in your bag` : ""}`
                    : `${item.name} is unavailable`
                }
                onClick={(event) => {
                  event.stopPropagation();
                  if (available) onAdd(item);
                }}
              >
                {!available ? (
                  <span className="mb-add__qty">–</span>
                ) : justAdded ? (
                  <Check aria-hidden="true" />
                ) : quantity > 0 ? (
                  <span className="mb-add__qty">{quantity}</span>
                ) : (
                  <Plus aria-hidden="true" />
                )}
              </button>
            </div>
          );
        })}
      </div>

      <PageFooter page={page} total={total} branding={branding} />
    </div>
  );
}

function ClosingPage({
  page,
  branding,
  total,
  onOrderNow,
}: {
  page: BookletPage;
  branding: BookletBranding;
  total: number;
  onOrderNow: () => void;
}) {
  return (
    <div className="mb-page">
      <div className="mb-plain">
        <BrandMark branding={branding} className="mb-plain__mark" />
        <h2 className="mb-plain__title">Thank You</h2>
        <p className="mb-plain__text">
          Every plate leaves our kitchen the moment you order it. We hope to see you at the table —
          or at your door.
        </p>
        <button type="button" className="mb-cta" onClick={onOrderNow}>
          <ShoppingBag aria-hidden="true" /> Order for Delivery
        </button>
        <p className="mb-plain__note">Prices in Ghana Cedis (GH₵)</p>
      </div>
      <PageFooter page={page} total={total} branding={branding} />
    </div>
  );
}

function BackCover({ branding }: { branding: BookletBranding }) {
  return (
    <div className="mb-page">
      <div className="mb-plain">
        <BrandMark branding={branding} className="mb-plain__mark" />
        <p className="mb-plain__title">{branding.name}</p>
        <p className="mb-plain__text">{branding.hours}</p>
      </div>
    </div>
  );
}

export default function BookletPageView(props: BookletPageViewProps) {
  const { page, total, branding, onOrderNow } = props;

  switch (page.kind) {
    case "cover":
      return <CoverPage branding={branding} />;
    case "welcome":
      return <WelcomePage branding={branding} total={total} />;
    case "category":
      return <CategoryPage {...props} />;
    case "closing":
      return <ClosingPage page={page} branding={branding} total={total} onOrderNow={onOrderNow} />;
    case "back-cover":
      return <BackCover branding={branding} />;
    default:
      return <div className="mb-page" aria-hidden="true" />;
  }
}
