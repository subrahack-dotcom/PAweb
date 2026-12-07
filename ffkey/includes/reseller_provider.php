<?php
/**
 * MultiPanelX - Reseller PROVIDER System
 * ============================================================
 * Yeh file aapki website ko ek Reseller PROVIDER banata hai.
 *
 * Matlab: Jaise aap keysmaster.shop se connect karte hain (client),
 * waise hi dusra koi user aapki website se connect kar payega.
 *
 * Har reseller user ka apna API Key hota hai (per-user unique).
 * Master Key sab resellers ka SAME hota hai (admin set karta hai).
 *
 * Endpoint format bilkul keysmaster jaisa:
 *   POST {site}/reseller_api.php
 *   Fields: api_key, action, product_id, duration, android_id
 *   Header: x-master-key: <MASTER_KEY>
 * ============================================================
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/reseller.php';

/**
 * Reseller Provider configuration ko load karta hai (config/reseller_provider.json).
 * Defaults ke saath merge karta hai taaki missing keys pe crash na ho.
 */
function getResellerProviderConfig() {
    $defaults = [
        'master_key'      => 'a7f3e8b2c9d1f4a6b8c2d5e9f1a3b6c8', // sab resellers ka same
        'auto_threshold'  => '500',    // 500rs spend pe auto-reseller
        'discount_pct'    => '10',     // default reseller discount % (admin change kar sakta hai)
        'endpoint_path'   => 'reseller_api.php',
        'enabled'         => '1',
    ];
    $file = __DIR__ . '/../config/reseller_provider.json';
    if (file_exists($file)) {
        $data = json_decode(file_get_contents($file), true);
        if (is_array($data)) {
            $defaults = array_merge($defaults, $data);
        }
    }
    return $defaults;
}

/**
 * Reseller Provider config save karta hai.
 */
function saveResellerProviderConfig(array $cfg) {
    $dir = __DIR__ . '/../config';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $data = [
        'master_key'     => trim($cfg['master_key'] ?? ''),
        'auto_threshold' => trim($cfg['auto_threshold'] ?? '500'),
        'discount_pct'   => trim($cfg['discount_pct'] ?? '10'),
        'endpoint_path'  => trim($cfg['endpoint_path'] ?? 'reseller_api.php'),
        'enabled'        => isset($cfg['enabled']) ? '1' : '0',
    ];
    return (bool)file_put_contents($dir . '/reseller_provider.json', json_encode($data, JSON_PRETTY_PRINT));
}

/**
 * Reseller-provider related columns ko users table me add karta hai.
 * Safe hai - repeatedly call kar sakte ho. Older databases ko auto-migrate karta hai.
 *
 * Columns:
 *   is_reseller          TINYINT(1)    - 1 = reseller, 0 = normal user
 *   total_spent          DECIMAL(12,2) - total paisa spend (deposits + purchases)
 *   reseller_api_key     VARCHAR(64)   - reseller ka unique API key (per user)
 *   reseller_api_enabled TINYINT(1)    - 1 = API access on, 0 = off
 *   became_reseller_at   DATETIME      - kab reseller bana
 *
 * mod_plans table:
 *   reseller_price       DECIMAL(10,2) - reseller ke liye alag price (NULL = auto-discount)
 */
function ensureResellerProviderColumns() {
    static $ensured = false;
    if ($ensured) return;
    try {
        $pdo = getDBConnection();

        // users.is_reseller
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'is_reseller'");
        if ($stmt->fetch() === false) {
            $pdo->exec("ALTER TABLE users ADD COLUMN is_reseller TINYINT(1) NOT NULL DEFAULT 0 AFTER role");
        }

        // users.total_spent
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'total_spent'");
        if ($stmt->fetch() === false) {
            $pdo->exec("ALTER TABLE users ADD COLUMN total_spent DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER is_reseller");
        }

        // users.reseller_api_key
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'reseller_api_key'");
        if ($stmt->fetch() === false) {
            $pdo->exec("ALTER TABLE users ADD COLUMN reseller_api_key VARCHAR(64) DEFAULT NULL AFTER total_spent");
        }

        // users.reseller_api_enabled
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'reseller_api_enabled'");
        if ($stmt->fetch() === false) {
            $pdo->exec("ALTER TABLE users ADD COLUMN reseller_api_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER reseller_api_key");
        }

        // users.became_reseller_at
        $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'became_reseller_at'");
        if ($stmt->fetch() === false) {
            $pdo->exec("ALTER TABLE users ADD COLUMN became_reseller_at DATETIME DEFAULT NULL AFTER reseller_api_enabled");
        }

        // mod_plans.reseller_price
        $stmt = $pdo->query("SHOW COLUMNS FROM mod_plans LIKE 'reseller_price'");
        if ($stmt->fetch() === false) {
            $pdo->exec("ALTER TABLE mod_plans ADD COLUMN reseller_price DECIMAL(10,2) DEFAULT NULL AFTER price");
        }

        // Unique index on reseller_api_key (NULL values allowed multiple)
        try {
            $pdo->exec("ALTER TABLE users ADD UNIQUE KEY uniq_reseller_api_key (reseller_api_key)");
        } catch (Exception $e) { /* index already exists */ }

        $ensured = true;
    } catch (Exception $e) {
        // silently ignore - callers handle DB errors
    }
}

/**
 * Check karta hai ki user reseller hai ya nahi.
 */
function isUserReseller($userId) {
    ensureResellerProviderColumns();
    $userId = (int)$userId;
    if ($userId <= 0) return false;
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("SELECT is_reseller FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn() === 1;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * User ka total spent amount calculate karta hai (deposits + purchases).
 * total_spent column ko update bhi karta hai taaki fast lookup ho.
 *
 * Total spend = (sari positive balance_add transactions) + (sari purchase transactions ka absolute amount)
 * Kyunki deposits (balance_add) aur purchases dono count hote hain spend me.
 */
function getUserTotalSpent($userId) {
    ensureResellerProviderColumns();
    $userId = (int)$userId;
    try {
        $pdo = getDBConnection();
        // deposits (balance_add, amount > 0) + purchases (purchase, amount < 0 => abs)
        $stmt = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN type='balance_add' AND amount > 0 THEN amount ELSE 0 END), 0) +
            COALESCE(SUM(CASE WHEN type='purchase' AND amount < 0 THEN ABS(amount) ELSE 0 END), 0)
            AS total FROM transactions
            WHERE user_id = ? AND status IN ('completed','approved')");
        $stmt->execute([$userId]);
        return (float)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0.0;
    }
}

/**
 * total_spent column ko DB me sync karta hai (fresh recalculation).
 */
function syncUserTotalSpent($userId) {
    ensureResellerProviderColumns();
    $userId = (int)$userId;
    try {
        $total = getUserTotalSpent($userId);
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("UPDATE users SET total_spent = ? WHERE id = ?");
        $stmt->execute([$total, $userId]);
        return $total;
    } catch (Exception $e) {
        return 0.0;
    }
}

/**
 * Auto-promote karta hai user ko reseller me agar total_spent >= threshold.
 * Returns true agar promote kiya (ya already reseller tha), false agar abhi threshold nahi pahuncha.
 */
function checkAndPromoteReseller($userId) {
    ensureResellerProviderColumns();
    $userId = (int)$userId;
    if ($userId <= 0) return false;

    $cfg = getResellerProviderConfig();
    $threshold = (float)($cfg['auto_threshold'] ?? 500);

    try {
        $pdo = getDBConnection();

        // Pehle total_spent sync karo
        $total = syncUserTotalSpent($userId);

        // Check current reseller status
        $stmt = $pdo->prepare("SELECT is_reseller, reseller_api_key FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) return false;

        // Agar already reseller hai to API key ensure karo aur true return karo
        if ((int)$user['is_reseller'] === 1) {
            if (empty($user['reseller_api_key'])) {
                generateResellerApiKey($userId);
            }
            return true;
        }

        // Agar threshold pahunch gaya to promote karo
        if ($total >= $threshold) {
            $apiKey = generateResellerApiKey($userId);
            $stmt = $pdo->prepare("UPDATE users SET is_reseller = 1, became_reseller_at = NOW(), reseller_api_enabled = 1 WHERE id = ?");
            $stmt->execute([$userId]);
            return true;
        }

        return false;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Unique 32-char hex API key generate karta hai user ke liye.
 * Agar already hai to regenerate (overwrite) karta hai.
 * Returns the new key string.
 */
function generateResellerApiKey($userId) {
    ensureResellerProviderColumns();
    $userId = (int)$userId;
    $pdo = getDBConnection();

    // Unique key generate karo (check uniqueness)
    do {
        $key = bin2hex(random_bytes(16)); // 32 hex chars
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE reseller_api_key = ? AND id != ?");
        $stmt->execute([$key, $userId]);
    } while ($stmt->fetchColumn() > 0);

    $stmt = $pdo->prepare("UPDATE users SET reseller_api_key = ? WHERE id = ?");
    $stmt->execute([$key, $userId]);
    return $key;
}

/**
 * Admin manually kisi user ko reseller banata hai (ya remove karta hai).
 * $make = true -> reseller banao, false -> remove karo
 */
function setResellerStatus($userId, $make = true) {
    ensureResellerProviderColumns();
    $userId = (int)$userId;
    if ($userId <= 0) return false;
    try {
        $pdo = getDBConnection();
        if ($make) {
            // API key generate karo agar nahi hai
            $stmt = $pdo->prepare("SELECT reseller_api_key FROM users WHERE id = ? AND role='user'");
            $stmt->execute([$userId]);
            $existing = $stmt->fetchColumn();
            if (empty($existing)) {
                generateResellerApiKey($userId);
            }
            $stmt = $pdo->prepare("UPDATE users SET is_reseller = 1, became_reseller_at = NOW(), reseller_api_enabled = 1 WHERE id = ? AND role='user'");
            $stmt->execute([$userId]);
        } else {
            $stmt = $pdo->prepare("UPDATE users SET is_reseller = 0, became_reseller_at = NULL WHERE id = ? AND role='user'");
            $stmt->execute([$userId]);
        }
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Reseller API key enable/disable karta hai.
 */
function setResellerApiEnabled($userId, $enabled = true) {
    ensureResellerProviderColumns();
    $userId = (int)$userId;
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("UPDATE users SET reseller_api_enabled = ? WHERE id = ? AND is_reseller = 1");
        $stmt->execute([$enabled ? 1 : 0, $userId]);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Plan ka effective price return karta hai - reseller ke liye reseller_price,
 * agar reseller_price NULL hai to discount % se auto-calculate, normal user ke liye price.
 */
function getEffectivePrice($plan, $isReseller = false) {
    $normalPrice = (float)($plan['price'] ?? 0);

    if (!$isReseller) {
        return $normalPrice;
    }

    // Agar reseller_price set hai (not NULL), use that
    if (isset($plan['reseller_price']) && $plan['reseller_price'] !== null && $plan['reseller_price'] !== '') {
        return (float)$plan['reseller_price'];
    }

    // Warni discount % se auto-calculate
    $cfg = getResellerProviderConfig();
    $discount = (float)($cfg['discount_pct'] ?? 0);
    if ($discount > 0) {
        return round($normalPrice * (1 - $discount / 100), 2);
    }
    return $normalPrice;
}

/**
 * API key se reseller user ko dhundhta hai aur validate karta hai.
 * Returns user array or null.
 */
function findResellerByApiKey($apiKey) {
    ensureResellerProviderColumns();
    if (empty($apiKey)) return null;
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("SELECT * FROM users WHERE reseller_api_key = ? AND is_reseller = 1 AND reseller_api_enabled = 1 AND role = 'user' LIMIT 1");
        $stmt->execute([$apiKey]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        return $user ?: null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Reseller endpoint URL return karta hai (current site ka).
 */
function getResellerEndpointUrl() {
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
    return $protocol . '://' . $host . $scriptDir . '/reseller_api.php';
}

/**
 * Top N resellers automatically calculate karta hai.
 * Ranking keys sold (license_keys sold_to) aur revenue (purchase transactions)
 * ke combination se hoti hai. Admin dashboard / user dashboard dono pe show hota hai.
 *
 * Returns array of [
 *   'rank'=>, 'username'=>, 'role'=>'RESELLER', 'keys'=>, 'buy'=>amount, 'user_id'=>, 'is_managed'=>false
 * ]
 */
function getTopResellers($limit = 5) {
    ensureResellerProviderColumns();
    $limit = max(1, (int)$limit);
    $rows = [];
    try {
        $pdo = getDBConnection();
        // Har reseller ke liye: total keys sold + total purchase spend (revenue)
        // is_reseller=1 users hi consider karte hain.
        $sql = "SELECT u.id, u.username,
                    COALESCE(k.keys_sold, 0) AS keys_sold,
                    COALESCE(t.total_buy, 0)  AS total_buy
                FROM users u
                LEFT JOIN (
                    SELECT sold_to, COUNT(*) AS keys_sold
                    FROM license_keys
                    WHERE status = 'sold' AND sold_to IS NOT NULL
                    GROUP BY sold_to
                ) k ON k.sold_to = u.id
                LEFT JOIN (
                    SELECT user_id, SUM(ABS(amount)) AS total_buy
                    FROM transactions
                    WHERE type = 'purchase' AND status IN ('completed','approved')
                    GROUP BY user_id
                ) t ON t.user_id = u.id
                WHERE u.is_reseller = 1 AND u.role = 'user'
                ORDER BY keys_sold DESC, total_buy DESC, u.username ASC
                LIMIT $limit";
        $stmt = $pdo->query($sql);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rank = 1;
        foreach ($data as $r) {
            $rows[] = [
                'rank'       => $rank++,
                'username'   => $r['username'],
                'role'       => 'RESELLER',
                'keys'       => (int)$r['keys_sold'],
                'buy'        => (float)$r['total_buy'],
                'user_id'    => (int)$r['id'],
                'is_managed' => false,
            ];
        }
    } catch (Exception $e) {
        // fail silently
    }
    return $rows;
}

/**
 * Admin ke manually set kiye hue "Top Resellers" ko load karta hai.
 * config/top_resellers.json mein save hota hai. Yeh user IDs ki list hoti hai.
 * Agar file nahi hai ya empty hai, empty array return karta hai.
 */
function getManagedTopResellerIds() {
    $file = __DIR__ . '/../config/top_resellers.json';
    if (!file_exists($file)) return [];
    $data = json_decode(file_get_contents($file), true);
    if (!is_array($data) || !isset($data['user_ids']) || !is_array($data['user_ids'])) return [];
    // sanitize: sirf integer IDs rakho
    $ids = [];
    foreach ($data['user_ids'] as $id) {
        $id = (int)$id;
        if ($id > 0) $ids[] = $id;
    }
    return array_values(array_unique($ids));
}

/**
 * Admin ke manually set kiye hue top resellers ki detail return karta hai.
 * IDs ki order maintain karta hai (admin ne jis order mein set kiya, waise hi rank).
 * Sirf un IDs ke liye data jinka user actually reseller hai.
 */
function getManagedTopResellers() {
    ensureResellerProviderColumns();
    $ids = getManagedTopResellerIds();
    if (empty($ids)) return [];
    $rows = [];
    try {
        $pdo = getDBConnection();
        // Build placeholders
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT u.id, u.username, u.is_reseller,
                    COALESCE(k.keys_sold, 0) AS keys_sold,
                    COALESCE(t.total_buy, 0)  AS total_buy
                FROM users u
                LEFT JOIN (
                    SELECT sold_to, COUNT(*) AS keys_sold
                    FROM license_keys
                    WHERE status = 'sold' AND sold_to IS NOT NULL
                    GROUP BY sold_to
                ) k ON k.sold_to = u.id
                LEFT JOIN (
                    SELECT user_id, SUM(ABS(amount)) AS total_buy
                    FROM transactions
                    WHERE type = 'purchase' AND status IN ('completed','approved')
                    GROUP BY user_id
                ) t ON t.user_id = u.id
                WHERE u.id IN ($placeholders)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Index by id for order preservation
        $byId = [];
        foreach ($data as $r) {
            $byId[(int)$r['id']] = $r;
        }
        $rank = 1;
        foreach ($ids as $id) {
            if (!isset($byId[$id])) continue; // user deleted
            $r = $byId[$id];
            $rows[] = [
                'rank'       => $rank++,
                'username'   => $r['username'],
                'role'       => 'RESELLER',
                'keys'       => (int)$r['keys_sold'],
                'buy'        => (float)$r['total_buy'],
                'user_id'    => (int)$r['id'],
                'is_managed' => true,
            ];
        }
    } catch (Exception $e) {
        // fail silently
    }
    return $rows;
}

/**
 * Top resellers ka final list return karta hai.
 * Agar admin ne manually set kiya hai toh woh, warna automatic top 5.
 */
function getDisplayTopResellers($limit = 5) {
    $managed = getManagedTopResellers();
    if (!empty($managed)) return $managed;
    return getTopResellers($limit);
}

/**
 * Admin manually top reseller IDs save karta hai.
 */
function saveTopResellers(array $userIds) {
    $dir = __DIR__ . '/../config';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $ids = [];
    foreach ($userIds as $id) {
        $id = (int)$id;
        if ($id > 0) $ids[] = $id;
    }
    $ids = array_values(array_unique($ids));
    $data = ['user_ids' => $ids, 'updated_at' => date('Y-m-d H:i:s')];
    return (bool)file_put_contents($dir . '/top_resellers.json', json_encode($data, JSON_PRETTY_PRINT));
}

/**
 * Top resellers ko clear karta hai (automatic mode pe wapas).
 */
function clearTopResellers() {
    $file = __DIR__ . '/../config/top_resellers.json';
    if (file_exists($file)) {
        @unlink($file);
    }
    return true;
}

/**
 * Reseller ke liye product reference table banata hai (PID + durations + stock).
 * Same format jaisa keysmaster deta hai.
 */
function getResellerProductCatalog() {
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->query("SELECT m.id, m.name, m.provider_pid, m.requires_device_id, m.status
                             FROM mods m
                             WHERE m.status = 'active' AND m.provider_pid IS NOT NULL AND m.provider_pid <> ''
                             ORDER BY m.name ASC");
        $mods = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $catalog = [];
        foreach ($mods as $mod) {
            $pstmt = $pdo->prepare("SELECT id, plan_name, duration, duration_type, provider_duration, price, reseller_price, status
                                    FROM mod_plans WHERE mod_id = ? AND status = 'active' AND provider_duration IS NOT NULL AND provider_duration <> ''
                                    ORDER BY duration ASC");
            $pstmt->execute([$mod['id']]);
            $plans = $pstmt->fetchAll(PDO::FETCH_ASSOC);

            $durations = [];
            foreach ($plans as $p) {
                $rprice = getEffectivePrice($p, true);
                $durations[] = [
                    'duration'        => $p['provider_duration'],
                    'price'           => $rprice,
                    'plan_id'         => (int)$p['id'],
                ];
            }
            if (empty($durations)) continue;

            $catalog[] = [
                'product_name'      => $mod['name'],
                'pid'               => $mod['provider_pid'],
                'requires_device_id'=> (int)$mod['requires_device_id'],
                'durations'         => $durations,
            ];
        }
        return $catalog;
    } catch (Exception $e) {
        return [];
    }
}
