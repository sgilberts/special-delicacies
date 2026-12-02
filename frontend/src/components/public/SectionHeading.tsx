interface Props {
  eyebrow?: string;
  title: string;
  subtitle?: string;
  centered?: boolean;
}
export default function SectionHeading({ eyebrow, title, subtitle, centered = false }: Props) {
  return (
    <div className={centered ? "mx-auto max-w-2xl text-center" : "max-w-2xl"}>
      {eyebrow && <span className="sd-eyebrow mb-2">{eyebrow}</span>}
      <h2 className="sd-headline-lg text-[var(--color-text)]">{title}</h2>
      {subtitle && (
        <p className="sd-body-lg mt-3 text-[var(--color-text-secondary)]">{subtitle}</p>
      )}
    </div>
  );
}
