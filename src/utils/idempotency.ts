/**
 * Payload-bound stable Idempotency-Key for money-moving POSTs.
 *
 * One key per exact payload: retrying after a network failure (or a
 * double-click) with the SAME payload reuses the key, so the backend
 * replays the original result instead of recording the payment/expense
 * twice. Editing any field mints a NEW key, so a changed amount can
 * never collide with the previous attempt's key (backend answers 409
 * for same-key/different-payload). Clear the ref after success so the
 * next, genuinely new operation gets a fresh key even if its payload
 * happens to be identical.
 *
 * Usage:
 *   const payRef = useRef<IdempotencyRef>(null);
 *   const key = idempotencyKeyFor(payRef, { sale_id, amount, ... });
 *   apiRequest(url, { method: 'POST', headers: { 'Idempotency-Key': key }, body });
 *   if (res.success) payRef.current = null;
 */
export type IdempotencyRef = { signature: string; key: string } | null;

export function newIdempotencyKey(prefix = 'op'): string {
  const c: any = typeof crypto !== 'undefined' ? crypto : null;
  if (c && typeof c.randomUUID === 'function') return c.randomUUID();
  return `${prefix}-${Date.now().toString(36)}-${Math.random()
    .toString(36)
    .slice(2, 12)}-${Math.random().toString(36).slice(2, 12)}`;
}

export function idempotencyKeyFor(
  ref: { current: IdempotencyRef },
  payload: unknown,
  prefix = 'op'
): string {
  const signature = JSON.stringify(payload);
  if (!ref.current || ref.current.signature !== signature) {
    ref.current = { signature, key: newIdempotencyKey(prefix) };
  }
  return ref.current.key;
}
