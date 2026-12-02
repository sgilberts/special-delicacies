import { Link } from "react-router-dom";
import { Award, Flame, HeartHandshake, Users } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { getSpiceTileAccent } from "@/lib/hospitality";

export default function AboutPage() {
  const { content } = useRestaurantContent();

  const pillars = [
    { icon: Flame, title: "Charcoal Craft", body: "Slow-simmered tomato reductions, live ember grilling, and freshly ground local spices." },
    { icon: HeartHandshake, title: "Community First", body: "Sourcing seasonal produce from Ghanaian growers and serving families, schools, and teams." },
    { icon: Award, title: "Culinary Discipline", body: "Consistent recipes, allergen-safe school meal controls, and batch-tracked freshness." },
    { icon: Users, title: "Hospitality at Scale", body: "From candlelit tables for two to 500-guest banquets and daily corporate meal plans." },
  ];

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12 space-y-12">
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
        <div className="lg:col-span-7">
          <SectionHeading
            eyebrow="Our Story"
            title={`About ${content.restaurant_name}`}
            subtitle={content.about_story}
          />
        </div>
        <div className="lg:col-span-5">
          <div className="overflow-hidden rounded-3xl border border-[var(--color-border)] shadow-[var(--shadow)] aspect-[16/10]">
            <img src="/images/hero-dining.jpg" alt="Special Delicacies dining room" className="h-full w-full object-cover" />
          </div>
        </div>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
        {pillars.map(({ icon: Icon, title, body }, idx) => {
          const tile = getSpiceTileAccent(idx);
          return (
            <div key={title} className="pub-card pub-card-hover p-6">
              <div className={`mb-4 inline-flex h-12 w-12 items-center justify-center rounded-2xl border ${tile.bg} ${tile.text} ${tile.border}`}>
                <Icon size={21} />
              </div>
              <h2 className="font-display text-base font-extrabold text-[var(--color-text)]">{title}</h2>
              <p className="mt-2 text-sm leading-relaxed text-[var(--color-text-secondary)]">{body}</p>
            </div>
          );
        })}
      </div>

      <div className="pub-card p-6 sm:p-8 flex flex-col md:flex-row items-start md:items-center justify-between gap-6">
        <div>
          <p className="text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">Mission</p>
          <p className="font-display mt-2 text-xl sm:text-2xl font-extrabold text-[var(--color-text)]">{content.about_mission}</p>
        </div>
        <div className="flex flex-wrap gap-3">
          <Link to="/reservations" className="btn-accent">Book a Table</Link>
          <Link to="/contact" className="btn-ghost">Get in Touch</Link>
        </div>
      </div>
    </div>
  );
}
