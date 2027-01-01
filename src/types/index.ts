export type Role = 'ADMIN' | 'CASHIER';

export interface User {
  id: number;
  name: string;
  username: string;
  email: string;
  role: Role;
  status: 'active' | 'inactive';
  branch_id?: number;
  branch_name?: string;
  branch_code?: string;
  created_at?: string;
}

export interface AuthState {
  user: User | null;
  token: string | null;
  isAuthenticated: boolean;
  isLoading: boolean;
}

export type ProductUnit =
  | 'Piece'
  | 'Box'
  | 'Bag'
  | 'Meter'
  | 'Feet'
  | 'Kg'
  | 'Ton'
  | 'Liter'
  | 'Set'
  | 'Roll';

export interface Category {
  id: number;
  name: string;
  code: string;
  description?: string;
  created_at?: string;
  products_count?: number;
  subcategories?: Subcategory[];
}

export interface Subcategory {
  id: number;
  category_id: number;
  name: string;
  created_at?: string;
  products_count?: number;
}

export interface InventorySummary {
  total_products: number;
  total_items?: number;
  total_units: number;
  total_cost_value: number;
  total_retail_value: number;
  potential_profit: number;
  out_of_stock_count: number;
  low_stock_count: number;
}

export interface InventoryTransaction {
  id: number;
  product_id: number;
  product_name: string;
  sku: string;
  unit: string;
  transaction_type: 'OPENING_STOCK' | 'PURCHASE' | 'SALE' | 'SALE_RETURN' | 'PURCHASE_RETURN' | 'SALE_VOID' | 'ADJUSTMENT_IN' | 'ADJUSTMENT_OUT' | string;
  reference_type: string;
  reference_id?: number | null;
  quantity: number;
  unit_cost: number;
  stock_before: number;
  stock_after: number;
  notes?: string;
  user_name?: string;
  creator_name?: string;
  branch_id?: number | null;
  branch_name?: string | null;
  created_at: string;
}

export interface Product {
  id: number;
  sku: string;
  barcode: string;
  name: string;
  category_id: number;
  category_name?: string;
  subcategory_id?: number | null;
  subcategory_name?: string | null;
  brand: string;
  variant_group?: string | null;
  color_name?: string | null;
  color_code?: string | null;
  packing?: string | null;
  description: string;
  unit: ProductUnit;
  purchase_price: number;
  previous_cost?: number;
  cost_change_percent?: number;
  pricing_mode?: 'FIXED' | 'MARKUP' | 'MARGIN';
  markup_percentage?: number;
  margin_percentage?: number;
  auto_price_update?: boolean | number;
  last_cost_update?: string;
  weighted_avg_cost?: number;
  selling_price: number;
  wholesale_price: number;
  current_stock: number;
  minimum_stock: number;
  supplier_id?: number | null;
  supplier_name?: string | null;
  image_url?: string;
  show_on_storefront?: boolean | number;
  status: 'active' | 'inactive' | 'discontinued';
  created_at: string;
  updated_at?: string;
}

export interface ProductPriceHistory {
  id: number;
  product_id: number;
  branch_id?: number;
  branch_name?: string;
  product_name?: string;
  product_sku?: string;
  old_cost: number;
  new_cost: number;
  cost_change_percent: number;
  old_selling_price: number;
  new_selling_price: number;
  price_change_percent: number;
  pricing_mode?: string;
  reason?: string;
  purchase_id?: number;
  purchase_number?: string;
  user_id?: number;
  user_name?: string;
  created_at: string;
}

export interface InventoryBatch {
  id: number;
  product_id: number;
  branch_id: number;
  branch_name?: string;
  purchase_id?: number;
  purchase_number?: string;
  supplier_id?: number;
  supplier_name?: string;
  supplier_company?: string;
  batch_number: string;
  unit_cost: number;
  initial_quantity: number;
  remaining_quantity: number;
  received_date: string;
  expiry_date?: string;
  notes?: string;
  created_at: string;
}

export interface PriceChangeAlert {
  id: number;
  name: string;
  sku: string;
  unit: string;
  category_name?: string;
  current_cost: number;
  previous_cost: number;
  cost_change_percent: number;
  selling_price: number;
  pricing_mode: string;
  markup_percentage: number;
  margin_percentage: number;
  auto_price_update: boolean | number;
  last_cost_update?: string;
  current_margin_percent: number;
  current_stock: number;
}

export interface Customer {
  id: number;
  name: string;
  phone: string;
  email: string;
  address: string;
  credit_limit: number;
  total_purchases: number;
  total_paid: number;
  outstanding_balance: number;
  advance_amount?: number;
  is_walk_in: boolean;
  created_at: string;
}

export interface Supplier {
  id: number;
  name: string;
  company: string;
  phone: string;
  email: string;
  address: string;
  total_purchases: number;
  paid_amount: number;
  payable_balance: number;
  status?: string;
  purchases_count?: number;
  created_at: string;
}

// ---- Stage E: branch dimension + reports ----
export interface Expense {
  id: number;
  title: string;
  category: string;
  amount: number;
  payment_method: string;
  expense_date: string;
  description?: string | null;
  recorded_by_name?: string | null;
  // Null for legacy rows recorded before branch scoping.
  branch_id?: number | null;
  branch_name?: string | null;
  // M-17 reversal (migration 039).
  status?: 'ACTIVE' | 'VOID';
  voided_at?: string | null;
}

export interface DailyBranchReportRow {
  // Null = activity that could not be attributed to a branch.
  branch_id: number | null;
  branch_name?: string | null;
  branch_code?: string | null;
  sales_count: number;
  sales_total: number;
  checkout_cash_received: number;
  khata_received: number;
  khata_cash_received: number;
  supplier_payments_paid: number;
  supplier_cash_paid: number;
  expenses_total: number;
  cash_expenses: number;
  // M-04: ADMIN drawer-bypass cash expenses, own line, excluded
  // from net_cash_movement.
  bypass_cash_expenses?: number;
  // Paint/hawala cash terms enter net_cash_movement; bank columns
  // are separate and never do. Optional for older backends.
  paint_card_cash_out?: number;
  paint_card_claim_cash_received?: number;
  paint_card_claim_bank_received?: number;
  hawala_cash_out?: number;
  hawala_client_cash_received?: number;
  hawala_client_bank_received?: number;
  loading_fee_cash_out?: number;
  general_udhaar_cash_out?: number;
  general_udhaar_cash_in?: number;
  // Stage F opening balances: informational, excluded from net movement.
  opening_cash: number;
  opening_bank: number;
  void_count?: number;
  void_amount?: number;
  void_cash_refund?: number;
  sales_return_count?: number;
  sales_return_amount?: number;
  sales_return_cash_refund?: number;
  net_cash_movement: number;
}

// Same numeric fields as a branch row, without the branch identity.
export type DailyBranchReportTotal = Omit<
  DailyBranchReportRow,
  'branch_id' | 'branch_name' | 'branch_code'
>;

export interface DailyBranchReport {
  date: string;
  branches: DailyBranchReportRow[];
  // Null for cashiers, who only receive their own branch row.
  total: DailyBranchReportTotal | null;
}

export interface DashboardBranchBreakdown {
  branch_id: number | null;
  branch_name?: string | null;
  branch_code?: string | null;
  today_sales: number;
  today_expenses: number;
  month_sales: number;
  month_expenses: number;
}

export interface DashboardMetrics {
  todaySales: number;
  // ADMIN only: todaySales = todaySalesActual - generalUdhaarGivenToday
  // + generalUdhaarRepaidToday. Cashiers get actual sales and 0s.
  todaySalesActual?: number;
  generalUdhaarGivenToday?: number;
  generalUdhaarRepaidToday?: number;
  // ADMIN only: also - hawalaPaidToday + hawalaClientFundsToday.
  hawalaPaidToday?: number;
  hawalaClientFundsToday?: number;
  todayProfit: number;
  todayExpenses: number;
  todayOrdersCount: number;
  totalProducts: number;
  totalInventoryCostValue: number;
  totalInventoryRetailValue: number;
  lowStockCount: number;
  outOfStockCount: number;
  totalCustomers: number;
  totalSuppliers: number;
  customerOutstandingBalance: number;
  supplierPayableBalance: number;
  chartData: {
    label: string;
    sales: number;
    profit: number;
    expenses: number;
  }[];
  recentSales: {
    id: number;
    invoice_number: string;
    customer_name: string;
    grand_total: number;
    paid_amount: number;
    due_amount: number;
    payment_method: string;
    payment_status: string;
    created_at: string;
    cashier_name: string;
  }[];
  branch_breakdown?: DashboardBranchBreakdown[];
  lowStockProducts: {
    id: number;
    sku: string;
    name: string;
    category_name: string;
    unit: string;
    current_stock: number;
    minimum_stock: number;
    purchase_price: number;
    selling_price: number;
  }[];
}

export interface StoreSettings {
  store_name: string;
  owner_name?: string;
  tagline?: string;
  store_logo?: string;
  address: string;
  phone: string;
  phone_primary?: string;
  phone_secondary?: string;
  whatsapp?: string;
  email: string;
  currency: string;
  invoice_prefix: string;
  tax_rate: number;
  default_discount: number;
  low_stock_threshold: number;
  zakat_rate: number;
  silver_rate_per_gram?: number;
  allow_negative_stock?: boolean | string;
  inventory_costing_method?: 'FIFO' | 'WEIGHTED_AVERAGE' | 'AVCO' | string;
  invoice_footer: string;
}

export interface SaleItem {
  id?: number;
  sale_id?: number;
  product_id: number;
  product_name?: string;
  sku?: string;
  unit?: string;
  quantity: number; // Total Purchased Quantity
  delivered_quantity?: number; // Delivered / Picked Up quantity
  remaining_delivery?: number; // Remaining Balance = quantity - returned_quantity - delivered_quantity (D-12)
  unit_cost?: number;
  unit_price: number;
  discount: number;
  line_total: number;
  line_profit?: number;
  returned_quantity?: number;
  remaining_quantity?: number;
}

export interface SaleDeliveryLog {
  id: number;
  sale_id: number;
  sale_item_id: number;
  product_name?: string;
  delivered_quantity: number;
  total_delivered_after: number;
  remaining_after: number;
  notes?: string;
  delivered_by?: number;
  delivered_by_name?: string;
  created_at: string;
}

export interface SalesReturnItem {
  id?: number;
  return_id?: number;
  sale_item_id: number;
  product_id: number;
  product_name?: string;
  returned_quantity: number;
  unit_price: number;
  refund_line_total: number;
}

export interface SalesReturn {
  id: number;
  return_number: string;
  sale_id: number;
  customer_id: number;
  total_refund_amount: number;
  refund_type: 'CASH_REFUND' | 'LEDGER_ADJUSTMENT' | 'MIXED';
  cash_refund_amount: number;
  ledger_credit_amount: number;
  reason?: string;
  processed_by?: number;
  processed_by_name?: string;
  created_at: string;
  items?: SalesReturnItem[];
}

export interface Sale {
  id: number;
  invoice_number: string;
  customer_id: number;
  customer_name: string;
  customer_phone?: string;
  customer_address?: string;
  customer_current_balance?: number;
  is_walk_in?: boolean;
  sale_date: string;
  subtotal: number;
  tax_amount: number;
  discount_amount: number;
  loading_fee?: number;
  grand_total: number;
  original_grand_total?: number;
  net_total?: number;
  cogs_total?: number;
  gross_profit?: number;
  paid_amount: number;
  tendered_amount?: number;
  change_amount?: number;
  advance_applied?: number;
  due_amount: number;
  returned_amount?: number;
  payment_method: string;
  payment_status: 'PAID' | 'PARTIAL' | 'DUE';
  // Sale lifecycle status (ADMIN sale void). Absent on older payloads,
  // which are treated as COMPLETED.
  status?: 'COMPLETED' | 'VOID';
  voided_at?: string | null;
  void_reason?: string | null;
  voided_by?: number | null;
  voided_by_name?: string | null;
  void_shift_id?: number | null;
  void_checkout_refund?: number;
  void_cash_refund?: number;
  void_advance_restored?: number;
  void_due_cancelled?: number;
  void_refund_reference?: string | null;
  delivery_status?: 'DELIVERED' | 'PARTIAL_DELIVERY' | 'PENDING_DELIVERY' | 'PARTIAL' | 'PENDING' | string;
  total_purchased_qty?: number;
  total_delivered_qty?: number;
  total_remaining_qty?: number;
  cashier_id: number;
  cashier_name?: string;
  branch_id?: number;
  branch_name?: string;
  branch_code?: string;
  branch_address?: string;
  branch_phone?: string;
  items_count?: number;
  items?: SaleItem[];
  returns?: SalesReturn[];
  delivery_logs?: SaleDeliveryLog[];
  settings?: Record<string, string>;
}

// GET /api/sales/{id}/void-preview (ADMIN only) breakdown shown before an
// ADMIN confirms POST /api/sales/{id}/void. Money fields may arrive as
// numeric strings (DECIMAL columns), so consumers coerce with Number().
// Extra backend fields are tolerated via the index signature.
export interface SaleVoidPreview {
  checkout_refund?: number | string;
  cash_refund?: number | string;
  external_refund?: number | string;
  advance_restored?: number | string;
  due_cancelled?: number | string;
  blockers?: Array<string | { code?: string; message?: string; reason?: string }>;
  can_void?: boolean;
  goods_received_required?: boolean;
  requires_goods_received?: boolean;
  delivered_quantity?: number | string;
  total_quantity?: number | string;
  requires_refund_reference?: boolean;
  requires_open_shift?: boolean;
  session_branch_matches?: boolean;
  delivery_status?: string;
  status?: string;
  [key: string]: any;
}

export interface Branch {
  id: number;
  name: string;
  code: string;
  address?: string;
  phone?: string;
  manager_name?: string;
  is_main: number | boolean;
  status: 'ACTIVE' | 'INACTIVE';
  total_products?: number;
  total_units?: number;
  sales_count?: number;
  total_revenue?: number;
  created_at?: string;
}

export interface BranchStockBreakdown {
  branch_id: number;
  branch_name: string;
  branch_code: string;
  current_stock: number;
  minimum_stock: number;
}

export interface ProductBranchStockMatrix {
  id: number;
  sku: string;
  barcode: string;
  name: string;
  brand: string;
  unit: string;
  category_name?: string;
  purchase_price: number;
  selling_price: number;
  total_stock: number;
  minimum_stock: number;
  branches: BranchStockBreakdown[];
}

export interface StockTransferItem {
  id?: number;
  transfer_id?: number;
  product_id: number;
  product_name?: string;
  sku?: string;
  unit?: string;
  quantity: number;
}

export interface StockTransfer {
  id: number;
  transfer_number: string;
  transfer_date: string;
  from_branch_id: number;
  from_branch_name: string;
  from_branch_code: string;
  to_branch_id: number;
  to_branch_name: string;
  to_branch_code: string;
  status: 'COMPLETED' | 'PENDING' | 'CANCELLED' | 'REVERSED';
  // M-20 transfer reversal (migration 041): a reversal row points
  // at its original; a reversed original carries reversed_at/by
  // plus the linked reversal's id/number.
  reversal_of_id?: number | string | null;
  reversed_at?: string | null;
  reversed_by?: number | string | null;
  reversed_by_name?: string | null;
  reversal_id?: number | string | null;
  reversal_number?: string | null;
  original_transfer_number?: string | null;
  notes?: string;
  created_by_name?: string;
  items_count?: number;
  total_quantity?: number;
  items?: StockTransferItem[];
  created_at: string;
}

export interface BranchPerformanceSummary {
  branch_id: number;
  branch_name: string;
  branch_code: string;
  is_main: boolean;
  address?: string;
  today: { orders: number; revenue: number; paid: number; due: number };
  weekly: { orders: number; revenue: number };
  monthly: { orders: number; revenue: number };
  all_time: { orders: number; revenue: number; paid: number; due: number };
  inventory: {
    total_products: number;
    total_units: number;
    total_cost_value: number;
    total_retail_value: number;
    out_of_stock: number;
    low_stock: number;
  };
}

export interface CashierCollectionRow {
  cashier_id: number;
  cashier_name: string;
  branch_id: number;
  branch_name: string;
  branch_code: string;
  invoices_count: number;
  total_billed: number;
  cash_collected: number;
  bank_card_collected: number;
  total_collected: number;
  total_due: number;
  returns_count: number;
  total_refund: number;
  cash_refund: number;
  net_cash_in_hand: number;
}

export interface BranchAnalyticsData {
  date: string;
  branch_performance: BranchPerformanceSummary[];
  cashier_collections: CashierCollectionRow[];
}

export interface CartItem {
  product: Product;
  quantity: number;
  delivered_quantity: number;
  unitPrice: number;
  // Cart price edit (this bill only): editedUnitPrice overrides the
  // line price; originalUnitPrice is the pre-edit price shown struck.
  editedUnitPrice?: number | null;
  originalUnitPrice?: number | null;
  priceTier: 'retail' | 'wholesale';
  discount: number;
  lineTotal: number;
}

export interface CustomerPayment {
  id: number;
  customer_id: number;
  sale_id?: number | null;
  amount: number;
  payment_method: string;
  payment_date: string;
  reference_no?: string;
  notes?: string;
  received_by?: number;
}

export interface CustomerLedgerAllocation {
  allocation_id: number;
  target_type: 'sale' | 'opening_receivable';
  sale_id?: number | null;
  invoice_number?: string | null;
  opening_receivable_id?: number | null;
  entry_type: 'ALLOCATION' | 'REVERSAL';
  amount: number;
}

export interface CustomerLedgerEntry {
  id: number;
  reference: string;
  date: string;
  original_date_unknown?: boolean;
  debit: number;
  credit: number;
  due_amount?: number | null;
  running_balance: number;
  payment_status?: string;
  payment_method?: string | null;
  notes?: string | null;
  type: 'INVOICE' | 'PAYMENT' | 'OPENING_RECEIVABLE';
  branch_id?: number | null;
  branch_name?: string | null;
  allocations?: CustomerLedgerAllocation[];
  // Stage 2E: payment reversal fields (PAYMENT entries only).
  payment_id?: number | null;
  reversal_reason?: string | null;
  reversed_at?: string | null;
  can_reverse?: boolean;
}

// GET /api/customers/{id}/invoices — all invoices of one customer
// (found by unique mobile number), newest first, branch-scoped for
// cashiers. Summary excludes VOID bills from money totals.
export interface CustomerInvoice {
  id: number;
  invoice_number: string;
  sale_date: string;
  grand_total: number;
  paid_amount: number;
  due_amount: number;
  payment_status: 'PAID' | 'PARTIAL' | 'DUE' | string;
  payment_method: string;
  delivery_status?: string | null;
  status: 'COMPLETED' | 'VOID' | string;
  branch_id?: number | null;
  branch_name?: string | null;
  cashier_name?: string | null;
  items_count: number;
}

export interface CustomerInvoicesSummary {
  branch_id: number | null;
  branch_scope: 'ALL_BRANCHES' | 'BRANCH';
  total_bills: number;
  void_bills: number;
  total_amount: number;
  total_paid_invoices: number;
  total_due: number;
  outstanding_balance: number;
  advance_amount: number;
  last_purchase_date?: string | null;
}

export interface CustomerInvoicesResponse {
  customer: {
    id: number;
    name: string;
    phone?: string | null;
    email?: string | null;
    address?: string | null;
    is_walk_in?: number;
    total_purchases: number;
    total_paid: number;
    outstanding_balance: number;
    advance_amount: number;
  };
  summary: CustomerInvoicesSummary;
  invoices: CustomerInvoice[];
  pagination: {
    limit: number;
    offset: number;
    filtered_count: number;
    has_more: boolean;
  };
}

export interface CustomerLedgerSummary {
  branch_id: number | null;
  branch_scope: 'ALL_BRANCHES' | 'BRANCH';
  outstanding_balance: number;
  stored_outstanding_balance: number;
  advance_amount: number;
  total_debit: number;
  total_credit: number;
  ledger_net: number;
  reconciliation_difference: number;
}

// ---- Stage D: supplier ledger, opening payables, purchase returns ----
export interface OpeningPayable {
  id: number;
  supplier_id: number;
  branch_id: number;
  branch_name?: string | null;
  amount: number;
  settled_amount: number;
  remaining_amount: number;
  status: string;
  original_debt_date?: string | null;
  fifo_ordering_date?: string | null;
  source_reference?: string | null;
  notes?: string | null;
  created_at?: string;
}

export interface SupplierLedgerAllocation {
  allocation_id: number;
  target_type: 'purchase' | 'opening_payable';
  purchase_id?: number | null;
  purchase_number?: string | null;
  opening_payable_id?: number | null;
  entry_type: string;
  amount: number;
}

export interface SupplierLedgerEntry {
  id: number;
  reference: string;
  date: string;
  original_date_unknown?: boolean;
  debit: number;
  credit: number;
  due_amount?: number | null;
  running_balance: number;
  payment_status?: string;
  payment_method?: string | null;
  notes?: string | null;
  type: 'OPENING_PAYABLE' | 'PURCHASE' | 'PAYMENT' | 'PURCHASE_RETURN';
  branch_id?: number | null;
  branch_name?: string | null;
  allocations?: SupplierLedgerAllocation[];
  payment_id?: number | null;
  reversal_reason?: string | null;
  reversed_at?: string | null;
  can_reverse?: boolean;
}

export interface SupplierLedgerSummary {
  branch_id: number | null;
  branch_scope: 'ALL_BRANCHES' | 'BRANCH';
  payable_balance: number;
  stored_payable_balance: number;
  advance_amount: number;
  total_credit: number;
  total_debit: number;
  ledger_net: number;
  reconciliation_difference: number;
}

export interface SupplierLedgerResponse {
  supplier: {
    id: number;
    name: string;
    company?: string | null;
    total_purchases: number;
    paid_amount: number;
    payable_balance: number;
  };
  ledger: SupplierLedgerEntry[];
  summary: SupplierLedgerSummary;
}

export interface OpeningPayableResult {
  opening_payable: OpeningPayable;
  new_balance: number;
  advance_applied: number;
  advance_remaining: number;
  allocations: SupplierLedgerAllocation[];
}

export interface SupplierPaymentResult {
  payment_id: number;
  supplier_id: number;
  branch_id?: number | null;
  shift_id?: number | null;
  purchase_id?: number | null;
  amount: number;
  payment_method: string;
  allocated_amount: number;
  advance_amount: number;
  new_balance: number;
  allocations: SupplierLedgerAllocation[];
  idempotent_replay?: boolean;
}

export interface SupplierPaymentReversalResult {
  payment_id: number;
  amount: number;
  status: string;
  allocated_reopened: number;
  advance_removed: number;
  new_balance: number;
}

export interface PurchaseItem {
  id: number;
  purchase_id?: number;
  product_id?: number;
  product_name?: string;
  sku?: string;
  unit?: string;
  quantity: number;
  unit_cost: number;
  line_total?: number;
  returned_quantity?: number;
}

export interface PurchaseReturnItem {
  id?: number;
  return_id?: number;
  purchase_item_id?: number;
  batch_id?: number | null;
  product_id?: number;
  product_name?: string;
  quantity?: number;
  returned_quantity?: number;
  unit_cost?: number;
  line_total?: number;
}

export interface PurchaseReturn {
  id: number;
  return_number: string;
  purchase_id: number;
  total_amount: number;
  credit_applied?: number;
  advance_amount?: number;
  reason?: string | null;
  created_at?: string;
  items?: PurchaseReturnItem[];
}

export interface Purchase {
  id: number;
  purchase_number: string;
  supplier_id?: number;
  supplier_company?: string | null;
  supplier_contact?: string | null;
  branch_id?: number | null;
  branch_name?: string | null;
  purchase_date: string;
  grand_total: number;
  paid_amount: number;
  due_amount: number;
  returned_amount?: number;
  payment_status?: string;
  notes?: string | null;
  items?: PurchaseItem[];
  returns?: PurchaseReturn[];
}

export interface ReturnableBatch {
  batch_id: number;
  batch_number: string;
  purchase_item_id?: number | null;
  product_id: number;
  original_quantity: number;
  remaining_quantity: number;
  unit_cost: number;
  retail_selling_price: number;
  wholesale_selling_price: number;
  received_date: string;
}

export interface ReturnableBatchItem {
  purchase_item_id: number;
  product_id: number;
  product_name?: string | null;
  sku?: string | null;
  unit?: string | null;
  purchased_quantity: number;
  already_returned: number;
  returnable_quantity: number;
  unit_cost: number;
  batches: ReturnableBatch[];
}

export interface ReturnableBatches {
  purchase_id: number;
  purchase_number: string;
  supplier_id: number;
  supplier_company?: string | null;
  supplier_contact?: string | null;
  branch_id: number;
  branch_name?: string | null;
  purchase_date: string;
  items: ReturnableBatchItem[];
}

export interface PurchaseReturnResult {
  return_id: number;
  return_number: string;
  purchase_id: number;
  total_amount: number;
  credit_applied: number;
  advance_amount: number;
  new_payable_balance: number;
  items: PurchaseReturnItem[];
}

export interface DrawerExpense {
  id: number;
  shift_id: number;
  branch_id: number;
  cashier_id: number;
  cashier_name: string;
  category: string;
  amount: number;
  note: string;
  paid_to?: string;
  created_at: string;
  recorded_by_name?: string;
}

export interface ShiftRunningMetrics {
  opening_balance: number;
  cash_sales: number;
  other_sales: number;
  total_revenue: number;
  cash_refunds: number;
  total_expenses: number;
  expected_closing_cash: number;
  sales_count: number;
  credit_issued?: number;
}

export interface CashDrawerShift {
  id: number;
  shift_code: string;
  branch_id: number;
  branch_name?: string;
  branch_code?: string;
  branch_address?: string;
  branch_phone?: string;
  cashier_id: number;
  cashier_name: string;
  cashier_full_name?: string;
  opened_at: string;
  closed_at?: string | null;
  status: 'OPEN' | 'CLOSED';
  opening_balance: number;
  cash_sales_amount: number;
  other_sales_amount: number;
  total_sales_amount: number;
  cash_refunds_amount: number;
  drawer_expenses_amount: number;
  // M-12: every expected-cash term, so the Z-report slip foots.
  customer_cash_payments_amount?: number;
  reversal_cash_out_amount?: number;
  supplier_cash_payments_amount?: number;
  supplier_reversal_cash_in_amount?: number;
  settlement_allocations_on_cash_sales_amount?: number;
  paint_card_cash_out_amount?: number;
  paint_card_claim_cash_in_amount?: number;
  paint_card_reversal_cash_out_amount?: number;
  hawala_cash_out_amount?: number;
  hawala_client_cash_in_amount?: number;
  hawala_reversal_cash_out_amount?: number;
  loading_fee_cash_out_amount?: number;
  general_udhaar_cash_out_amount?: number;
  general_udhaar_cash_in_amount?: number;
  expected_closing_cash: number;
  actual_closing_cash?: number | null;
  cash_difference?: number | null;
  opening_notes?: string | null;
  closing_notes?: string | null;
  created_at?: string;
  runningMetrics?: ShiftRunningMetrics;
  expenses?: DrawerExpense[];
  // R-13: foreign (another cashier's) shift is view-only;
  // capped expense lists say so instead of looking complete.
  is_own_shift?: boolean;
  read_only?: boolean;
  read_only_reason?: string | null;
  expenses_returned?: number;
  expenses_truncated?: boolean;
  sales_count?: number;
  credit_issued?: number;
}

