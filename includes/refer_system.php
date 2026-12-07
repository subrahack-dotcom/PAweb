<?php
/**
 * SG PANEL — Refer & Earn System helpers.
 *
 * Both normal users and resellers use the SAME referral system:
 *   - Each user has a unique referral_code (already exists in `users`).
 *   - When a referred user (referred_by = referrer) buys a key,
 *     the referrer earns 5% lifetime commission, auto-added to wallet.
 *   - Commission rows are stored in `referral_commissions`.
 *
 * This file is safe to include multiple times.
 */

if (!defined('REFER_SYSTEM_HELPERS_LOADED')) {
    define('REFER_SYSTEM_HELPERS_LOADED', true);

    /** Commission percentage applied to every referred purchase. */
    if (!defined('REFERRAL_COMMISSION_PERCENT')) {
        define('REFERRAL_COMMISSION_PERCENT', 5.00);
    }

    /**
     * Make sure the referral_commissions table exists.
     * Also ensures the mods/mod_plans status enums are extended
     * (idempotent — uses IF NOT EXISTS / ALTER only if needed).
     */
    function ensureReferSystemTables(): void
    {
        try {
            $pdo = getDBConnection();

            // referral_commissions table
            $pdo->exec("CREATE TABLE IF NOT EXISTS `referral_commissions` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `referrer_id` int(11) NOT NULL,
                `referred_user_id` int(11) NOT NULL,
                `order_amount` decimal(10,2) NOT NULL,
                `commission_rate` decimal(5,2) NOT NULL DEFAULT 5.00,
                `commission_amount` decimal(10,2) NOT NULL,
                `source` enum('wallet','reseller_api') NOT NULL DEFAULT 'wallet',
                `plan_id` int(11) DEFAULT NULL,
                `note` varchar(255) DEFAULT NULL,
                `created_at` timestamp NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_referrer` (`referrer_id`),
                KEY `idx_referred` (`referred_user_id`),
                KEY `idx_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            // Extend mods.status enum (add 'under_maintenance') if not present.
            try {
                $col = $pdo->query("SHOW COLUMNS FROM `mods` LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
                if ($col && stripos($col['Type'], 'under_maintenance') === false) {
                    $pdo->exec("ALTER TABLE `mods`
                        MODIFY COLUMN `status`
                        enum('active','inactive','under_maintenance') DEFAULT 'active'");
                }
            } catch (Exception $e) { /* ignore — enum already correct */ }

            // Extend mod_plans.status enum (add 'stock_out') if not present.
            try {
                $col = $pdo->query("SHOW COLUMNS FROM `mod_plans` LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
                if ($col && stripos($col['Type'], 'stock_out') === false) {
                    $pdo->exec("ALTER TABLE `mod_plans`
                        MODIFY COLUMN `status`
                        enum('active','inactive','stock_out') DEFAULT 'active'");
                }
            } catch (Exception $e) { /* ignore — enum already correct */ }
        } catch (Exception $e) {
            // Non-fatal: log and continue. Pages degrade gracefully.
            error_log('[refer_system] ensureReferSystemTables failed: ' . $e->getMessage());
        }
    }

    /**
     * Get a user's referral_code, auto-generating one if missing.
     */
    function ensureUserReferralCode(int $userId): ?string
    {
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare("SELECT referral_code FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $code = $stmt->fetchColumn();

            if ($code) {
                return $code;
            }

            // Generate a unique 8-char code
            do {
                $newCode = strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 8));
                $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE referral_code = ?");
                $check->execute([$newCode]);
            } while ($check->fetchColumn() > 0);

            $upd = $pdo->prepare("UPDATE users SET referral_code = ? WHERE id = ? AND (referral_code IS NULL OR referral_code = '')");
            $upd->execute([$newCode, $userId]);
            return $newCode;
        } catch (Exception $e) {
            error_log('[refer_system] ensureUserReferralCode failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Build the full shareable referral link for a user.
     * Uses the current site base URL + ?ref=CODE
     */
    function getUserReferralLink(int $userId): string
    {
        $code = ensureUserReferralCode($userId);
        if (!$code) {
            return '';
        }
        // Detect site base URL (works behind proxies / https)
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strpos($_SERVER['HTTP_X_FORWARDED_PROTO'], 'https') === 0)
            ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir  = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
        $base = $scheme . '://' . $host . ($dir === '' ? '' : $dir);
        return $base . '/register.php?ref=' . $code;
    }

    /**
     * Award 5% lifetime commission to the referrer of $buyerId on a purchase of $orderAmount.
     *
     * - Looks up the buyer's referred_by (referrer's referral_code stored in buyer's row).
     * - Resolves referrer id from that code.
     * - Computes 5% commission, credits it to referrer's wallet,
     *   logs a transactions row AND a referral_commissions row.
     * - Safe to call inside an existing transaction or standalone.
     *
     * @param int    $buyerId      User who made the purchase.
     * @param float  $orderAmount  The price paid for the key.
     * @param string $source       'wallet' (keys.php) or 'reseller_api'.
     * @param int|null $planId     Plan that was purchased.
     * @param string|null $note    Optional note.
     * @return float The commission amount credited (0.00 if none).
     */
    function addReferralCommission(int $buyerId, float $orderAmount, string $source = 'wallet', ?int $planId = null, ?string $note = null): float
    {
        if ($orderAmount <= 0 || $buyerId <= 0) {
            return 0.00;
        }

        try {
            $pdo = getDBConnection();

            // 1) Find buyer's referrer code (stored in buyer's referred_by column).
            $stmt = $pdo->prepare("SELECT referred_by FROM users WHERE id = ?");
            $stmt->execute([$buyerId]);
            $referrerCode = $stmt->fetchColumn();

            if (!$referrerCode) {
                return 0.00; // buyer was not referred by anyone
            }

            // 2) Resolve referrer id from the code.
            $stmt = $pdo->prepare("SELECT id FROM users WHERE referral_code = ?");
            $stmt->execute([$referrerCode]);
            $referrerId = (int)$stmt->fetchColumn();

            if ($referrerId <= 0 || $referrerId === $buyerId) {
                return 0.00; // no self-referral
            }

            // 3) Compute commission (rounded to 2 decimals).
            $rate = (float)REFERRAL_COMMISSION_PERCENT;
            $commission = round(($orderAmount * $rate) / 100.00, 2);
            if ($commission <= 0) {
                return 0.00;
            }

            // 4) Credit wallet + log everything. Use a nested transaction only if
            //    no transaction is currently active (so we don't break an outer one).
            $startedHere = false;
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedHere = true;
            }

            try {
                // credit referrer wallet
                $upd = $pdo->prepare("UPDATE users SET balance = balance + ? WHERE id = ?");
                $upd->execute([$commission, $referrerId]);

                // transactions record (so it shows in wallet history)
                $refLabel = 'Referral Commission (5%)';
                $stmt = $pdo->prepare("INSERT INTO transactions (user_id, amount, type, reference, status, plan_id) VALUES (?, ?, 'balance_add', ?, 'completed', ?)");
                $stmt->execute([
                    $referrerId,
                    $commission,
                    $refLabel,
                    $planId,
                ]);

                // commission history row
                $stmt = $pdo->prepare("INSERT INTO referral_commissions (referrer_id, referred_user_id, order_amount, commission_rate, commission_amount, source, plan_id, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([
                    $referrerId,
                    $buyerId,
                    $orderAmount,
                    $rate,
                    $commission,
                    $source,
                    $planId,
                    $note,
                ]);

                if ($startedHere) {
                    $pdo->commit();
                }
                return $commission;
            } catch (Exception $inner) {
                if ($startedHere && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[refer_system] addReferralCommission inner failed: ' . $inner->getMessage());
                return 0.00;
            }
        } catch (Exception $e) {
            error_log('[refer_system] addReferralCommission failed: ' . $e->getMessage());
            return 0.00;
        }
    }

    /**
     * Total lifetime referral earnings for a user (sum of all commission_amount).
     */
    function getTotalReferralEarnings(int $userId): float
    {
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(commission_amount),0) FROM referral_commissions WHERE referrer_id = ?");
            $stmt->execute([$userId]);
            return (float)$stmt->fetchColumn();
        } catch (Exception $e) {
            return 0.00;
        }
    }

    /**
     * Total number of referred users who actually generated commission.
     */
    function getReferralStats(int $userId): array
    {
        $defaults = ['total_earnings' => 0.00, 'total_commissions' => 0, 'referred_buyers' => 0];
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(commission_amount),0) AS earnings, COUNT(DISTINCT referred_user_id) AS buyers FROM referral_commissions WHERE referrer_id = ?");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return $defaults;
            }
            return [
                'total_earnings'    => (float)$row['earnings'],
                'total_commissions' => (int)$row['cnt'],
                'referred_buyers'   => (int)$row['buyers'],
            ];
        } catch (Exception $e) {
            return $defaults;
        }
    }

    /**
     * Get commission history rows for a user (most recent first).
     */
    function getReferralCommissions(int $userId, int $limit = 200): array
    {
        try {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare("SELECT rc.*, u.username AS referred_username
                FROM referral_commissions rc
                LEFT JOIN users u ON rc.referred_user_id = u.id
                WHERE rc.referrer_id = ?
                ORDER BY rc.created_at DESC
                LIMIT " . max(1, (int)$limit));
            $stmt->execute([$userId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return [];
        }
    }
}
