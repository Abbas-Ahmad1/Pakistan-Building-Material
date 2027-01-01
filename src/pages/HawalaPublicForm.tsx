import React, { useEffect, useRef, useState } from 'react';
import { apiRequest } from '../services/api';

// Public hawala form (migration 037): private link + PIN, no login.
// Entry goes to Pending Requests; shop ADMIN approves before payment.
const rs = (n: number) => `Rs. ${Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 2 })}`;
const riyal = (n: number) => `${Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 2 })} Riyal`;
const emptyRow = () => ({ name: '', mobile: '', address: '', amount: '' });
// Idempotency key (M-06): one per form mount/entry so a double-tap
// or retry returns the original request instead of a duplicate
// pending row. crypto.randomUUID needs a secure context, so fall
// back to a timestamp+random key in the server's accepted format
// (8-64 chars of [A-Za-z0-9_-]).
const newIdempotencyKey = (): string => {
  try {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
      return crypto.randomUUID();
    }
  } catch { /* fall through to the manual key */ }
  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}-${Math.random().toString(36).slice(2, 12)}`;
};

export const HawalaPublicForm: React.FC<{ token: string }> = ({ token }) => {
  const [linkLabel, setLinkLabel] = useState('');
  const [loadError, setLoadError] = useState<string | null>(null);
  const [pin, setPin] = useState('');
  const [sender, setSender] = useState('');
  const [senderMobile, setSenderMobile] = useState('');
  const [riyalRate, setRiyalRate] = useState('');
  const [note, setNote] = useState('');
  // One payment method for the whole request (Abbas, 2027-01-01):
  // Cash needs no number; Bank/JazzCash/Easypaisa require one.
  const [paymentMethod, setPaymentMethod] = useState('CASH');
  const [paymentAccount, setPaymentAccount] = useState('');
  // Optional proof picture (Abbas, 2027-01-01): a screenshot of
  // the payment may be attached as proof. Never required; the
  // shop ADMIN sees it on the pending request and the order.
  const [proofFile, setProofFile] = useState<File | null>(null);
  const [proofPreview, setProofPreview] = useState<string | null>(null);
  const [rows, setRows] = useState([emptyRow()]);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [success, setSuccess] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  // Generated once per mount; regenerated only after a successful
  // submit, so a failed/retried submit reuses the same key (server
  // dedupes) while a genuinely new entry gets a fresh one.
  const idempotencyKeyRef = useRef<string>('');
  if (!idempotencyKeyRef.current) idempotencyKeyRef.current = newIdempotencyKey();
  // Synchronous double-tap guard: the `saving` state alone can lag
  // a render behind two rapid submit events.
  const savingRef = useRef(false);

  useEffect(() => {
    apiRequest(`/api/public/hawala-form/${encodeURIComponent(token)}`, { skipAuth: true })
      .then((res) => {
        if (res.success) { setLinkLabel(res.data?.label || ''); }
        else setLoadError(res.message || 'This form link is not active. Please contact the shop.');
      })
      .catch(() => setLoadError('Could not load this form. Please try again.'));
  }, [token]);

  // Riyal-first (Abbas, 2026-12-31): receiver amount is entered
  // in Riyal; Rs. = Riyal x rate, rounded to 2dp per receiver
  // (same rounding the server applies).
  const rate = Number(riyalRate) || 0;
  const rowRs = (r: { amount: string }) => Math.round((Number(r.amount) || 0) * rate * 100) / 100;
  const totalRiyal = rows.reduce((s, r) => s + (Number(r.amount) || 0), 0);
  const total = rows.reduce((s, r) => s + rowRs(r), 0);
  const clearFieldError = (id: string) =>
    setFieldErrors((prev) => { if (!prev[id]) return prev; const next = { ...prev }; delete next[id]; return next; });
  const setRow = (i: number, k: string, v: string) => {
    clearFieldError(`hf-receiver-${i}-${k}`);
    setRows(rows.map((r, j) => (j === i ? { ...r, [k]: v } : r)));
  };
  // Show the problem at the field itself: red border + message under it,
  // and move the cursor there so the user sees exactly what to fix.
  const failField = (id: string, message: string) => {
    setError(message);
    setFieldErrors({ [id]: message });
    requestAnimationFrame(() => {
      const el = document.getElementById(id);
      if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); el.focus({ preventScroll: true }); }
    });
  };

  const clearProof = () => {
    if (proofPreview) URL.revokeObjectURL(proofPreview);
    setProofFile(null); setProofPreview(null);
    const el = document.getElementById('hf-proof') as HTMLInputElement | null;
    if (el) el.value = '';
  };
  const onProofChange = (file: File | null) => {
    clearFieldError('hf-proof');
    if (!file) { clearProof(); return; }
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
      clearProof();
      failField('hf-proof', 'Proof picture must be a JPG, PNG or WEBP image.');
      return;
    }
    if (file.size > 5 * 1024 * 1024) {
      clearProof();
      failField('hf-proof', 'Proof picture is too large. Maximum size is 5MB.');
      return;
    }
    if (proofPreview) URL.revokeObjectURL(proofPreview);
    setProofFile(file);
    setProofPreview(URL.createObjectURL(file));
  };

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (savingRef.current) return; // double-tap while sending
    setError(null); setSuccess(null); setFieldErrors({});
    if (!/^\d{4,6}$/.test(pin.trim())) { failField('hf-pin', 'Enter your 4 to 6 digit PIN.'); return; }
    if (!sender.trim()) { failField('hf-sender', 'Enter the sender name.'); return; }
    // Sender mobile is optional (Abbas, 2026-12-31); validate only if given.
    if (senderMobile.trim() && senderMobile.replace(/\D/g, '').length < 7) { failField('hf-sender-mobile', 'Enter a valid sender mobile number, or leave it empty.'); return; }
    if (!(rate > 0) || rate > 1000) { failField('hf-riyal-rate', 'Enter the current Riyal rate (Rs. per Riyal), e.g. 74.50.'); return; }
    if (paymentMethod !== 'CASH') {
      const label = paymentMethod === 'BANK' ? 'Bank Account' : paymentMethod === 'JAZZCASH' ? 'JazzCash' : 'Easypaisa';
      const account = paymentAccount.trim();
      if (!account) { failField('hf-payment-account', `Enter the ${label} account number.`); return; }
      if (paymentMethod === 'BANK') {
        const compact = account.replace(/[\s-]+/g, '').toUpperCase();
        if (!/^PK\d{2}[A-Z]{4}[A-Z0-9]{16}$/.test(compact) && !/^\d{8,24}$/.test(compact)) {
          failField('hf-payment-account', 'Enter a valid Bank Account number or IBAN (e.g. PK36SCBL0000001123456702).'); return;
        }
      } else if (!/^03\d{9}$/.test(account.replace(/\D/g, '').replace(/^92(?=\d{10}$)/, '0'))) {
        failField('hf-payment-account', `Enter a valid ${label} number, e.g. 03001234567.`); return;
      }
    }
    for (let i = 0; i < rows.length; i++) {
      const r = rows[i];
      if (!r.name.trim()) { failField(`hf-receiver-${i}-name`, `Enter receiver ${i + 1} name.`); return; }
      if (r.mobile.replace(/\D/g, '').length < 10) { failField(`hf-receiver-${i}-mobile`, `Enter a valid mobile number for receiver ${i + 1}.`); return; }
      if (!(Number(r.amount) > 0)) { failField(`hf-receiver-${i}-amount`, `Enter the Riyal amount for receiver ${i + 1}.`); return; }
    }
    savingRef.current = true; setSaving(true);
    try {
      const payload = { pin: pin.trim(), sender_name: sender.trim(), sender_mobile: senderMobile.trim(), riyal_rate: rate, note: note.trim(),
        payment_method: paymentMethod,
        payment_account_number: paymentMethod === 'CASH' ? '' : paymentAccount.trim(),
        idempotency_key: idempotencyKeyRef.current,
        receivers: rows.map((r) => ({ receiver_name: r.name.trim(), mobile: r.mobile.trim(),
          address: r.address.trim(), riyal_amount: Number(r.amount) })) };
      // With a proof picture: multipart, fields as one JSON
      // payload next to the file. Without: plain JSON, exactly
      // as before.
      let body: BodyInit = JSON.stringify(payload);
      if (proofFile) {
        const form = new FormData();
        form.append('payload', JSON.stringify(payload));
        form.append('proof', proofFile);
        body = form;
      }
      const res = await apiRequest(`/api/public/hawala-form/${encodeURIComponent(token)}`, {
        method: 'POST', skipAuth: true, body,
      });
      if (res.success) {
        // Entry recorded (or already recorded as a duplicate):
        // the next entry is a new one and needs a fresh key.
        idempotencyKeyRef.current = newIdempotencyKey();
        setSuccess(res.message || 'Request received. The shop will check and approve it before payment.');
        setRows([emptyRow()]); setNote(''); setPin(''); setSender(''); setSenderMobile(''); setRiyalRate('');
        setPaymentMethod('CASH'); setPaymentAccount(''); clearProof();
      } else setError(res.message || 'Could not send. Please try again.');
    } catch (err: any) { setError(err?.message || 'Could not send. Please try again.'); }
    finally { savingRef.current = false; setSaving(false); }
  };

  const input = 'w-full min-w-0 box-border px-3 py-2.5 bg-white border border-stone-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-amber-600/30';
  const inputFor = (id: string) => fieldErrors[id]
    ? input.replace('border-stone-300', 'border-rose-500 ring-2 ring-rose-200')
    : input;
  const fieldError = (id: string) => fieldErrors[id]
    ? <p role="alert" className="mt-1 text-xs font-bold text-rose-700">{fieldErrors[id]}</p> : null;
  const label = 'block text-xs font-bold text-stone-700 mb-1';

  return (
    <div className="min-h-[100dvh] bg-stone-100 p-4">
      <div className="w-full max-w-xl mx-auto min-w-0 space-y-4">
        <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
          <div className="p-4 bg-[#ead9bd] border-b border-amber-300/70 border-l-4 border-l-amber-700">
            <h1 className="font-black text-lg text-stone-900">Wadi-AL-Maidan Group Payment Request</h1>
            <p className="text-xs text-stone-600">
              {linkLabel ? `For: ${linkLabel}. ` : ''}Fill the receivers below. The shop will check and approve before payment.
            </p>
          </div>
          {loadError ? (
            <div role="alert" className="m-4 p-3.5 rounded-lg bg-red-50 border border-red-200 text-red-800 text-sm font-semibold">{loadError}</div>
          ) : (
            <form onSubmit={submit} className="p-4 space-y-4">
              {error && <div role="alert" className="p-3 rounded-lg bg-red-50 border border-red-200 text-red-800 text-xs font-semibold">{error}</div>}
              {success && <div role="status" className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm font-semibold">{success}</div>}
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className={label} htmlFor="hf-pin">PIN <span className="text-rose-600">*</span></label>
                  <input id="hf-pin" className={inputFor('hf-pin')} aria-invalid={!!fieldErrors['hf-pin']} inputMode="numeric" autoComplete="off"
                    value={pin} onChange={(e) => { clearFieldError('hf-pin'); setPin(e.target.value.replace(/\D/g, '').slice(0, 6)); }} placeholder="4-6 digit PIN" />{fieldError('hf-pin')}
                </div>
                <div>
                  <label className={label} htmlFor="hf-sender">Sender Name <span className="text-rose-600">*</span></label>
                  <input id="hf-sender" className={inputFor('hf-sender')} aria-invalid={!!fieldErrors['hf-sender']} value={sender} onChange={(e) => { clearFieldError('hf-sender'); setSender(e.target.value); }} />{fieldError('hf-sender')}
                </div>
                <div>
                  <label className={label} htmlFor="hf-sender-mobile">Sender Mobile (optional)</label>
                  <input id="hf-sender-mobile" type="tel" inputMode="tel" className={inputFor('hf-sender-mobile')} aria-invalid={!!fieldErrors['hf-sender-mobile']} value={senderMobile} onChange={(e) => { clearFieldError('hf-sender-mobile'); setSenderMobile(e.target.value); }} placeholder="e.g. +9665xxxxxxxx" />{fieldError('hf-sender-mobile')}
                </div>
                <div>
                  <label className={label} htmlFor="hf-riyal-rate">Current Riyal Rate (Rs. per Riyal) <span className="text-rose-600">*</span></label>
                  <input id="hf-riyal-rate" type="number" min="0" step="any" inputMode="decimal" className={inputFor('hf-riyal-rate')} aria-invalid={!!fieldErrors['hf-riyal-rate']} value={riyalRate} onChange={(e) => { clearFieldError('hf-riyal-rate'); setRiyalRate(e.target.value); }} placeholder="e.g. 74.50" />{fieldError('hf-riyal-rate')}
                  <p className="mt-1 text-[11px] text-stone-500">Receiver amounts are entered in Riyal and converted to Rs. at this rate.</p>
                </div>
              </div>
              <div className="border border-stone-200 rounded-xl p-3 space-y-3">
                <span className="text-xs font-black text-stone-700">Payment Method</span>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className={label} htmlFor="hf-payment-method">Payment Method <span className="text-rose-600">*</span></label>
                    <select id="hf-payment-method" className={input} value={paymentMethod}
                      onChange={(e) => { clearFieldError('hf-payment-account'); setPaymentMethod(e.target.value); if (e.target.value === 'CASH') setPaymentAccount(''); }}>
                      <option value="CASH">Cash</option>
                      <option value="BANK">Bank Account</option>
                      <option value="JAZZCASH">JazzCash</option>
                      <option value="EASYPAISA">Easypaisa</option>
                    </select>
                  </div>
                  {paymentMethod !== 'CASH' && (
                    <div>
                      <label className={label} htmlFor="hf-payment-account">
                        {paymentMethod === 'BANK' ? 'Bank Account Number / IBAN' : paymentMethod === 'JAZZCASH' ? 'JazzCash Number' : 'Easypaisa Number'}
                        {' '}<span className="text-rose-600">*</span>
                      </label>
                      <input id="hf-payment-account" className={inputFor('hf-payment-account')} aria-invalid={!!fieldErrors['hf-payment-account']}
                        inputMode={paymentMethod === 'BANK' ? 'text' : 'tel'} autoComplete="off"
                        placeholder={paymentMethod === 'BANK' ? 'e.g. PK36SCBL0000001123456702' : '03001234567'}
                        value={paymentAccount} onChange={(e) => { clearFieldError('hf-payment-account'); setPaymentAccount(e.target.value); }} />
                      {fieldError('hf-payment-account')}
                    </div>
                  )}
                </div>
                {paymentMethod === 'CASH' && (
                  <p className="text-[11px] text-stone-500">Cash payment: no account number needed.</p>
                )}
              </div>
              <div className="border border-stone-200 rounded-xl p-3 space-y-3">
                <span className="text-xs font-black text-stone-700">Proof Picture (optional)</span>
                <div>
                  <label className={label} htmlFor="hf-proof">Attach a screenshot or photo of the payment as proof</label>
                  <input id="hf-proof" type="file" accept="image/jpeg,image/png,image/webp"
                    className={inputFor('hf-proof')} aria-invalid={!!fieldErrors['hf-proof']}
                    onChange={(e) => onProofChange(e.target.files?.[0] ?? null)} />
                  {fieldError('hf-proof')}
                  <p className="mt-1 text-[11px] text-stone-500">Optional — you can send without a picture. JPG, PNG or WEBP, maximum 5MB. Only the shop admin can see it.</p>
                </div>
                {proofFile && proofPreview && (
                  <div className="flex items-center gap-3">
                    <img src={proofPreview} alt="Proof picture preview"
                      className="h-16 w-16 rounded-lg border border-stone-300 object-cover bg-stone-50" />
                    <div className="min-w-0">
                      <p className="text-xs font-semibold text-stone-700 break-all">{proofFile.name}</p>
                      <button type="button" onClick={clearProof}
                        className="text-xs font-bold text-rose-700 underline">Remove picture</button>
                    </div>
                  </div>
                )}
              </div>
              {rows.map((r, i) => (
                <div key={i} className="border border-stone-200 rounded-xl p-3 space-y-3">
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-black text-stone-700">Receiver {i + 1}</span>
                    {rows.length > 1 && (
                      <button type="button" onClick={() => setRows(rows.filter((_, j) => j !== i))}
                        className="text-xs font-bold text-rose-700">Remove</button>
                    )}
                  </div>
                  <div>
                    <label className={label} htmlFor={`hf-receiver-${i}-name`}>Receiver Name <span className="text-rose-600">*</span></label>
                    <input id={`hf-receiver-${i}-name`} className={inputFor(`hf-receiver-${i}-name`)} aria-invalid={!!fieldErrors[`hf-receiver-${i}-name`]} value={r.name} onChange={(e) => setRow(i, 'name', e.target.value)} />{fieldError(`hf-receiver-${i}-name`)}
                  </div>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                      <label className={label} htmlFor={`hf-receiver-${i}-mobile`}>Mobile <span className="text-rose-600">*</span></label>
                      <input id={`hf-receiver-${i}-mobile`} className={inputFor(`hf-receiver-${i}-mobile`)} aria-invalid={!!fieldErrors[`hf-receiver-${i}-mobile`]} type="tel" inputMode="tel" placeholder="03001234567"
                        value={r.mobile} onChange={(e) => setRow(i, 'mobile', e.target.value)} />{fieldError(`hf-receiver-${i}-mobile`)}
                    </div>
                    <div>
                      <label className={label} htmlFor={`hf-receiver-${i}-amount`}>Amount (Riyal) <span className="text-rose-600">*</span></label>
                      <input id={`hf-receiver-${i}-amount`} className={inputFor(`hf-receiver-${i}-amount`)} aria-invalid={!!fieldErrors[`hf-receiver-${i}-amount`]} type="number" min="0" step="any" inputMode="decimal" placeholder="e.g. 1000"
                        value={r.amount} onChange={(e) => setRow(i, 'amount', e.target.value)} />{fieldError(`hf-receiver-${i}-amount`)}
                      {Number(r.amount) > 0 && rate > 0 && <p className="mt-1 text-[11px] font-semibold text-stone-600">= {rs(rowRs(r))}</p>}
                      {Number(r.amount) > 0 && !(rate > 0) && <p className="mt-1 text-[11px] text-stone-500">Enter the Riyal rate above to see Rs.</p>}
                    </div>
                  </div>
                  <div>
                    <label className={label}>Address</label>
                    <input className={input} value={r.address} onChange={(e) => setRow(i, 'address', e.target.value)} />
                  </div>
                </div>
              ))}
              <button type="button" onClick={() => setRows([...rows, emptyRow()])}
                className="w-full px-4 py-2.5 bg-white border border-amber-700 text-amber-800 rounded-lg text-sm font-bold">
                + Add Receiver
              </button>
              <div>
                <label className={label} htmlFor="hf-note">Note (optional)</label>
                <input id="hf-note" className={input} value={note} onChange={(e) => setNote(e.target.value)} />
              </div>
              <div className="bg-stone-50 border border-stone-200 rounded-lg px-3 py-2.5 space-y-1">
                <div className="flex items-center justify-between gap-3">
                  <span className="text-xs font-bold text-stone-600">Total Riyal</span>
                  <span className="text-base font-black text-stone-900">{riyal(totalRiyal)}</span>
                </div>
                <div className="flex items-center justify-between gap-3">
                  <span className="text-xs font-bold text-stone-600">Total Amount (Rs.)</span>
                  <span className="text-base font-black text-stone-900">{rate > 0 ? rs(total) : '—'}</span>
                </div>
              </div>
              <button type="submit" disabled={saving}
                className="w-full px-5 py-3 bg-amber-700 hover:bg-amber-800 disabled:opacity-50 text-white rounded-lg text-sm font-bold">
                {saving ? 'Sending...' : 'Send Request'}
              </button>
            </form>
          )}
        </div>
      </div>
    </div>
  );
};
