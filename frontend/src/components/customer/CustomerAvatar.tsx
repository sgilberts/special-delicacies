import { useEffect, useState } from "react";
import { UserRound } from "lucide-react";

const SIZES = {
  xs: "h-7 w-7 text-[10px]",
  sm: "h-8 w-8 text-xs",
  md: "h-10 w-10 text-sm",
  lg: "h-16 w-16 text-lg",
} as const;

interface CustomerAvatarProps {
  src?: string | null;
  name?: string | null;
  size?: keyof typeof SIZES;
  className?: string;
}

/**
 * The customer's uploaded profile image, or the existing default user mark /
 * initials. A failed image request falls back instead of showing a broken icon.
 */
export default function CustomerAvatar({ src, name, size = "md", className = "" }: CustomerAvatarProps) {
  const [failed, setFailed] = useState(false);
  useEffect(() => setFailed(false), [src]);

  const initials = (name || "")
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join("");

  const base = `inline-grid shrink-0 place-items-center overflow-hidden rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] font-bold text-[var(--color-accent)] ${SIZES[size]} ${className}`;

  if (src && !failed) {
    return (
      <img
        src={src}
        alt={name ? `${name} profile image` : "Profile image"}
        className={`${base} object-cover`}
        onError={() => setFailed(true)}
      />
    );
  }

  return (
    <span className={base} aria-hidden="true">
      {initials || <UserRound className={size === "lg" ? "h-7 w-7" : "h-4 w-4"} />}
    </span>
  );
}
