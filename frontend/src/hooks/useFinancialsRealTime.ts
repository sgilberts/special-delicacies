import { useEffect, useRef } from 'react';
import echo from '@/lib/echo';
import { invalidateCachedGets } from '@/lib/api';

export type FinancialPaymentEvent = {
  transaction: {
    id: number;
    commercial_document_id: number | null;
    document_number: string | null;
    payment_purpose: string | null;
    payment_method: string | null;
    transaction_reference: string;
    status: string;
  };
};

/**
 * Subscribe to the existing staff `financials` private channel.
 *
 * The server emits `payment.updated` after a receipt commits, so an open admin
 * invoice table or detail view refreshes without a page reload. When realtime
 * is disabled (no broadcast key) the callback is never invoked and the page
 * keeps its manual/periodic refresh.
 */
export function useFinancialsRealTime(onPaymentUpdated: (event: FinancialPaymentEvent) => void) {
  const handler = useRef(onPaymentUpdated);
  handler.current = onPaymentUpdated;

  useEffect(() => {
    const channel = echo.private('financials');
    channel.listen('.payment.updated', (payload: FinancialPaymentEvent) => {
      invalidateCachedGets();
      handler.current(payload);
    });

    return () => {
      echo.leave('financials');
    };
  }, []);
}
