<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Sequential document numbers: <PREFIX>-YYYYMMDD-XXXX.
 *
 * Sale invoices honour the `invoice_prefix` setting (seeded 'INV-',
 * minor re-audit group B): the sanitized prefix replaces INV, so the
 * seeded value reproduces INV-YYYYMMDD-XXXX exactly and existing
 * numbers are unaffected. Purchase (PO) and quotation (QT) numbers
 * keep their fixed tags — the setting names invoices only.
 *
 * Race safety (Batch 2, audit item 28): the old code did
 * "SELECT ... ORDER BY id DESC LIMIT 1 FOR UPDATE", which locks
 * nothing when no row exists yet today — two concurrent first bills
 * both computed sequence 0001 and one died on the UNIQUE index (or
 * got an ugly random suffix). Allocation now serializes on a MySQL
 * named lock (GET_LOCK) per document type + date, so it works even
 * for the very first document of the day and needs no migration.
 *
 * The named lock is intentionally NOT released here: it must be
 * held until the caller's transaction commits, otherwise a second
 * request could allocate the same number while the first insert is
 * still uncommitted. MySQL releases named locks when the connection
 * closes, and this app opens one non-persistent PDO connection per
 * request (see config/database.php — no ATTR_PERSISTENT), so the
 * lock is freed at request end, after commit/rollback. GET_LOCK is
 * re-entrant within a session, so generating two numbers in one
 * request is safe. If persistent connections are ever enabled, this
 * must be revisited (release explicitly after commit instead).
 *
 * Callers must insert the document in the same request (all current
 * callers do, inside a transaction).
 *
 * BIZ-23 sequence gaps: allocation is MAX(sequence)+1 under the named
 * lock, so a rolled-back transaction leaves NO gap (the next caller
 * recomputes the same MAX) and a committed number is never reused.
 * Gaps can therefore only come from a document row being deleted
 * afterwards (e.g. a deleted quotation), a mid-day invoice-prefix
 * change (new prefix, own sequence), or manual database edits.
 * That is expected and must NOT be "fixed" by renumbering: invoice,
 * purchase and quotation numbers are UNIQUE in the schema
 * (database.sql; migration 035 adds the unique index to any older
 * database missing it, skipping only if duplicates already exist),
 * and a number once printed on a bill stays that bill's number
 * forever, gap or no gap.
 */
class InvoiceHelper
{
    public static function generateInvoiceNumber(PDO $pdo): string
    {
        return self::generate(
            $pdo, 'sales', 'invoice_number', self::invoicePrefix($pdo)
        );
    }

    /**
     * Sanitized invoice_prefix setting: alphanumeric + dash, max 20
     * chars, no leading/trailing/double dashes. Anything empty or
     * unusable falls back to INV. Changing the prefix mid-day starts
     * that prefix's sequence at 0001; numbers stay unique and the
     * per-day named lock still serializes allocation.
     */
    public static function invoicePrefix(PDO $pdo): string
    {
        $raw = '';
        try {
            $stmt = $pdo->prepare(
                "SELECT `value` FROM settings WHERE `key` = 'invoice_prefix' LIMIT 1"
            );
            $stmt->execute();
            $raw = (string)($stmt->fetchColumn() ?: '');
        } catch (\Throwable $e) {
            $raw = ''; // pre-settings database: default prefix
        }
        return self::sanitizePrefix($raw);
    }

    public static function sanitizePrefix(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9-]/', '', trim($raw)) ?? '';
        $clean = preg_replace('/-{2,}/', '-', $clean) ?? '';
        $clean = trim(substr($clean, 0, 20), '-');
        return $clean === '' ? 'INV' : $clean;
    }

    public static function generatePurchaseNumber(PDO $pdo): string
    {
        return self::generate($pdo, 'purchases', 'purchase_number', 'PO');
    }

    public static function generateQuotationNumber(PDO $pdo): string
    {
        return self::generate($pdo, 'quotations', 'quotation_number', 'QT');
    }

    private static function generate(PDO $pdo, string $table, string $column, string $tag): string
    {
        $today = date('Ymd');
        $prefix = $tag . '-' . $today . '-';

        // Serialize allocation for this document type/day. Held until
        // the connection closes (request end) — see class docblock.
        $lockName = 'doc_number_' . strtolower($tag) . '_' . $today;
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lockStmt->execute([$lockName]);
        if ((int)$lockStmt->fetchColumn() !== 1) {
            throw new \RuntimeException(
                'Document number allocation is busy, please try again.'
            );
        }

        // Highest sequence already used today. CAST stops at the '-'
        // of legacy random-suffix rows (INV-YYYYMMDD-0005-ab12 -> 5)
        // and sequences past 9999 keep counting correctly.
        // $table/$column are fixed internal identifiers, never input.
        $seqStmt = $pdo->prepare(
            "SELECT COALESCE(MAX(CAST(SUBSTRING({$column}, ?) AS UNSIGNED)), 0)
             FROM {$table} WHERE {$column} LIKE ? ESCAPE '\\\\'"
        );
        $seqStmt->execute([
            strlen($prefix) + 1,
            SearchHelper::escapeTerm($prefix) . '%',
        ]);
        $nextSeq = (int)$seqStmt->fetchColumn() + 1;

        // Defensive: under the lock this cannot collide with a
        // committed row, but skip forward if it somehow does instead
        // of inventing a random suffix.
        $check = $pdo->prepare("SELECT id FROM {$table} WHERE {$column} = ?");
        do {
            $candidate = sprintf('%s%04d', $prefix, $nextSeq);
            $check->execute([$candidate]);
            $nextSeq++;
        } while ($check->fetch());

        return $candidate;
    }
}
