import React, { useState, useEffect, useRef } from 'react';
import { idempotencyKeyFor, IdempotencyRef } from '../utils/idempotency';
import {
  Moon,
  Calculator,
  Save,
  Printer,
  History,
  CheckCircle2,
  AlertCircle,
  RefreshCw,
  Trash2,
  BookOpen,
} from 'lucide-react';
import { apiRequest } from '../services/api';
import { formatMoney } from '../utils/format';

// Current Hijri + Gregorian year label, computed from today's date
// (Intl islamic calendar) instead of a hard-coded year that goes
// stale. Falls back to the Gregorian year alone if the browser has
// no islamic calendar support. The field stays editable, since the
// owner's Zakat date may fall in the previous Hijri year.
const currentZakatYearLabel = (): string => {
  const now = new Date();
  // R-11: year label follows Asia/Karachi, not the device timezone.
  const gregorianYear = Number(
    new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Karachi', year: 'numeric' }).format(now)
  );
  try {
    const hijriYear = new Intl.DateTimeFormat('en-u-ca-islamic', { year: 'numeric', timeZone: 'Asia/Karachi' })
      .formatToParts(now)
      .find((part) => part.type === 'year')?.value;
    if (hijriYear) return `${hijriYear} AH / ${gregorianYear}`;
  } catch (_) {
    // No islamic calendar in this browser — Gregorian only.
  }
  return `${gregorianYear}`;
};

export const ZakatCalculatorView: React.FC = () => {
  const [isLoading, setIsLoading] = useState(true);
  const [isSaving, setIsSaving] = useState(false);
  const [saveSuccess, setSaveSuccess] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [saveError, setSaveError] = useState<string | null>(null);
  // Item 22: delete/history failures get their own visible banner.
  const [historyError, setHistoryError] = useState<string | null>(null);
  const [historySuccess, setHistorySuccess] = useState<string | null>(null);

  // Form State
  const [fiscalYear, setFiscalYear] = useState(currentZakatYearLabel);
  // No hard-coded cash/bank figures (audit item 13): these start at 0 and
  // are filled from the backend baseline; the owner can still edit them
  // to the actual drawer/bank position on the Zakat date.
  const [cashBalance, setCashBalance] = useState(0);
  const [bankBalance, setBankBalance] = useState(0);
  const [inventoryValue, setInventoryValue] = useState(0);
  const [receivablesValue, setReceivablesValue] = useState(0);
  const [liabilitiesValue, setLiabilitiesValue] = useState(0);
  // H-04 breakdown lines inside the totals above (display only):
  // General Udhaar owed back to the shop, and mazdoor loading
  // amanat still payable. Both are already in the loaded totals.
  const [generalUdhaarReceivable, setGeneralUdhaarReceivable] = useState(0);
  const [loadingPayable, setLoadingPayable] = useState(0);
  const [notes, setNotes] = useState('');

  // Silver rate (Rs./gram) is editable — market rate changes, so the
  // Nisab must not be hard-coded (FE-10). Starts at 0 (no invented
  // fallback rate) and is loaded from the backend
  // (settings silver_rate_per_gram via /api/zakat/calculate), then saved
  // back to settings on Save. Until a real rate loads, the >0 validation
  // below blocks saving and says why. Nisab = 612.36g (52.5 tolas) x rate.
  const [silverRatePerGram, setSilverRatePerGram] = useState(0);
  const nisabSilver = Math.round(612.36 * (Number(silverRatePerGram) || 0) * 100) / 100;
  const [zakatRate, setZakatRate] = useState(2.5);

  // Saved records
  const [historyRecords, setHistoryRecords] = useState<any[]>([]);

  const fetchBaseline = async () => {
    setIsLoading(true);
    setLoadError(null);
    try {
      const [baseRes, histRes] = await Promise.all([
        apiRequest<any>('/api/zakat/calculate'),
        apiRequest<any[]>('/api/zakat/records'),
      ]);

      if (baseRes.success && baseRes.data) {
        const d = baseRes.data;
        // Real backend field names (receivables / liabilities / cash /
        // bank), with the legacy *_value / suggested_* aliases as
        // fallback. `??` (not `||`) so a genuine 0 from the backend is
        // shown as 0 instead of keeping a stale figure.
        const num = (v: any) => {
          const n = Number(v);
          return Number.isFinite(n) ? n : 0;
        };
        setInventoryValue(num(d.inventory_value ?? d.inventory));
        setReceivablesValue(num(d.receivables ?? d.receivables_value));
        setLiabilitiesValue(num(d.liabilities ?? d.liabilities_value));
        setGeneralUdhaarReceivable(num(d.general_udhaar_receivable));
        setLoadingPayable(num(d.loading_payable));
        setCashBalance(num(d.cash ?? d.cash_balance ?? d.suggested_cash));
        setBankBalance(num(d.bank ?? d.bank_balance ?? d.suggested_bank));
        if (num(d.silver_rate_per_gram) > 0) setSilverRatePerGram(num(d.silver_rate_per_gram));
        else if (num(d.nisab_silver_pkr ?? d.nisab) > 0)
          setSilverRatePerGram(Math.round((num(d.nisab_silver_pkr ?? d.nisab) / 612.36) * 100) / 100);
        if (d.zakat_rate) setZakatRate(num(d.zakat_rate));
      } else {
        setLoadError(
          baseRes.message ||
            'Store figures could not be loaded. Values below are NOT from your records — do not save until this loads.'
        );
      }

      if (histRes.success && histRes.data) {
        setHistoryRecords(histRes.data);
        setHistoryError(null);
      } else {
        setHistoryError(histRes.message || 'Saved Zakat history could not be loaded. An empty list below does not mean no records exist.');
      }
    } catch (err) {
      console.error('Error fetching Zakat baseline:', err);
      setLoadError(
        'Store figures could not be loaded. Values below are NOT from your records — do not save until this loads.'
      );
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    fetchBaseline();
  }, []);

  // Net calculations
  const totalAssets =
    Number(cashBalance || 0) +
    Number(bankBalance || 0) +
    Number(inventoryValue || 0) +
    Number(receivablesValue || 0);

  const netZakatable = Math.max(0, totalAssets - Number(liabilitiesValue || 0));
  // A zero/blank silver rate makes Nisab 0, which would falsely mark
  // Nisab "reached" and save a meaningless assessment.
  const silverRateValid = Number.isFinite(Number(silverRatePerGram)) && Number(silverRatePerGram) > 0;
  const zakatRateValid =
    Number.isFinite(Number(zakatRate)) && Number(zakatRate) > 0 && Number(zakatRate) <= 100;
  const amountsValid = [cashBalance, bankBalance, inventoryValue, receivablesValue, liabilitiesValue].every(
    (v) => Number.isFinite(Number(v)) && Number(v) >= 0
  );
  const baselineLoaded = !isLoading && !loadError;
  const canSaveZakat =
    baselineLoaded && silverRateValid && zakatRateValid && amountsValid && fiscalYear.trim() !== '';
  const saveBlockReason = !baselineLoaded
    ? 'Store figures have not loaded — retry first, then save.'
    : !silverRateValid
      ? 'Enter a silver rate above 0 — Nisab cannot be calculated without it.'
      : !zakatRateValid
        ? 'Enter a valid Zakat rate (above 0, up to 100).'
        : !amountsValid
          ? 'All amounts must be 0 or greater.'
          : fiscalYear.trim() === ''
            ? 'Enter the fiscal / Hijri year.'
            : null;
  const isNisabReached = silverRateValid && netZakatable >= nisabSilver;
  const calculatedZakat = isNisabReached ? (netZakatable * (zakatRate / 100)) : 0;

  const zakatSaveIdempotencyRef = useRef<IdempotencyRef>(null);
  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!canSaveZakat) {
      setSaveError(saveBlockReason || 'Zakat record cannot be saved — please check the values.');
      return;
    }
    setIsSaving(true);
    setSaveSuccess(false);
    setSaveError(null);

    try {
      // Persist the (possibly edited) silver rate so the next visit and
      // the backend Nisab use the same market rate.
      if (Number(silverRatePerGram) > 0) {
        const rateRes = await apiRequest('/api/settings', {
          method: 'POST',
          body: JSON.stringify({ silver_rate_per_gram: Number(silverRatePerGram) }),
        });
        if (!rateRes.success) {
          setSaveError(rateRes.message || 'Silver rate could not be saved to settings.');
          setIsSaving(false);
          return;
        }
      }
      const zakatPayload = {
        fiscal_year: fiscalYear,
        cash_balance: cashBalance,
        bank_balance: bankBalance,
        inventory_value: inventoryValue,
        receivables_value: receivablesValue,
        liabilities_value: liabilitiesValue,
        net_zakatable_amount: netZakatable,
        zakat_rate: zakatRate,
        silver_rate_per_gram: Number(silverRatePerGram) || 0,
        nisab_silver_pkr: nisabSilver,
        calculated_zakat: calculatedZakat,
        notes: notes,
      };
      const res = await apiRequest('/api/zakat/save', {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKeyFor(zakatSaveIdempotencyRef, zakatPayload, 'zakat-save'),
        },
        body: JSON.stringify(zakatPayload),
      });

      if (res.success) {
        zakatSaveIdempotencyRef.current = null;
        setSaveSuccess(true);
        const histRes = await apiRequest<any[]>('/api/zakat/records');
        if (histRes.success && histRes.data) {
          setHistoryRecords(histRes.data);
          setHistoryError(null);
        } else {
          setHistoryError('Record saved, but the history list could not be refreshed. Use Retry below.');
        }
        setTimeout(() => setSaveSuccess(false), 4000);
      } else {
        setSaveError(res.message || 'Zakat record could not be saved. Please try again.');
      }
    } catch (err) {
      console.error('Error saving Zakat record:', err);
      setSaveError('Zakat record could not be saved. Please try again.');
    } finally {
      setIsSaving(false);
    }
  };

  const handleDeleteHistory = async (id: number) => {
    if (!window.confirm('Delete this historical Zakat record?')) return;
    setHistoryError(null);
    setHistorySuccess(null);
    try {
      const res = await apiRequest(`/api/zakat/records/${id}`, { method: 'DELETE' });
      if (res.success) {
        setHistoryRecords((prev) => prev.filter((r) => r.id !== id));
        setHistorySuccess('Zakat record deleted.');
      } else {
        setHistoryError(res.message || 'This Zakat record could not be deleted. It has NOT been removed.');
      }
    } catch (err) {
      console.error('Error deleting record:', err);
      setHistoryError('This Zakat record could not be deleted. It has NOT been removed — please try again.');
    }
  };

  return (
    <div className="flex-1 p-3 sm:p-6 lg:p-8 bg-stone-50 overflow-y-auto space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-xl lg:text-2xl font-black text-stone-900 tracking-tight flex items-center space-x-2">
            <Moon className="w-6 h-6 text-emerald-700" />
            <span>Islamic Business Zakat Calculator (Urud al-Tijarah)</span>
          </h1>
          <p className="text-xs text-stone-600 mt-0.5">
            Compliant Fiqh calculation on commercial merchandise, warehouse inventory, cash liquidity & market receivables.
          </p>
        </div>

        <div className="flex items-center space-x-2">
          <button
            type="button"
            onClick={() => window.print()}
            className="inline-flex items-center space-x-1.5 px-3 py-2 bg-stone-900 hover:bg-stone-800 text-white rounded-lg text-xs font-bold transition-colors"
          >
            <Printer className="w-4 h-4" />
            <span>Print Assessment</span>
          </button>
        </div>
      </div>

      {/* Shariah Guidance Banner */}
      <div className="p-4 bg-emerald-50 border border-emerald-200 rounded-xl text-xs text-emerald-900 flex items-start space-x-3">
        <BookOpen className="w-5 h-5 text-emerald-700 shrink-0 mt-0.5" />
        <div className="space-y-1">
          <div className="font-bold text-emerald-950">
            Shariah Principles for Hardware & Sanitary Store Zakat:
          </div>
          <p className="text-emerald-800 leading-relaxed">
            1. <strong>Commercial Stock (Maal-e-Tijarat)</strong>: All pipes, tiles, sanitary fittings, and paints are evaluated at wholesale purchase cost (not retail counter price).
            <br />
            2. <strong>Market Receivables (Udhaar)</strong>: Include credit given to trusted contractors who will pay back.
            <br />
            3. <strong>Immediate Payables</strong>: Factory debts due for raw stock purchases are deducted from the gross assets.
            <br />
            4. <strong>Nisab Threshold</strong>: 52.5 Tolas (612.36g) of Silver (~Rs. {formatMoney(nisabSilver)}). If net zakatable wealth exceeds Nisab, 2.5% is obligatory.
          </p>
        </div>
      </div>

      {loadError && !isLoading && (
        <div className="p-3.5 bg-amber-50 border border-amber-300 rounded-xl text-xs text-amber-900 flex items-center justify-between gap-3">
          <span className="flex items-center space-x-2">
            <AlertCircle className="w-4 h-4 text-amber-700 shrink-0" />
            <span className="font-semibold">{loadError}</span>
          </span>
          <button
            type="button"
            onClick={fetchBaseline}
            className="shrink-0 px-3 py-1.5 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-xs font-bold"
          >
            Retry
          </button>
        </div>
      )}

      {isLoading ? (
        <div className="py-16 text-center text-stone-400 bg-white rounded-xl border border-stone-200">
          <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-emerald-600" />
          Loading store assets, warehouse valuation, and receivables...
        </div>
      ) : (
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          {/* Interactive Calculator Form (2 Columns) */}
          <div className="lg:col-span-2 space-y-6">
            <form onSubmit={handleSave} className="bg-white p-6 rounded-xl border border-stone-200 shadow-xs space-y-5">
              <div className="flex justify-between items-center pb-3 border-b border-stone-200">
                <h2 className="text-sm font-black text-stone-900 flex items-center space-x-2">
                  <Calculator className="w-4 h-4 text-emerald-600" />
                  <span>Annual Assessment Assets & Liabilities</span>
                </h2>
                <div className="flex items-center space-x-2">
                  <label className="text-xs font-bold text-stone-600">Fiscal / Hijri Year:</label>
                  <input
                    type="text"
                    required
                    aria-label="Fiscal / Hijri year"
                    value={fiscalYear}
                    onChange={(e) => setFiscalYear(e.target.value)}
                    className="px-2 py-1 bg-stone-50 border border-stone-300 rounded text-xs font-bold text-stone-800 w-36"
                  />
                </div>
              </div>

              {/* Section 1: Business Assets */}
              <div className="space-y-3">
                <h3 className="text-xs font-black text-stone-700 uppercase tracking-wider">
                  1. Zakatable Business Assets (+)
                </h3>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  {/* Stock Value */}
                  <div>
                    <label className="block text-xs font-bold text-stone-700 mb-1">
                      Warehouse Stock Value (Purchase Cost) *
                    </label>
                    <input
                      type="number"
                      min="0"
                      required
                      value={inventoryValue}
                      onChange={(e) => setInventoryValue(Number(e.target.value))}
                      className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-bold text-stone-900 focus:ring-1 focus:ring-emerald-500"
                    />
                    <span className="text-[11px] text-stone-400">
                      Auto-loaded from live store catalog at purchase price
                    </span>
                  </div>

                  {/* Market Receivables */}
                  <div>
                    <label className="block text-xs font-bold text-stone-700 mb-1">
                      Customer Receivables (Good Udhaar) *
                    </label>
                    <input
                      type="number"
                      min="0"
                      required
                      value={receivablesValue}
                      onChange={(e) => setReceivablesValue(Number(e.target.value))}
                      className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-bold text-stone-900 focus:ring-1 focus:ring-emerald-500"
                    />
                    <span className="text-[11px] text-stone-400">
                      Loaded from customer khata balances — edit if some udhaar is not recoverable.
                      Includes General Udhaar receivable: Rs. {formatMoney(generalUdhaarReceivable)}
                    </span>
                  </div>

                  {/* Cash in Hand */}
                  <div>
                    <label className="block text-xs font-bold text-stone-700 mb-1">
                      Cash in Hand (Counter Drawer / Safe) *
                    </label>
                    <input
                      type="number"
                      min="0"
                      required
                      value={cashBalance}
                      onChange={(e) => setCashBalance(Number(e.target.value))}
                      className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-bold text-stone-900 focus:ring-1 focus:ring-emerald-500"
                    />
                    <span className="text-[11px] text-stone-400">
                      Loaded from store cash records — edit to the actual drawer/safe cash on the Zakat date
                    </span>
                  </div>

                  {/* Bank Accounts */}
                  <div>
                    <label className="block text-xs font-bold text-stone-700 mb-1">
                      Business Bank Balances *
                    </label>
                    <input
                      type="number"
                      min="0"
                      required
                      value={bankBalance}
                      onChange={(e) => setBankBalance(Number(e.target.value))}
                      className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-bold text-stone-900 focus:ring-1 focus:ring-emerald-500"
                    />
                    <span className="text-[11px] text-stone-400">
                      Loaded from store bank records — edit to the actual combined bank balance (Meezan, HBL, etc.)
                    </span>
                  </div>
                </div>

                <div className="p-3 bg-stone-100 rounded-lg flex justify-between items-center text-xs font-bold text-stone-800">
                  <span>Gross Zakatable Pool (Assets):</span>
                  <span className="text-emerald-800 font-black text-sm">
                    Rs. {formatMoney(totalAssets)}
                  </span>
                </div>
              </div>

              {/* Section 2: Deductible Liabilities */}
              <div className="space-y-3 pt-2">
                <h3 className="text-xs font-black text-stone-700 uppercase tracking-wider">
                  2. Deductible Current Liabilities (-)
                </h3>

                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Supplier & Factory Payables (Immediate Debts) *
                  </label>
                  <input
                    type="number"
                    min="0"
                    required
                    value={liabilitiesValue}
                    onChange={(e) => setLiabilitiesValue(Number(e.target.value))}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-bold text-rose-700 focus:ring-1 focus:ring-emerald-500"
                  />
                  <span className="text-[11px] text-stone-400">
                    Loaded from supplier payables — edit if needed (cement mills, pipe factories & distributors).
                    Includes Loading payable to mazdoor (amanat): Rs. {formatMoney(loadingPayable)}
                  </span>
                </div>
              </div>

              {/* Silver rate / Nisab (editable market rate) */}
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Silver Rate (Rs. per gram) *
                  </label>
                  <input
                    type="number"
                    min="0"
                    step="0.01"
                    required
                    value={silverRatePerGram}
                    onChange={(e) => setSilverRatePerGram(Number(e.target.value))}
                    className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs font-bold text-stone-900 focus:ring-1 focus:ring-emerald-500"
                  />
                  {silverRateValid ? (
                    <span className="text-[11px] text-stone-400">
                      Current market silver rate — saved to settings for next time
                    </span>
                  ) : (
                    <span className="text-[11px] font-bold text-rose-700">
                      A silver rate above 0 is required — otherwise Nisab and Zakat will be wrong.
                    </span>
                  )}
                </div>
                <div>
                  <label className="block text-xs font-bold text-stone-700 mb-1">
                    Silver Nisab (612.36g × rate)
                  </label>
                  <div className="w-full px-3 py-2 bg-stone-100 border border-stone-200 rounded-lg text-xs font-black text-stone-800">
                    Rs. {formatMoney(nisabSilver)}
                  </div>
                  <span className="text-[11px] text-stone-400">
                    52.5 tolas of silver at the rate above
                  </span>
                </div>
              </div>

              {/* Notes */}
              <div>
                <label className="block text-xs font-bold text-stone-700 mb-1">
                  Assessment Notes & Shariah Auditor / Mufti Name
                </label>
                <textarea
                  rows={2}
                  placeholder="e.g. Calculated on 1st of Ramadan by Imtayaz Ali; reviewed by local Mufti."
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  className="w-full px-3 py-2 border border-stone-300 rounded-lg text-xs"
                />
              </div>

              <div className="flex items-center justify-between pt-3 border-t border-stone-200">
                {saveError ? (
                  <span className="text-xs font-bold text-rose-700 flex items-center space-x-1">
                    <AlertCircle className="w-4 h-4" />
                    <span>{saveError}</span>
                  </span>
                ) : saveSuccess ? (
                  <span className="text-xs font-bold text-emerald-700 flex items-center space-x-1">
                    <CheckCircle2 className="w-4 h-4" />
                    <span>Assessment saved to permanent records!</span>
                  </span>
                ) : saveBlockReason ? (
                  <span className="text-[11px] font-bold text-amber-800">{saveBlockReason}</span>
                ) : (
                  <span className="text-[11px] text-stone-400">
                    Saves assessment with complete audit trail
                  </span>
                )}

                <button
                  type="submit"
                  disabled={isSaving || !canSaveZakat}
                  title={saveBlockReason || undefined}
                  className="inline-flex items-center space-x-1.5 px-5 py-2 bg-emerald-700 hover:bg-emerald-800 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg text-xs font-bold transition-colors"
                >
                  <Save className="w-4 h-4" />
                  <span>{isSaving ? 'Saving...' : 'Save Zakat Record'}</span>
                </button>
              </div>
            </form>

            {(historyError || historySuccess) && (
              <div role="alert" className={`p-3.5 rounded-xl border text-xs font-semibold flex items-center justify-between gap-3 ${historyError ? 'bg-red-50 border-red-200 text-red-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'}`}>
                <span className="flex items-center space-x-2">
                  {historyError ? <AlertCircle className="w-4 h-4 shrink-0" /> : <CheckCircle2 className="w-4 h-4 shrink-0" />}
                  <span>{historyError || historySuccess}</span>
                </span>
                {historyError && (
                  <button type="button" onClick={fetchBaseline} className="shrink-0 px-3 py-1.5 bg-red-700 hover:bg-red-800 text-white rounded-lg font-bold">Retry</button>
                )}
              </div>
            )}

            {/* Saved History Table */}
            <div className="bg-white rounded-xl border border-stone-200 shadow-xs overflow-hidden">
              <div className="p-4 bg-stone-50 border-b border-stone-200 flex items-center justify-between">
                <div className="flex items-center space-x-2">
                  <History className="w-4 h-4 text-stone-500" />
                  <h3 className="font-bold text-xs text-stone-800 uppercase tracking-wider">
                    Previous Saved Zakat Assessments ({historyRecords.length})
                  </h3>
                </div>
              </div>

              <div className="overflow-x-auto">
                <table className="w-full text-left border-collapse text-xs">
                  <thead>
                    <tr className="bg-stone-100 text-stone-600 font-bold uppercase border-b border-stone-200 text-[11px]">
                      <th className="py-2.5 px-4">Fiscal Year</th>
                      <th className="py-2.5 px-4 text-right">Net Wealth Pool</th>
                      <th className="py-2.5 px-4 text-center">Rate</th>
                      <th className="py-2.5 px-4 text-right">Zakat Due</th>
                      <th className="py-2.5 px-4">Notes</th>
                      <th className="py-2.5 px-4 text-center">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-stone-200">
                    {historyRecords.length === 0 ? (
                      <tr>
                        <td colSpan={6} className="py-6 text-center text-stone-400">
                          No previous Zakat records saved yet.
                        </td>
                      </tr>
                    ) : (
                      historyRecords.map((rec) => (
                        <tr key={rec.id} className="hover:bg-stone-50">
                          <td className="py-2.5 px-4 font-bold text-stone-900">{rec.fiscal_year}</td>
                          <td className="py-2.5 px-4 text-right font-medium text-stone-800">
                            Rs. {formatMoney(rec.net_zakatable_amount)}
                          </td>
                          <td className="py-2.5 px-4 text-center font-mono text-stone-500">
                            {rec.zakat_rate}%
                          </td>
                          <td className="py-2.5 px-4 text-right font-black text-emerald-700">
                            Rs. {formatMoney(rec.calculated_zakat)}
                          </td>
                          <td className="py-2.5 px-4 text-stone-500 text-[11px] truncate max-w-xs">
                            {rec.notes || '-'}
                          </td>
                          <td className="py-2.5 px-4 text-center">
                            <button
                              type="button"
                              onClick={() => handleDeleteHistory(rec.id)}
                              className="p-2 text-stone-400 hover:text-rose-600 rounded transition-colors"
                              title="Delete Record"
                              aria-label={`Delete Zakat record for ${rec.fiscal_year}`}
                            >
                              <Trash2 className="w-3.5 h-3.5" />
                            </button>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          {/* Real-time Assessment Summary Card (Right Column) */}
          <div className="space-y-6">
            <div className="bg-emerald-900 text-white p-6 rounded-xl shadow-lg border border-emerald-950 space-y-4">
              <div className="flex justify-between items-center pb-3 border-b border-emerald-800">
                <span className="text-xs font-bold uppercase tracking-wider text-emerald-300">
                  Zakat Summary Result
                </span>
                <span className="text-xs font-mono text-emerald-200">{fiscalYear}</span>
              </div>

              <div className="space-y-3 text-xs">
                <div className="flex justify-between text-emerald-200">
                  <span>Gross Business Assets:</span>
                  <span className="font-bold text-white">Rs. {formatMoney(totalAssets)}</span>
                </div>

                <div className="flex justify-between text-emerald-200">
                  <span>Less: Factory Liabilities:</span>
                  <span className="font-bold text-rose-300">
                    - Rs. {formatMoney(liabilitiesValue)}
                  </span>
                </div>

                <div className="pt-2 border-t border-emerald-800 flex justify-between font-bold text-sm">
                  <span className="text-emerald-100">Net Zakatable Pool:</span>
                  <span className="text-white">Rs. {formatMoney(netZakatable)}</span>
                </div>
              </div>

              {/* Nisab Comparison */}
              <div className="p-3 bg-emerald-950/60 rounded-lg text-xs space-y-1 border border-emerald-800/80">
                <div className="flex justify-between items-center">
                  <span className="text-stone-300 font-medium">Silver Nisab Standard:</span>
                  <span className="font-bold text-stone-200">
                    Rs. {formatMoney(nisabSilver)}
                  </span>
                </div>
                <div className="text-[11px] flex items-center space-x-1.5 pt-1">
                  {isNisabReached ? (
                    <>
                      <CheckCircle2 className="w-4 h-4 text-emerald-400 shrink-0" />
                      <span className="text-emerald-300 font-bold">
                        Nisab Exceeded — Zakat is Fard (Obligatory)
                      </span>
                    </>
                  ) : (
                    <>
                      <AlertCircle className="w-4 h-4 text-amber-400 shrink-0" />
                      <span className="text-amber-300 font-bold">
                        Net wealth is below the Nisab threshold.
                      </span>
                    </>
                  )}
                </div>
              </div>

              {/* Final Amount Due */}
              <div className="pt-2">
                <span className="block text-xs font-bold uppercase tracking-wider text-emerald-300 mb-1">
                  Total Zakat Payable (2.5% Rate)
                </span>
                <div className="text-3xl font-black text-amber-300">
                  Rs. {formatMoney(Math.round(calculatedZakat))}
                </div>
                <span className="text-[11px] text-emerald-300 mt-1 block">
                  Disburse to eligible Asnaf-e-Zakat (the poor, destitute & needy).
                </span>
              </div>
            </div>

            {/* Distribution Checklist */}
            <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-3 text-xs">
              <h4 className="font-bold text-stone-900 uppercase tracking-wider text-[11px]">
                Recommended Distribution Guidelines:
              </h4>
              <ul className="space-y-2 text-stone-600">
                <li className="flex items-start space-x-2">
                  <span className="font-bold text-emerald-600">•</span>
                  <span>Give preference to deserving relatives or neighbors who do not possess Nisab.</span>
                </li>
                <li className="flex items-start space-x-2">
                  <span className="font-bold text-emerald-600">•</span>
                  <span>Daily labor workers (Mazdoor) & shop helpers from low-income families.</span>
                </li>
                <li className="flex items-start space-x-2">
                  <span className="font-bold text-emerald-600">•</span>
                  <span>Verified Islamic madrasas and charitable hospitals (Mustahqeen).</span>
                </li>
              </ul>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};
