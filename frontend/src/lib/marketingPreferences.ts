/**
 * Marketing consent as the customer page shows and saves it.
 *
 * The API reports consent per channel (`channels.email.consented`) and accepts
 * one boolean per channel. A channel the restaurant has not enabled is absent
 * from the response, so it can be shown but never chosen or submitted.
 */
export type MarketingChannel = "email" | "sms";
export type ConsentSummary = Partial<Record<MarketingChannel, { consented: boolean }>>;
export type MarketingPreferences = Partial<Record<MarketingChannel, boolean>>;

export const MARKETING_CHANNELS: MarketingChannel[] = ["email", "sms"];

export function preferencesFrom(channels: ConsentSummary | null | undefined): MarketingPreferences {
  const preferences: MarketingPreferences = {};
  for (const channel of MARKETING_CHANNELS) {
    const consent = channels?.[channel];
    if (consent) preferences[channel] = consent.consented === true;
  }
  return preferences;
}

export function preferencesChanged(saved: MarketingPreferences, current: MarketingPreferences): boolean {
  return MARKETING_CHANNELS.some((channel) => saved[channel] !== current[channel]);
}
