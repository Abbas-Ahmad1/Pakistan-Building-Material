<?php
declare(strict_types=1);

/**
 * POS & ERP - Hardware Store Management System
 * Production PHP 8.2+ REST API Entry Point
 */

// Error handling & reporting
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Load .env file if present in backend directory
$envFile = __DIR__ . '/.env';
if (file_exists($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_contains($line, '=')) {
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if (getenv($k) === false) {
                putenv("{$k}={$v}");
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
    }
}

// Autoloader for App\ namespace
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    $baseDir = __DIR__ . '/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relativeClass = substr($class, $len);
    // Convert e.g. Core\Database to core/Database.php, Controllers\SalesController to controllers/SalesController.php
    $parts = explode('\\', $relativeClass);
    if (count($parts) >= 2) {
        $parts[0] = strtolower($parts[0]);
    }
    $file = $baseDir . implode('/', $parts) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Controllers\AuthController;
use App\Controllers\PasskeyController;
use App\Controllers\ProductsController;
use App\Controllers\SalesController;
use App\Controllers\CustomersController;
use App\Controllers\OpeningReceivablesController;
use App\Controllers\SuppliersController;
use App\Controllers\OpeningPayablesController;
use App\Controllers\OpeningBalancesController;
use App\Controllers\PurchasesController;
use App\Controllers\CashDrawerController;
use App\Controllers\BranchesController;
use App\Controllers\CategoriesController;
use App\Controllers\QuotationsController;
use App\Controllers\InventoryController;
use App\Controllers\ExpensesController;
use App\Controllers\PaintCardsController;
use App\Controllers\HawalaController;
use App\Controllers\HawalaFormController;
use App\Controllers\RiyalController;
use App\Controllers\LoadingFeesController;
use App\Controllers\GeneralUdhaarController;
use App\Controllers\ReportsController;
use App\Controllers\ZakatController;
use App\Controllers\AuditLogsController;
use App\Controllers\SettingsController;
use App\Controllers\UploadController;
use App\Controllers\UsersController;
use App\Controllers\DashboardController;
use App\Core\Auth;
use App\Core\Migrator;
use App\Core\Database;

$config = require __DIR__ . '/config/config.php';
$allowedOrigins = $config['cors']['allowed_origins'] ?? [];

$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
$isAllowedOrigin = false;

if ($requestOrigin !== '') {
    if (in_array($requestOrigin, $allowedOrigins, true)) {
        $isAllowedOrigin = true;
    } else {
        // Same-origin only: scheme, host and port must all match this
        // server. Arbitrary origins are never reflected, and no CORS
        // credentials header is sent (auth uses a Bearer token).
        $originParts = parse_url($requestOrigin);
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443');
        $serverScheme = $isHttps ? 'https' : 'http';
        $serverHostPort = strtolower($_SERVER['HTTP_HOST'] ?? '');
        $originHostPort = strtolower($originParts['host'] ?? '');
        if (isset($originParts['port'])) {
            $originHostPort .= ':' . $originParts['port'];
        }
        if (($originParts['scheme'] ?? '') === $serverScheme
            && $originHostPort !== '' && $originHostPort === $serverHostPort) {
            $isAllowedOrigin = true;
        }
    }
}

if ($isAllowedOrigin && $requestOrigin !== '') {
    header("Access-Control-Allow-Origin: {$requestOrigin}");
    header("Vary: Origin");
}

header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, Idempotency-Key");
header("Access-Control-Max-Age: 86400");

// Respond to OPTIONS preflight immediately
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if ($requestOrigin !== '' && !$isAllowedOrigin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Origin not permitted by CORS policy']);
        exit;
    }
    http_response_code(204);
    exit;
}

$request = new Request();
$router = new Router();

// ==========================================
// API ROUTE DEFINITIONS
// ==========================================

// Health Check
$router->get('/api/health', function (Request $req) {
    Auth::throttlePublic($req, 'health');
    Response::success(['status' => 'healthy']);
});

// Dashboard Metrics Route
$router->get('/api/dashboard/metrics', [DashboardController::class, 'metrics']);

// Authentication Routes
$router->get('/api/auth/setup-status', [AuthController::class, 'setupStatus']);
$router->post('/api/auth/setup', [AuthController::class, 'setup']);
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/auth/change-password', [AuthController::class, 'changePassword']);
$router->get('/api/auth/me', [AuthController::class, 'me']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);
$router->post('/api/auth/switch-branch', [AuthController::class, 'switchBranch']);
// Fingerprint / passkey login: ADMIN only (enforced in controller).
$router->post('/api/auth/passkey/register/options', [PasskeyController::class, 'registerOptions']);
$router->post('/api/auth/passkey/register/verify', [PasskeyController::class, 'registerVerify']);
$router->get('/api/auth/passkey/credentials', [PasskeyController::class, 'listCredentials']);
$router->delete('/api/auth/passkey/credentials/{id}', [PasskeyController::class, 'deleteCredential']);
$router->post('/api/auth/passkey/login/options', [PasskeyController::class, 'loginOptions']);
$router->post('/api/auth/passkey/login/verify', [PasskeyController::class, 'loginVerify']);

// Products Catalog Routes
$router->get('/api/products/search', [ProductsController::class, 'search']);
$router->get('/api/products', [ProductsController::class, 'index']);
$router->post('/api/products/bulk-price-update', [ProductsController::class, 'bulkPriceUpdate']);
$router->get('/api/products/{id}/price-history', [ProductsController::class, 'priceHistory']);
$router->get('/api/products/{id}/batches', [ProductsController::class, 'batches']);
$router->get('/api/products/{id}', [ProductsController::class, 'show']);
$router->post('/api/products', [ProductsController::class, 'store']);
$router->put('/api/products/{id}', [ProductsController::class, 'update']);
$router->delete('/api/products/{id}', [ProductsController::class, 'destroy']);

// POS & Sales Financial Transaction Routes
$router->get('/api/sales', [SalesController::class, 'index']);
$router->get('/api/sales/lookup/{code}', [SalesController::class, 'lookup']);
$router->get('/api/sales/{id}', [SalesController::class, 'show']);
$router->post('/api/sales', [SalesController::class, 'store']);
$router->post('/api/sales/quote-price', [SalesController::class, 'quotePrice']);
$router->get('/api/sales/{id}/void-preview', [SalesController::class, 'voidPreview']);
$router->post('/api/sales/{id}/void', [SalesController::class, 'voidSale']);
$router->post('/api/sales/{id}/returns', [SalesController::class, 'returns']);
$router->post('/api/sales/{id}/payments', [SalesController::class, 'payments']);
$router->post('/api/sales/{id}/pay', [SalesController::class, 'payments']); // alias used by POS invoice lookup
$router->post('/api/sales/{id}/delivery', [SalesController::class, 'delivery']);
$router->patch('/api/sales/{id}/loading-fee', [SalesController::class, 'updateLoadingFee']);

// Customers & Khata Ledger Routes
$router->get('/api/customers', [CustomersController::class, 'index']);
$router->get('/api/customers/{id}', [CustomersController::class, 'show']);
$router->post('/api/customers', [CustomersController::class, 'store']);
$router->put('/api/customers/{id}', [CustomersController::class, 'update']);
$router->delete('/api/customers/{id}', [CustomersController::class, 'destroy']);
$router->post('/api/customers/{id}/payments', [CustomersController::class, 'recordPayment']);
$router->post('/api/customers/{id}/payments/{paymentId}/reverse', [CustomersController::class, 'reversePayment']);
$router->get('/api/customers/{id}/ledger', [CustomersController::class, 'ledger']);
$router->get('/api/customers/{id}/invoices', [CustomersController::class, 'invoices']);
$router->get('/api/customers/{id}/opening-receivables', [OpeningReceivablesController::class, 'index']);
$router->post('/api/customers/{id}/opening-receivables', [OpeningReceivablesController::class, 'store']);
$router->post('/api/customers/{id}/opening-receivables/{receivableId}/void', [OpeningReceivablesController::class, 'void']);

// Suppliers & Inward Purchasing Routes
$router->get('/api/suppliers', [SuppliersController::class, 'index']);
$router->get('/api/suppliers/{id}', [SuppliersController::class, 'show']);
$router->post('/api/suppliers', [SuppliersController::class, 'store']);
$router->put('/api/suppliers/{id}', [SuppliersController::class, 'update']);
$router->delete('/api/suppliers/{id}', [SuppliersController::class, 'destroy']);
$router->post('/api/suppliers/{id}/payments', [SuppliersController::class, 'recordPayment']);
$router->post('/api/suppliers/{id}/payments/{paymentId}/reverse', [SuppliersController::class, 'reversePayment']);
$router->get('/api/suppliers/{id}/ledger', [SuppliersController::class, 'ledger']);
$router->get('/api/suppliers/{id}/opening-payables', [OpeningPayablesController::class, 'index']);
$router->post('/api/suppliers/{id}/opening-payables', [OpeningPayablesController::class, 'store']);
$router->post('/api/suppliers/{id}/opening-payables/{payableId}/void', [OpeningPayablesController::class, 'void']);

// Purchase Orders & Stock Inward Routes
$router->get('/api/purchases', [PurchasesController::class, 'index']);
$router->get('/api/purchases/{id}', [PurchasesController::class, 'show']);
$router->post('/api/purchases', [PurchasesController::class, 'store']);
$router->post('/api/purchases/{id}/payments', [PurchasesController::class, 'recordPayment']);
$router->get('/api/purchases/{id}/returnable-batches', [PurchasesController::class, 'returnableBatches']);
$router->post('/api/purchases/{id}/returns', [PurchasesController::class, 'createReturn']);

// Cash Drawer & Shift Management (Z-Report) Routes
$router->get('/api/cash-drawer/status', [CashDrawerController::class, 'status']);
$router->get('/api/cash-drawer/current', [CashDrawerController::class, 'status']); // alias used by POS
$router->get('/api/cash-drawer/shifts', [CashDrawerController::class, 'shifts']);
$router->get('/api/cash-drawer/shifts/{id}', [CashDrawerController::class, 'shiftDetail']);
$router->post('/api/cash-drawer/open', [CashDrawerController::class, 'open']);
$router->post('/api/cash-drawer/expense', [CashDrawerController::class, 'expense']);
$router->post('/api/cash-drawer/close', [CashDrawerController::class, 'close']);

// Multi-Branch Management Routes
$router->get('/api/branches/matrix/stock', [BranchesController::class, 'stockMatrix']);
$router->get('/api/branches/analytics/comparison', [BranchesController::class, 'analyticsComparison']);
$router->get('/api/branches/transfers/list', [BranchesController::class, 'transfersList']);
$router->get('/api/branches/transfers', [BranchesController::class, 'transfersList']);
$router->post('/api/branches/transfers', [BranchesController::class, 'transfer']);
$router->post('/api/branches/transfers/{id}/reverse', [BranchesController::class, 'reverseTransfer']);
$router->get('/api/branches', [BranchesController::class, 'index']);
$router->get('/api/branches/{id}', [BranchesController::class, 'show']);
$router->post('/api/branches', [BranchesController::class, 'store']);
$router->put('/api/branches/{id}', [BranchesController::class, 'update']);
$router->delete('/api/branches/{id}', [BranchesController::class, 'destroy']);

// Categories & Subcategories Routes
$router->get('/api/categories', [CategoriesController::class, 'index']);
$router->post('/api/categories', [CategoriesController::class, 'store']);
$router->put('/api/categories/{id}', [CategoriesController::class, 'update']);
$router->delete('/api/categories/{id}', [CategoriesController::class, 'destroy']);
$router->post('/api/categories/{id}/subcategories', [CategoriesController::class, 'storeSubcategory']);
$router->delete('/api/categories/subcategories/{id}', [CategoriesController::class, 'destroySubcategory']);

// Quotations & Estimates Routes
$router->get('/api/quotations', [QuotationsController::class, 'index']);
$router->get('/api/quotations/{id}', [QuotationsController::class, 'show']);
$router->post('/api/quotations', [QuotationsController::class, 'store']);
$router->put('/api/quotations/{id}', [QuotationsController::class, 'update']);
$router->put('/api/quotations/{id}/status', [QuotationsController::class, 'updateStatus']);
$router->post('/api/quotations/{id}/convert-to-sale', [QuotationsController::class, 'convertToSale']);
$router->delete('/api/quotations/{id}', [QuotationsController::class, 'destroy']);

// Inventory & Valuation Routes
$router->get('/api/inventory/summary', [InventoryController::class, 'summary']);
$router->get('/api/inventory/transactions', [InventoryController::class, 'transactions']);
$router->post('/api/inventory/adjust', [InventoryController::class, 'adjust']);

// Operating Expenses Routes
$router->get('/api/expenses/categories', [ExpensesController::class, 'categories']);
$router->get('/api/expenses', [ExpensesController::class, 'index']);
$router->post('/api/expenses', [ExpensesController::class, 'store']);
$router->delete('/api/expenses/{id}', [ExpensesController::class, 'destroy']);

// Paint Card Claims Routes (card payout = supplier receivable, not expense)
$router->get('/api/paint-cards', [PaintCardsController::class, 'index']);
$router->post('/api/paint-cards', [PaintCardsController::class, 'store']);
$router->post('/api/paint-cards/settlements', [PaintCardsController::class, 'storeSettlement']);
$router->post('/api/paint-cards/{id}/void', [PaintCardsController::class, 'voidReturn']);
$router->post('/api/paint-cards/settlements/{id}/reverse', [PaintCardsController::class, 'reverseSettlement']);

// Hawala Hundi Routes (receiver payout = client receivable, not expense)
$router->get('/api/hawala', [HawalaController::class, 'index']);
$router->post('/api/hawala/payments', [HawalaController::class, 'storePayment']);
$router->post('/api/hawala/funds', [HawalaController::class, 'storeFund']);
$router->post('/api/hawala/payments/{id}/void', [HawalaController::class, 'voidPayment']);
$router->post('/api/hawala/funds/{id}/reverse', [HawalaController::class, 'reverseFund']);
$router->post('/api/hawala/orders', [HawalaController::class, 'storeOrder']);
$router->post('/api/hawala/orders/{id}/void', [HawalaController::class, 'voidOrder']);
$router->post('/api/hawala/receivers/{id}/pay', [HawalaController::class, 'payReceiver']);
$router->post('/api/hawala/receivers/{id}/unpay', [HawalaController::class, 'unpayReceiver']);
// Hawala public form (migration 037): private link + PIN, ADMIN approve
$router->get('/api/hawala/form-links', [HawalaFormController::class, 'listLinks']);
$router->post('/api/hawala/form-links', [HawalaFormController::class, 'createLink']);
$router->post('/api/hawala/form-links/{id}/deactivate', [HawalaFormController::class, 'deactivateLink']);
$router->get('/api/hawala/requests', [HawalaFormController::class, 'listRequests']);
$router->post('/api/hawala/requests/{id}/approve', [HawalaFormController::class, 'approveRequest']);
$router->post('/api/hawala/requests/{id}/reject', [HawalaFormController::class, 'rejectRequest']);
// Optional proof picture (migration 047): ADMIN-only, no public URL
$router->get('/api/hawala/requests/{id}/proof', [HawalaFormController::class, 'requestProof']);
$router->get('/api/hawala/orders/{id}/proof', [HawalaFormController::class, 'orderProof']);
$router->get('/api/public/hawala-form/{token}', [HawalaFormController::class, 'publicInfo']);
$router->post('/api/public/hawala-form/{token}', [HawalaFormController::class, 'publicSubmit']);
// Riyal received/sold + profit (migration 043, ADMIN only, no drawer)
$router->get('/api/hawala/riyal', [RiyalController::class, 'index']);
$router->post('/api/hawala/riyal', [RiyalController::class, 'store']);
$router->post('/api/hawala/riyal/{id}/void', [RiyalController::class, 'void']);

// Loading / Unloading Routes (mazdoor fee = customer-paid amanat, not income)
$router->get('/api/loading-fees', [LoadingFeesController::class, 'index']);
$router->post('/api/loading-fees/payments', [LoadingFeesController::class, 'storePayment']);
$router->post('/api/loading-fees/payments/{id}/void', [LoadingFeesController::class, 'voidPayment']);

// General Udhaar Routes (general cash loans, ADMIN only, receivable not expense)
$router->get('/api/general-udhaar', [GeneralUdhaarController::class, 'index']);
$router->post('/api/general-udhaar/loans', [GeneralUdhaarController::class, 'storeLoan']);
$router->post('/api/general-udhaar/loans/{id}/repayments', [GeneralUdhaarController::class, 'storeRepayment']);
$router->post('/api/general-udhaar/loans/{id}/void', [GeneralUdhaarController::class, 'voidLoan']);
$router->post('/api/general-udhaar/repayments/{id}/void', [GeneralUdhaarController::class, 'voidRepayment']);

// Reports & Financial Analytics Routes
$router->get('/api/reports/profit-loss', [ReportsController::class, 'profitLoss']);
$router->get('/api/reports/bestsellers', [ReportsController::class, 'bestsellers']);
$router->get('/api/reports/summary', [ReportsController::class, 'summary']);
$router->get('/api/reports/daily', [ReportsController::class, 'daily']);
$router->get('/api/opening-balances', [OpeningBalancesController::class, 'index']);
$router->post('/api/opening-balances', [OpeningBalancesController::class, 'store']);
$router->get('/api/reports/dead-stock', [ReportsController::class, 'deadStock']);
$router->get('/api/reports/price-change-alerts', [ReportsController::class, 'priceChangeAlerts']);

// Islamic Zakat Assessment Routes
$router->get('/api/zakat/calculate', [ZakatController::class, 'calculate']);
$router->get('/api/zakat/records', [ZakatController::class, 'history']);
$router->get('/api/zakat/history', [ZakatController::class, 'history']);
$router->post('/api/zakat/save', [ZakatController::class, 'save']);
$router->delete('/api/zakat/records/{id}', [ZakatController::class, 'destroy']);

// Audit Trail & Logs
$router->get('/api/audit-logs', [AuditLogsController::class, 'index']);

// Store Settings Routes
$router->get('/api/settings', [SettingsController::class, 'index']);
$router->post('/api/settings', [SettingsController::class, 'update']);

// Image Upload Route
$router->post('/api/upload', [UploadController::class, 'upload']);

// User Management Routes
$router->get('/api/users', [UsersController::class, 'index']);
$router->post('/api/users', [UsersController::class, 'store']);
$router->put('/api/users/{id}', [UsersController::class, 'update']);
$router->delete('/api/users/{id}', [UsersController::class, 'destroy']);

// Database Schema Migration Routes (ADMIN Only)
$router->get('/api/system/migrations', function (Request $req) {
    $session = Auth::requireAuth($req);
    Auth::requireAdmin($session);

    $pdo = Database::getConnection();
    $migrator = new Migrator($pdo);
    Response::success($migrator->getStatus(), 'Migration status retrieved');
});

$router->post('/api/system/migrations/run', function (Request $req) {
    $session = Auth::requireAuth($req);
    Auth::requireAdmin($session);

    $pdo = Database::getConnection();
    $migrator = new Migrator($pdo);
    $results = $migrator->runPending();

    if (!empty($results['errors'])) {
        // B-08: raw migration errors can carry SQL/table detail;
        // log them server-side and answer generically. The
        // applied/warning lists stay so the operator sees how far
        // the run got without the error internals.
        error_log('Migration run errors: ' . json_encode($results['errors']));
        unset($results['errors']);
        Response::error('Migration run failed. Check the server error log for details, fix the cause, and run it again.', 500, $results);
        return;
    }

    Auth::logAudit(
        $session['userId'],
        'MIGRATION_RUN',
        'System',
        null,
        'Applied ' . count($results['applied']) . ' migrations: ' . implode(', ', $results['applied']),
        $req->getClientIp()
    );

    Response::success($results, 'Pending migrations executed successfully');
});

// Dispatch Request
try {
    $router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $request);
} catch (\Throwable $e) {
    error_log("Unhandled Application Exception: " . $e->getMessage() . "\n" . $e->getTraceAsString());
    Response::error('An unexpected server error occurred. Please try again.', 500);
}
