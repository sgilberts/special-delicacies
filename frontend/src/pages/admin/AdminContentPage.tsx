import { useEffect, useState, type FormEvent } from "react";
import api from "@/lib/api";
import type { PublicGalleryItem } from "@/types/api";
import { Field, PageHeader, Panel, StatusPill, buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminContentPage() {
  const [heroTitle, setHeroTitle] = useState("");
  const [heroSubtitle, setHeroSubtitle] = useState("");
  const [storyHeading, setStoryHeading] = useState("");
  const [gallery, setGallery] = useState<PublicGalleryItem[]>([]);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    api
      .get<{ data: { hero_title?: string; hero_subtitle?: string; story_heading?: string; gallery_items?: PublicGalleryItem[] } }>("/public/content")
      .then((res) => {
        const d = res.data.data || {};
        setHeroTitle(d.hero_title || "");
        setHeroSubtitle(d.hero_subtitle || "");
        setStoryHeading(d.story_heading || "");
        setGallery(d.gallery_items || []);
      });
  }, []);

  const save = async (e: FormEvent) => {
    e.preventDefault();
    await api.put("/admin/settings", {
      hero_title: heroTitle,
      hero_subtitle: heroSubtitle,
      story_heading: storyHeading,
    });
    setSaved(true);
    setTimeout(() => setSaved(false), 3000);
  };

  return (
    <div className="space-y-6">
      <PageHeader title="Website Content & Gallery" subtitle="Manage hero messaging, culinary story headlines, and published showcase frames." />

      <Panel>
        {saved && (
          <p className="mb-4 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
            Homepage content updated.
          </p>
        )}
        <form onSubmit={save} className="space-y-4">
          <Field label="Hero Headline">
            <input value={heroTitle} onChange={(e) => setHeroTitle(e.target.value)} className={inputClass} />
          </Field>
          <Field label="Hero Subtitle">
            <textarea rows={2} value={heroSubtitle} onChange={(e) => setHeroSubtitle(e.target.value)} className={inputClass} />
          </Field>
          <Field label="Story Heading">
            <input value={storyHeading} onChange={(e) => setStoryHeading(e.target.value)} className={inputClass} />
          </Field>
          <button type="submit" className={buttonPrimary}>
            Save Content
          </button>
        </form>
      </Panel>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {gallery.map((item) => (
          <Panel key={item.id} className="space-y-3 overflow-hidden">
            <img src={item.image_url} alt={item.title} className="aspect-[16/10] w-full rounded-xl object-cover" />
            <div className="flex items-center justify-between gap-2">
              <p className="font-display font-bold text-[var(--color-text)] truncate">{item.title}</p>
              <StatusPill label={item.show_in_hero ? "Hero" : item.category || "Gallery"} tone={item.show_in_hero ? "info" : "neutral"} />
            </div>
            <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">{item.caption}</p>
          </Panel>
        ))}
      </div>
    </div>
  );
}
