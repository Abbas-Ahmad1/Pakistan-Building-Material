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
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $data = $request->body();
        if (empty($data) || !is_array($data)) {
            Response::error('Settings data must be an object of key-value pairs.', 400);
            return;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            INSERT INTO settings (`key`, `value`)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_at = NOW()
        ");

        foreach ($data as $key => $val) {
            $strVal = is_bool($val) ? ($val ? 'true' : 'false') : (string)$val;
            $stmt->execute([$key, $strVal]);
        }

        Auth::logAudit($session['userId'], 'UPDATE_SETTINGS', 'Settings', null, "Updated store settings", $request->getClientIp());

        Response::success(null, 'Settings updated successfully');
    }
}
