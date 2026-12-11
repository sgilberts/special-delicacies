import { useState, type FormEvent } from "react";
import { motion, useReducedMotion } from "framer-motion";
import { Clock, Mail, MapPin, Phone, Send } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import RestaurantLocationMap from "@/components/public/RestaurantLocationMap";
import { MotionCard, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import api from "@/lib/api";
import { getSpiceTileAccent } from "@/lib/hospitality";

export default function ContactPage() {
  const reduce = useReducedMotion();
  const { content } = useRestaurantContent();
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [subject, setSubject] = useState("");
  const [message, setMessage] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setNotice("");
    setError("");
    try {
      const res = await api.post<{ message?: string }>("/contact", { name, email, phone, subject, message });
      setNotice(res.data?.message || "Your message has been sent.");
      setName("");
      setEmail("");
      setPhone("");
      setSubject("");
      setMessage("");
    } catch {
      setError("Could not send your message. Please verify the required fields.");
    } finally {
      setSubmitting(false);
    }
  }

  const infoCards = [
    { icon: MapPin, label: "Address", value: content.restaurant_address },
    { icon: Phone, label: "Telephone", value: content.restaurant_phone },
    { icon: Mail, label: "Email", value: content.restaurant_email },
    { icon: Clock, label: "Hours", value: content.opening_hours_days },
  ];

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
      <SectionHeading
        eyebrow="Reach Out"
        title="Contact Us"
        subtitle="Questions about dining, private events, corporate meal accounts, or feedback? Send us a note."
      />

      <div className="mt-9 grid grid-cols-1 lg:grid-cols-3 gap-7">
        <div className="space-y-4">
          {infoCards.map(({ icon: Icon, label, value }, idx) => {
            const tile = getSpiceTileAccent(idx);
            return (
              <MotionCard key={label}>
                <div className="pub-card pub-card-hover p-5 flex items-start gap-4">
                  <div className={`h-11 w-11 rounded-xl border flex items-center justify-center shrink-0 ${tile.bg} ${tile.text} ${tile.border}`}>
                    <Icon size={18} />
                  </div>
                  <div>
                    <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</p>
                    <p className="mt-1 text-sm font-bold text-[var(--color-text)]">{value}</p>
                  </div>
                </div>
              </MotionCard>
            );
          })}
        </div>

        <form onSubmit={submit} className="lg:col-span-2 pub-card p-6 md:p-8 space-y-5 shadow-[var(--shadow-sm)]">
          <h2 className="font-display text-xl font-extrabold text-[var(--color-text)]">Send a Message</h2>
          {notice && <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3.5 text-sm text-emerald-700 dark:text-emerald-300">{notice}</p>}
          {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Full name *
              <input required value={name} onChange={(e) => setName(e.target.value)} className="pub-input mt-1.5" placeholder="Ama Mensah" />
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Email address *
              <input required type="email" value={email} onChange={(e) => setEmail(e.target.value)} className="pub-input mt-1.5" placeholder="ama@example.com" />
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Telephone
              <input value={phone} onChange={(e) => setPhone(e.target.value)} className="pub-input mt-1.5" placeholder="+233 24 000 0000" />
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Subject
              <input value={subject} onChange={(e) => setSubject(e.target.value)} className="pub-input mt-1.5" placeholder="Private event enquiry" />
            </label>
          </div>

          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Message *
            <textarea required rows={5} value={message} onChange={(e) => setMessage(e.target.value)} className="pub-input mt-1.5" placeholder="Tell us how we can help..." />
          </label>

          <motion.button
            type="submit"
            disabled={submitting}
            whileHover={reduce || submitting ? undefined : { y: -1 }}
            whileTap={reduce || submitting ? undefined : { scale: 0.97 }}
            transition={SD_SPRING}
            className="btn-accent"
          >
            <Send size={16} /> {submitting ? "Sending..." : "Send Message"}
          </motion.button>
        </form>
      </div>

      <div className="mt-7">
        <RestaurantLocationMap />
      </div>
    </div>
  );
}
