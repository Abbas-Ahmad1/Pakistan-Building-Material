<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class SettingsController
{
    /**
     * GET /api/settings
     *
     * No token at all (public storefront, audit item 15): return ONLY the
     * safe public identity fields below so the logged-out storefront can
     * show the real store name/address/email/phone/owner instead of the
     * frontend placeholder. Nothing else from the settings table (tax,
     * discount, thresholds, footer, negative-stock flag, ...) is exposed.
     * A token that is present but invalid/expired still gets 401 via
     * requireAuth(), mirroring the public products catalog, so staff
     * screens never silently fall back to the public payload.
     */
    public function index(Request $request, array $params = []): void
    {
        if (!$request->getBearerToken()) {
            Auth::throttlePublic($request, 'settings');
            $this->publicIndex();
            return;
        }

        $session = Auth::requireAuth($request);
        $pdo = Database::getConnection();

        $rows = $pdo->query("SELECT `key`, `value` FROM settings")->fetchAll(PDO::FETCH_ASSOC);
        if (($session['role'] ?? '') !== 'ADMIN') {
            $allowed = ['store_name','currency','invoice_prefix','tax_rate','default_discount','invoice_footer','address','phone','phone_primary','phone_secondary','allow_negative_stock'];
            $rows = array_values(array_filter($rows, fn($r) => in_array($r['key'], $allowed, true)));
        }

        $settings = [];
        foreach ($rows as $row) {
            $settings[$row['key']] = $row['value'];
        }

        Response::success($settings);
    }

    /**
     * Public storefront identity: fixed allowlist, missing keys return
     * empty strings so the frontend shape is stable. `whatsapp` mirrors
     * the primary phone (the store's WhatsApp number) for convenience.
     */
    private function publicIndex(): void
    {
        $allowed = [
            'store_name', 'owner_name', 'address',
            'phone', 'phone_primary', 'phone_secondary', 'email',
        ];

        $pdo = Database::getConnection();
        $placeholders = implode(',', array_fill(0, count($allowed), '?'));
        $stmt = $pdo->prepare(
            "SELECT `key`, `value` FROM settings WHERE `key` IN ({$placeholders})"
        );
        $stmt->execute($allowed);

        $settings = array_fill_keys($allowed, '');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[$row['key']] = $row['value'];
        }
        $settings['whatsapp'] = $settings['phone_primary'] !== ''
            ? $settings['phone_primary']
            : $settings['phone'];

        Response::success($settings);
    }

    /**
     * POST /api/settings (ADMIN only)
     *
     * Whitelist only (Batch 3): the seeded keys (seed.sql) plus
     * silver_rate_per_gram (Settings/Zakat screens save it, the zakat
     * backend reads it), tagline (Settings form) and store_logo
     * (declared in the frontend StoreSettings shape). The Settings
     * screen echoes back every loaded key, so every seeded key must
     * stay listed here. Unknown keys and non-scalar values are
     * rejected 422 and nothing is saved; numeric/boolean/enum/email
     * values are validated before any write.
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $data = $request->body();
        if (empty($data) || !is_array($data)) {
            Response::error('Settings data must be an object of key-value pairs.', 422);
            return;
        }

        // key => [type, max length or [min, max] for numeric]
        $allowed = [
            'store_name'               => ['string', 200],
            'owner_name'               => ['string', 200],
            'tagline'                  => ['string', 300],
            'store_logo'               => ['string', 1000],
            'address'                  => ['string', 1000],
            'phone'                    => ['string', 50],
            'phone_primary'            => ['string', 50],
            'phone_secondary'          => ['string', 50],
            'email'                    => ['email', 200],
            'currency'                 => ['string', 20],
            'invoice_prefix'           => ['string', 20],
            'invoice_footer'           => ['string', 1000],
            'tax_rate'                 => ['numeric', [0, 100]],
            'default_discount'         => ['numeric', [0, 100]],
            'low_stock_threshold'      => ['numeric', [0, null]],
            'zakat_rate'               => ['numeric', [0, 100]],
            'silver_rate_per_gram'     => ['numeric', [0, null]],
            'allow_negative_stock'     => ['bool', null],
            'inventory_costing_method' => ['enum', ['FIFO', 'WEIGHTED_AVERAGE', 'AVCO']],
        ];

        $clean = [];
        foreach ($data as $key => $val) {
            if (!is_string($key) || !isset($allowed[$key])) {
                Response::error("Unknown setting: {$key}. Settings were not saved.", 422);
                return;
            }
            if (!is_scalar($val)) {
                Response::error("Setting {$key} must be a single value. Settings were not saved.", 422);
                return;
            }
            [$type, $rule] = $allowed[$key];
            if ($type === 'bool') {
                if (is_bool($val)) {
                    $clean[$key] = $val ? 'true' : 'false';
                } elseif (in_array($val, [1, '1', 'true'], true)) {
                    $clean[$key] = 'true';
                } elseif (in_array($val, [0, '0', 'false'], true)) {
                    $clean[$key] = 'false';
                } else {
                    Response::error("Setting {$key} must be true or false. Settings were not saved.", 422);
                    return;
                }
            } elseif ($type === 'numeric') {
                // The Settings form sends '' for a rate never set;
                // keep that as unset (readers fall back) instead of
                // rejecting the whole save.
                if (is_string($val) && trim($val) === '') {
                    $clean[$key] = '';
                    continue;
                }
                if (is_bool($val) || !is_numeric($val)) {
                    Response::error("Setting {$key} must be a number. Settings were not saved.", 422);
                    return;
                }
                $num = (float)$val;
                [$min, $max] = $rule;
                if ($num < $min || ($max !== null && $num > $max)) {
                    Response::error(
                        "Setting {$key} must be between {$min} and " . ($max ?? 'no maximum') . '. Settings were not saved.',
                        422
                    );
                    return;
                }
                $clean[$key] = trim((string)$val);
            } elseif ($type === 'enum') {
                $enumVal = strtoupper(trim((string)$val));
                if (!in_array($enumVal, $rule, true)) {
                    Response::error(
                        "Setting {$key} must be one of: " . implode(', ', $rule) . '. Settings were not saved.',
                        422
                    );
                    return;
                }
                $clean[$key] = $enumVal;
            } else {
                if (is_bool($val)) {
                    Response::error("Setting {$key} must be text. Settings were not saved.", 422);
                    return;
                }
                $strVal = trim((string)$val);
                if (strlen($strVal) > $rule) {
                    Response::error("Setting {$key} is too long (max {$rule} characters). Settings were not saved.", 422);
                    return;
                }
                if ($key === 'invoice_prefix' && $strVal !== ''
                    && !preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,19}$/', $strVal)) {
                    Response::error(
                        'Setting invoice_prefix may contain only letters, numbers and dashes (max 20 characters), e.g. INV-. Settings were not saved.',
                        422
                    );
                    return;
                }
                if ($type === 'email' && $strVal !== '' && !filter_var($strVal, FILTER_VALIDATE_EMAIL)) {
                    Response::error('Setting email must be a valid email address. Settings were not saved.', 422);
                    return;
                }
                $clean[$key] = $strVal;
            }
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO settings (`key`, `value`)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_at = NOW()
            ");
            foreach ($clean as $key => $strVal) {
                $stmt->execute([$key, $strVal]);
            }
            Auth::logAudit($session['userId'], 'UPDATE_SETTINGS', 'Settings', null, "Updated store settings", $request->getClientIp());
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to update settings: ' . $e->getMessage());
            Response::error('Unable to update settings. Please try again.', 500);
            return;
        }

        Response::success(null, 'Settings updated successfully');
    }
}
