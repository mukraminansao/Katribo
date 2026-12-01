import { useCallback, useEffect, useState } from 'react';
import { Icon } from '../components/Icon';
import { ButtonLink } from '../components/Primitives';
import { ONLINE_PAYMENTS } from '../data/menu';
import { useLocation } from '../lib/router';
import { peso, useTitle } from '../lib/ui';
import { CheckoutSteps, PickupInfo } from './Cart';

type Status = { ref: string; name: string; total: number; paymentMethod: string | null; paymentStatus: string; checkoutUrl: string | null };
const LABEL: Record<string, string> = { gcash: 'GCash', card: 'Card', cash: 'Cash' };

/** Return page after the hosted payment page. The server re-checks the payment with the provider; the URL alone proves nothing. */
export default function PaymentStatus() {
  useTitle('Order status');
  const { search } = useLocation();
  const params = new URLSearchParams(search);
  const ref = params.get('ref') ?? '';
  const cancelled = params.get('cancelled') === '1';
  const [data, setData] = useState<Status | null>(null);
  const [error, setError] = useState('');
  const [checking, setChecking] = useState(true);
  const [tries, setTries] = useState(0);

  const check = useCallback(async () => {
    setChecking(true); setError('');
    try {
      const res = await fetch(`/api/payment-status?ref=${encodeURIComponent(ref)}`, { cache: 'no-store' });
      const body = await res.json().catch(() => ({ ok: false, message: 'Unexpected server response.' }));
      if (!res.ok || !body.ok) throw new Error(body.message || 'Could not check this order.');
      setData(body);
    } catch (x) {
      setError(x instanceof Error ? x.message : 'Could not check this order.');
    } finally { setChecking(false); setTries((n) => n + 1); }
  }, [ref]);

  useEffect(() => { void check(); }, [check]);
  // The provider can take a few seconds to record a payment after redirecting back.
  useEffect(() => {
    if (cancelled || data?.paymentStatus !== 'awaiting_payment' || tries >= 5) return;
    const t = setTimeout(() => void check(), 2500);
    return () => clearTimeout(t);
  }, [cancelled, data, tries, check]);

  const paid = data?.paymentStatus === 'paid';
  const awaiting = data?.paymentStatus === 'awaiting_payment';
  const title = paid ? <>Payment <span className="text-outline">received</span></>
    : awaiting ? <>Payment <span className="text-outline">pending</span></>
    : data ? <>Order <span className="text-outline">received</span></> : <>Order <span className="text-outline">status</span></>;

  return (
    <section className="shell grid min-h-[86svh] place-items-center pt-[100px] pb-16 md:pt-[128px]">
      <div className="w-full max-w-xl">
        <div className="mb-8 flex justify-center"><CheckoutSteps current={paid || (data && !awaiting) ? 3 : 2} /></div>
        <div className="panel relative overflow-hidden text-center">
          <div className="relative px-6 pt-12 pb-8 sm:px-12">
            <span className="mx-auto grid h-[84px] w-[84px] place-items-center rounded-full bg-white text-ink">
              {checking && !data ? <span className="h-8 w-8 animate-spin rounded-full border-[3px] border-ink/25 border-t-ink" />
                : <Icon name={paid ? 'check' : awaiting ? 'clock' : data ? 'check' : 'info'} size={40} stroke={2.2} />}
            </span>
            <p className="eyebrow mt-7">Pickup order</p>
            <h1 className="display mt-3 text-[40px] sm:text-[56px]">{title}</h1>
            <div aria-live="polite" className="mt-4 text-[17px] text-soft">
              {!data && checking && <p>Checking your payment with {ONLINE_PAYMENTS.provider || 'the payment provider'}…</p>}
              {error && <p role="alert">{error}</p>}
              {paid && <p>Thanks, {data!.name}! Your payment is confirmed and the Katribo team has your order.</p>}
              {awaiting && (cancelled
                ? <p>Payment was not completed. Your order is saved; pay now to confirm it, or pay at the counter.</p>
                : checking ? <p>Confirming your payment…</p>
                : <p>We haven&apos;t received the payment yet. If you already paid, check again in a moment.</p>)}
              {data && !paid && !awaiting && <p>Thanks, {data.name}! Please pay at pickup.</p>}
            </div>
          </div>
          {data && (
            <dl className="relative grid grid-cols-[minmax(0,1fr)_auto] gap-4 border-t-2 border-dashed border-white/15 px-6 py-7 text-left sm:px-12">
              <div><dt className="text-[12px] font-semibold tracking-[.18em] text-mute uppercase">Reference</dt><dd className="tabular mt-1 whitespace-nowrap text-[19px] font-extrabold sm:text-[22px]">{data.ref}</dd></div>
              <div className="text-right"><dt className="text-[12px] font-semibold tracking-[.18em] text-mute uppercase">Total</dt><dd className="tabular mt-1 text-[22px] font-extrabold">{peso(data.total)}</dd></div>
              <div className="col-span-2 flex items-center justify-between gap-3 rounded-2xl border border-white/10 bg-white/[.03] px-4 py-3">
                <span className="text-[12px] font-semibold tracking-[.18em] text-mute uppercase">Payment</span>
                <span className="text-[16px] font-bold">{LABEL[data.paymentMethod ?? ''] ?? 'At pickup'} · {paid ? 'Paid' : awaiting ? 'Not paid yet' : 'Pay at pickup'}</span>
              </div>
              <div className="col-span-2"><PickupInfo /></div>
            </dl>
          )}
          {ONLINE_PAYMENTS.testMode && <p className="px-6 pb-6 text-[13.5px] text-mute sm:px-12">Test mode: no real money is charged.</p>}
        </div>
        <div className="mt-7 flex flex-wrap justify-center gap-3">
          {awaiting && data?.checkoutUrl && <a href={data.checkoutUrl} className="btn btn-primary btn-lg">Pay now</a>}
          {(awaiting || error) && <button type="button" className="btn btn-outline btn-lg" disabled={checking} onClick={() => void check()}>{checking ? 'Checking…' : 'Check again'}</button>}
          {!awaiting && <ButtonLink to="/" size="lg" arrow>Back to Home</ButtonLink>}
          <ButtonLink to="/menu" size="lg" variant="outline">Order More</ButtonLink>
        </div>
      </div>
    </section>
  );
}
