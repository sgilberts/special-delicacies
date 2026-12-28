import { createPortal } from "react-dom";
import { Link } from "react-router-dom";
import { PhoneOff } from "lucide-react";
import { Modal } from "@/components/inventory/InventoryUi";

type Props = {
  /** Returns to the form with everything still filled in. */
  onClose: () => void;
  /** Offered only where the person is not already signed in. */
  signInPath?: string;
};

export default function PhoneTakenDialog({ onClose, signInPath }: Props) {
  // Rendered at the end of the page so the phone navigation bar cannot cover it.
  return createPortal(
    <Modal
      title="Phone Number Already Registered"
      onClose={onClose}
      footer={
        <>
          {signInPath && <Link to={signInPath} className="sd-btn sd-btn--secondary no-underline">Sign in instead</Link>}
          <button type="button" onClick={onClose} className="sd-btn sd-btn--primary">Use a different number</button>
        </>
      }
    >
      <div className="flex items-start gap-4">
        <span className="grid h-12 w-12 shrink-0 place-items-center rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] text-[var(--color-warning)]">
          <PhoneOff size={22} aria-hidden="true" />
        </span>
        <p className="sd-body text-[var(--color-text-secondary)]">
          This phone number is already registered and verified on another account. Please use a different phone number
          {signInPath ? " or sign in to the account associated with this number." : "."}
        </p>
      </div>
    </Modal>,
    document.body,
  );
}
