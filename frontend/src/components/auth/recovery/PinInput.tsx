import { useEffect, useRef, type KeyboardEvent } from "react";
import { PIN_LENGTH, applyPinInput } from "@/lib/passwordRecovery";

type Props = {
  value: string;
  onChange: (pin: string) => void;
  disabled?: boolean;
  invalid?: boolean;
  describedBy?: string;
};

/**
 * Six single-digit boxes that behave as one field: typing advances, Backspace
 * steps back, arrows move, and a pasted or autofilled PIN fills every box.
 */
export default function PinInput({ value, onChange, disabled, invalid, describedBy }: Props) {
  const boxes = useRef<Array<HTMLInputElement | null>>([]);
  const focusBox = (index: number) => {
    const box = boxes.current[Math.max(0, Math.min(PIN_LENGTH - 1, index))];
    box?.focus();
    box?.select();
  };

  // The boxes are disabled while a PIN is checked, which drops focus; a
  // rejected or resent PIN starts again from the first box.
  useEffect(() => {
    if (!disabled && !value) boxes.current[0]?.focus();
  }, [disabled, value]);

  const write = (position: number, typed: string) => {
    const result = applyPinInput(value, position, typed);
    if (result.pin !== value) onChange(result.pin);
    focusBox(result.focus);
  };

  const onKeyDown = (event: KeyboardEvent<HTMLInputElement>, index: number) => {
    if (event.key === "Backspace" || event.key === "Delete") {
      event.preventDefault();
      const target = event.key === "Backspace" && !value[index] ? index - 1 : index;
      if (target < 0) return;
      onChange(value.slice(0, target) + value.slice(target + 1));
      focusBox(target);
    } else if (event.key === "ArrowLeft") {
      event.preventDefault();
      focusBox(index - 1);
    } else if (event.key === "ArrowRight") {
      event.preventDefault();
      focusBox(Math.min(index + 1, value.length));
    }
  };

  return (
    <fieldset disabled={disabled} aria-describedby={describedBy} className="min-w-0 border-0 p-0">
      <legend className="sd-field-label mb-2">Six-digit PIN</legend>
      <div className="grid grid-cols-6 gap-2 sm:gap-2.5">
        {Array.from({ length: PIN_LENGTH }, (_, index) => (
          <input
            key={index}
            ref={(element) => { boxes.current[index] = element; }}
            type="text"
            inputMode="numeric"
            autoComplete={index === 0 ? "one-time-code" : "off"}
            aria-label={`PIN digit ${index + 1} of ${PIN_LENGTH}`}
            aria-invalid={invalid || undefined}
            value={value[index] ?? ""}
            onChange={(event) => {
              // Typing over a filled box yields two characters; keep the new one.
              const typed = event.target.value;
              const existing = value[index];
              write(index, existing && typed.length === 2 ? typed.replace(existing, "") || existing : typed);
            }}
            onPaste={(event) => {
              event.preventDefault();
              write(index, event.clipboardData.getData("text"));
            }}
            onKeyDown={(event) => onKeyDown(event, index)}
            onFocus={(event) => event.target.select()}
            className="sd-input !min-h-[52px] min-w-0 !px-0 text-center font-mono !text-xl font-bold tabular-nums disabled:opacity-60 sm:!min-h-[56px]"
          />
        ))}
      </div>
    </fieldset>
  );
}
