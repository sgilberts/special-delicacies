interface Props {
  eyebrow?: string;
  title: string;
  subtitle?: string;
  centered?: boolean;
}

export default function SectionHeading({ eyebrow, title, subtitle, centered = false }: Props) {
  return (
    <div className={centered ? "text-center mx-auto max-w-2xl" : ""}>
      {eyebrow && (
        <span
          className={`inline-flex items-center gap-2 mb-2.5 text-[11px] font-bold tracking-[0.18em] uppercase ${
            centered ? "justify-center" : ""
          }`}
          style={{ color: "var(--color-accent)" }}
        >
          <span className="h-1.5 w-1.5 rounded-full bg-[var(--color-accent)]" aria-hidden="true" />
          {eyebrow}
        </span>
      )}
      <h2
        className="font-display text-2xl sm:text-3xl md:text-4xl font-extrabold tracking-tight mb-2.5"
        style={{ color: "var(--color-text)" }}
      >
        {title}
      </h2>
      {subtitle && (
        <p className="text-sm sm:text-base md:text-lg leading-relaxed" style={{ color: "var(--color-text-secondary)" }}>
          {subtitle}
        </p>
      )}
    </div>
  );
}
