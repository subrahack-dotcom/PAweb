<?php
/**
 * MultiPanelX - Auto Payment Gateway Helper
 * Integrates with the SGVIP Payment Gateway (https://sgvip.site)
 *
 * Endpoints used (both accept application/x-www-form-urlencoded):
 *  - POST {gateway}/api/create-order         -> creates an order, returns a payment_url
 *  - POST {gateway}/api/check-order-status    -> returns the live status of an order
 *
 * Flow:
 *   1. We generate a unique order_id and POST it (with customer_mobile,
 *      user_token, amount, redirect_url) to /api/create-order.
 *   2. The gateway replies with result.payment_url; we redirect the user there.
 *   3. After the user pays, the gateway redirects back to our redirect_url
 *      (payment-success.php). We then poll /api/check-order-status until the
 *      order is COMPLETED and fulfil it (credit wallet / generate key).
 *
 * The API token (user_token) is stored in config/payment.json and can be
 * changed from the admin Settings page.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/reseller.php';
require_once __DIR__ . '/reseller_provider.php';

/**
 * Load payment gateway configuration from config/payment.json
 * Returns an associative array with sane defaults.
 */
function getPaymentConfig() {
    $defaults = [
        'user_token'  => '',
        'gateway_url' => 'https://sgvip.site',
        'site_base'   => '',  // optional: force redirect_url to a specific domain
        'enabled'     => '0',
    ];

    $file = __DIR__ . '/../config/payment.json';
    if (file_exists($file)) {
        $data = json_decode(file_get_contents($file), true);
        if (is_array($data)) {
            $defaults = array_merge($defaults, $data);
        }
    }
    return $defaults;
}

/**
 * Save payment gateway configuration.
 */
function savePaymentConfig(array $cfg) {
    $dir = __DIR__ . '/../config';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $rawUrl = trim($cfg['gateway_url'] ?? 'https://sgvip.site');
    // SECURITY: Force HTTPS on the gateway URL so payment traffic is always
    // encrypted. Silently upgrades http:// -> https:// before saving.
    if (stripos($rawUrl, 'http://') === 0) {
        $rawUrl = 'https://' . substr($rawUrl, 7);
    }
    $rawSiteBase = trim($cfg['site_base'] ?? '');
    if ($rawSiteBase !== '' && stripos($rawSiteBase, 'http://') === 0) {
        $rawSiteBase = 'https://' . substr($rawSiteBase, 7);
    }
    $data = [
        'user_token'  => trim($cfg['user_token'] ?? ''),
        'gateway_url' => rtrim($rawUrl, '/'),
        'site_base'   => $rawSiteBase !== '' ? rtrim($rawSiteBase, '/') : '',
        'enabled'     => isset($cfg['enabled']) ? '1' : '0',
    ];
    return (bool)file_put_contents($dir . '/payment.json', json_encode($data, JSON_PRETTY_PRINT));
}

/**
 * Internal HTTP request helper.
 * Uses cURL when available, otherwise falls back to file_get_contents + stream context.
 *
 * @param string $url     Full URL
 * @param string $method  GET|POST
 * @param array  $headers Request headers (assoc)
 * @param string|null $body Raw body for POST
 * @return array ['status'=>int, 'body'=>string, 'error'=>string|null]
 */
function _pg_http_request($url, $method = 'GET', array $headers = [], $body = null) {
    $method = strtoupper($method);
    $headerLines = [];
    foreach ($headers as $k => $v) {
        $headerLines[] = $k . ': ' . $v;
    }

    // Prefer cURL
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } else {
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        }
        // Enforce TLS certificate verification (gateway is HTTPS).
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            return ['status' => 0, 'body' => '', 'error' => $err ?: 'cURL request failed'];
        }
        return ['status' => (int)$code, 'body' => $resp, 'error' => null];
    }

    // Fallback: file_get_contents
    $ctxOpts = [
        'http' => [
            'method'  => $method,
            'header'  => implode("\r\n", $headerLines),
            'timeout' => 30,
            'ignore_errors' => true,
        ],
    ];
    if ($method === 'POST' && $body !== null) {
        $ctxOpts['http']['content'] = $body;
    }
    $ctx = stream_context_create($ctxOpts);
    $resp = @file_get_contents($url, false, $ctx);

    // Recover status code from $http_response_header
    $code = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        if (preg_match('#HTTP/\d\.\d\s+(\d{3})#', $http_response_header[0], $m)) {
            $code = (int)$m[1];
        }
    }
    if ($resp === false) {
        return ['status' => $code, 'body' => '', 'error' => 'HTTP request failed (file_get_contents). Ensure allow_url_fopen is enabled.'];
    }
    return ['status' => $code, 'body' => $resp, 'error' => null];
}

/**
 * Generate a unique numeric order id for the gateway.
 * The gateway examples use numeric ids (e.g. "8787772321800"), so we generate
 * a numeric id and make sure it is not already used in payment_orders.
 *
 * @param int $userId
 * @return string
 */
function generateGatewayOrderId($userId = 0) {
    try {
        ensurePaymentOrdersTable();
        $pdo = getDBConnection();
        for ($i = 0; $i < 6; $i++) {
            $oid = date('ymdHis') . str_pad((string)($userId % 1000), 3, '0', STR_PAD_LEFT) . mt_rand(100, 999);
            $stmt = $pdo->prepare("SELECT 1 FROM payment_orders WHERE payment_id = ? LIMIT 1");
            $stmt->execute([$oid]);
            if (!$stmt->fetchColumn()) {
                return $oid;
            }
            usleep(120000);
        }
    } catch (Exception $e) {
        // Fall through to a random id
    }
    return date('ymdHis') . mt_rand(100000, 999999);
}

/**
 * Create an order on the SGVIP gateway.
 *
 * POST {gateway}/api/create-order  (application/x-www-form-urlencoded)
 * Payload: customer_mobile, user_token, amount, order_id, redirect_url, remark1, remark2
 *
 * Success response:
 *   { "status": true, "message": "Order Created Successfully",
 *     "result": { "orderId": "...", "payment_url": "https://.../pay.php?data=..." } }
 *
 * @param float  $amount
 * @param string $description  Human readable description (sent as remark1)
 * @param string $redirectUrl  Where the gateway sends the user after payment
 * @param string $mobile       Customer mobile number (10-digit)
 * @param string $orderId      Our unique order id
 * @param string $remark1
 * @param string $remark2
 * @return array ['success'=>bool, 'payment_url'=>, 'order_id'=>, 'gateway_order_id'=>, ...] or ['success'=>false,'error'=>]
 */
function createPaymentOrder($amount, $description, $redirectUrl, $mobile, $orderId, $remark1 = '', $remark2 = '') {
    $cfg = getPaymentConfig();

    if (empty($cfg['user_token'])) {
        return ['success' => false, 'error' => 'Payment gateway API token is not configured.'];
    }

    $gateway  = rtrim($cfg['gateway_url'], '/');
    $endpoint = $gateway . '/api/create-order';

    $payload = [
        'customer_mobile' => $mobile,
        'user_token'      => $cfg['user_token'],
        'amount'          => $amount,
        'order_id'        => $orderId,
        'redirect_url'    => $redirectUrl,
        'remark1'         => $remark1 !== '' ? $remark1 : $description,
        'remark2'         => $remark2,
    ];

    $body = http_build_query($payload);

    $headers = [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Accept'       => 'application/json',
    ];

    $resp = _pg_http_request($endpoint, 'POST', $headers, $body);

    if ($resp['error'] || $resp['status'] >= 400) {
        return ['success' => false, 'error' => 'Gateway request failed: ' . ($resp['error'] ?: 'HTTP ' . $resp['status']), 'raw' => $resp['body']];
    }

    $data = json_decode($resp['body'], true);
    if (!is_array($data)) {
        return ['success' => false, 'error' => 'Invalid gateway response', 'raw' => $resp['body']];
    }

    // The gateway returns status:true (boolean) on success.
    $statusOk = isset($data['status']) && (
        $data['status'] === true ||
        $data['status'] === 'true' ||
        $data['status'] === 1 ||
        $data['status'] === '1'
    );

    $result     = is_array($data['result'] ?? null) ? $data['result'] : [];
    $paymentUrl = $result['payment_url'] ?? ($data['payment_url'] ?? '');

    if ($statusOk && !empty($paymentUrl)) {
        return [
            'success'          => true,
            'payment_url'      => $paymentUrl,
            'order_id'         => $orderId,
            'gateway_order_id' => $result['orderId'] ?? '',
            'message'          => $data['message'] ?? 'Order Created Successfully',
            'raw'              => $data,
        ];
    }

    $msg = $data['message'] ?? ($data['error'] ?? 'Unknown gateway error');
    return ['success' => false, 'error' => $msg, 'raw' => $data];
}

/**
 * Check an order's status on the SGVIP gateway.
 *
 * POST {gateway}/api/check-order-status  (application/x-www-form-urlencoded)
 * Payload: user_token, order_id
 *
 * Success response:
 *   { "status": "COMPLETED", "message": "Transaction Successfully",
 *     "result": { "txnStatus": "COMPLETED", "resultInfo": "Transaction Success",
 *                 "orderId": "...", "status": "SUCCESS", "amount": "1",
 *                 "date": "2024-01-12 13:22:08", "utr": "..." } }
 *
 * Failed response:
 *   { "status": "ERROR", "message": "..." }
 *
 * Normalised return:
 *   ['success'=>true, 'status'=>'paid',    'utr'=>..., 'amount'=>..., 'payment_date'=>...]
 *   ['success'=>true, 'status'=>'pending', ...]
 *   ['success'=>true, 'status'=>'failed',  ...]
 *   ['success'=>false,'error'=>...]
 *
 * @param string $orderId
 * @return array
 */
function checkPaymentStatus($orderId) {
    $cfg = getPaymentConfig();
    if (empty($cfg['user_token'])) {
        return ['success' => false, 'error' => 'Payment gateway API token is not configured.'];
    }

    $gateway  = rtrim($cfg['gateway_url'], '/');
    $endpoint = $gateway . '/api/check-order-status';

    $payload = [
        'user_token' => $cfg['user_token'],
        'order_id'   => $orderId,
    ];
    $body = http_build_query($payload);

    $headers = [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Accept'       => 'application/json',
    ];

    $resp = _pg_http_request($endpoint, 'POST', $headers, $body);

    if ($resp['error'] || $resp['status'] >= 400) {
        return ['success' => false, 'error' => 'Gateway request failed: ' . ($resp['error'] ?: 'HTTP ' . $resp['status']), 'raw' => $resp['body']];
    }

    $data = json_decode($resp['body'], true);
    if (!is_array($data)) {
        return ['success' => false, 'error' => 'Invalid gateway response', 'raw' => $resp['body']];
    }

    $topStatus = strtoupper((string)($data['status'] ?? ''));
    $result    = is_array($data['result'] ?? null) ? $data['result'] : [];
    $resStatus = strtoupper((string)($result['status'] ?? ''));
    $txnStatus = strtoupper((string)($result['txnStatus'] ?? ''));

    $paid = in_array($topStatus, ['COMPLETED', 'SUCCESS', 'PAID'], true)
         || in_array($resStatus, ['SUCCESS', 'COMPLETED', 'PAID'], true)
         || in_array($txnStatus, ['COMPLETED', 'SUCCESS'], true);

    if ($paid) {
        return [
            'success'      => true,
            'status'       => 'paid',
            'utr'          => $result['utr'] ?? null,
            'amount'       => $result['amount'] ?? null,
            'payment_date' => $result['date'] ?? null,
            'order_id'     => $result['orderId'] ?? $orderId,
            'message'      => $data['message'] ?? 'Transaction Successfully',
            'raw'          => $data,
        ];
    }

    // Explicit failure
    if (in_array($topStatus, ['ERROR', 'FAILED', 'FAILURE', 'CANCELLED'], true)
        || in_array($resStatus, ['FAILED', 'FAILURE', 'CANCELLED'], true)) {
        return [
            'success' => true,
            'status'  => 'failed',
            'message' => $data['message'] ?? 'Payment failed',
            'raw'     => $data,
        ];
    }

    // Pending / not yet completed
    return [
        'success' => true,
        'status'  => 'pending',
        'message' => $data['message'] ?? 'Payment pending',
        'raw'     => $data,
    ];
}

/**
 * Check payment status with server-side retry polling.
 *
 * The gateway can take a few seconds to reflect a payment after the user
 * scans the QR. This function polls check-order-status up to $maxTries times
 * (default 6 x 5s = 30s) and returns as soon as the payment is 'paid'.
 *
 * @param string $orderId
 * @param int $maxTries  Number of polling attempts (default 6)
 * @param int $delaySec  Seconds between attempts (default 5)
 * @return array Same shape as checkPaymentStatus()
 */
function checkPaymentStatusWithRetry($orderId, $maxTries = 6, $delaySec = 5) {
    $lastResult = ['success' => false, 'error' => 'No attempts made'];

    for ($i = 0; $i < $maxTries; $i++) {
        $result = checkPaymentStatus($orderId);

        // If the gateway confirms paid, return immediately
        if (!empty($result['success']) && isset($result['status']) && strcasecmp($result['status'], 'paid') === 0) {
            return $result;
        }

        $lastResult = $result;

        if ($i < $maxTries - 1) {
            sleep($delaySec);
        }
    }

    return $lastResult;
}

/**
 * Ensure the payment_orders table exists (auto-creates on first use so no
 * manual SQL import is required). Safe to call repeatedly.
 */
function ensurePaymentOrdersTable() {
    static $ensured = false;
    if ($ensured) return;
    try {
        $pdo = getDBConnection();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `payment_orders` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `payment_id` varchar(100) NOT NULL,
            `user_id` int(11) NOT NULL,
            `amount` decimal(10,2) NOT NULL,
            `purpose` enum('plan','wallet') NOT NULL DEFAULT 'plan',
            `plan_id` int(11) DEFAULT NULL,
            `device_id` varchar(255) DEFAULT NULL,
            `status` varchar(20) NOT NULL DEFAULT 'pending',
            `utr` varchar(100) DEFAULT NULL,
            `transaction_id` int(11) DEFAULT NULL,
            `created_at` timestamp NULL DEFAULT current_timestamp(),
            `paid_at` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `payment_id` (`payment_id`),
            KEY `user_id` (`user_id`),
            KEY `plan_id` (`plan_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

        // If the table already existed (from an older version without
        // device_id), add the column. Safe to run multiple times.
        try {
            $pdo->exec("ALTER TABLE `payment_orders` ADD COLUMN `device_id` varchar(255) DEFAULT NULL AFTER `plan_id`");
        } catch (Exception $e) {
            // Column already exists — ignore
        }

        $ensured = true;
    } catch (Exception $e) {
        // Silently ignore; callers handle DB errors
    }
}

/**
 * Record a new payment order locally.
 * The gateway order id is stored in the payment_id column.
 */
function recordPaymentOrder($paymentId, $userId, $amount, $purpose, $planId = null, $deviceId = null) {
    ensurePaymentOrdersTable();
    ensureResellerColumns();
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("INSERT IGNORE INTO payment_orders (payment_id, user_id, amount, purpose, plan_id, device_id, status, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, 'pending', NOW())");
    $stmt->execute([$paymentId, $userId, $amount, $purpose, $planId, $deviceId]);
}

/**
 * Start an auto payment: create the gateway order and record it locally.
 *
 * @param int    $userId
 * @param float  $amount
 * @param string $mobile    Customer mobile number
 * @param string $purpose   'wallet' | 'plan'
 * @param int|null $planId
 * @param string|null $deviceId
 * @param string $remark1
 * @param string $remark2
 * @return array ['success'=>bool, 'payment_url'=>, 'order_id'=>] or ['success'=>false,'error'=>]
 */
function startGatewayPayment($userId, $amount, $mobile, $purpose = 'wallet', $planId = null, $deviceId = null, $remark1 = '', $remark2 = '') {
    $cfg = getPaymentConfig();

    if ($cfg['enabled'] !== '1' || empty($cfg['user_token'])) {
        return ['success' => false, 'error' => 'Auto payment gateway is not configured. Please contact admin.'];
    }

    $amount = (float)$amount;
    if ($amount <= 0) {
        return ['success' => false, 'error' => 'Please enter a valid amount.'];
    }

    $orderId  = generateGatewayOrderId($userId);
    $base     = paymentSiteBase();
    // Embed our order id in the redirect URL so we can find the order when the
    // gateway sends the user back. We use a distinct param name ("oid") so it
    // cannot collide with any params the gateway appends itself.
    $redirect = $base . '/payment-success.php?oid=' . urlencode($orderId);

    $desc = SITE_NAME . ' - ' . ($purpose === 'wallet' ? 'Wallet Recharge' : 'Order');

    $result = createPaymentOrder($amount, $desc, $redirect, $mobile, $orderId, $remark1 ?: $desc, $remark2);

    if (empty($result['success']) || empty($result['payment_url'])) {
        return ['success' => false, 'error' => $result['error'] ?? 'Could not create payment order.'];
    }

    recordPaymentOrder($orderId, $userId, $amount, $purpose, $planId, $deviceId);

    return [
        'success'     => true,
        'payment_url' => $result['payment_url'],
        'order_id'    => $orderId,
    ];
}

/**
 * Mark a payment order as paid and process fulfillment.
 * Idempotent: if already processed, returns true without re-processing.
 *
 * @param string $paymentId  Our order id (stored in payment_orders.payment_id)
 * @param string $utr
 * @return bool true if fulfilled (or already fulfilled), false on error
 */
function fulfillPaymentOrder($paymentId, $utr = null) {
    ensurePaymentOrdersTable();
    $pdo = getDBConnection();

    $pdo->beginTransaction();
    try {
        // Lock the row
        $stmt = $pdo->prepare("SELECT * FROM payment_orders WHERE payment_id = ? FOR UPDATE");
        $stmt->execute([$paymentId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $pdo->rollBack();
            return false;
        }

        // Already fulfilled
        if ($order['status'] === 'paid' || $order['status'] === 'completed') {
            $pdo->rollBack();
            return true;
        }

        $userId = (int)$order['user_id'];
        $amount = (float)$order['amount'];

        if ($order['purpose'] === 'wallet') {
            // Credit wallet balance
            $stmt = $pdo->prepare("UPDATE users SET balance = balance + ? WHERE id = ?");
            $stmt->execute([$amount, $userId]);

            $reference = 'Wallet recharge (UPI: ' . $paymentId . ')';
            $stmt = $pdo->prepare("INSERT INTO transactions (user_id, amount, type, reference, status, upi_txn_id) VALUES (?, ?, 'balance_add', ?, 'completed', ?)");
            $stmt->execute([$userId, $amount, $reference, $utr ?: $paymentId]);

        } else {
            // Plan purchase - auto-approve (same logic as admin approvals)
            $planId = (int)$order['plan_id'];
            $stmt = $pdo->prepare("SELECT p.*, m.name as mod_name, m.provider_pid, m.requires_device_id
                                   FROM mod_plans p
                                   LEFT JOIN mods m ON p.mod_id = m.id
                                   WHERE p.id = ?");
            $stmt->execute([$planId]);
            $plan = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$plan) {
                throw new Exception("Plan not found for payment $paymentId");
            }

            // Check reseller API configuration
            if (!isResellerEnabled()) {
                throw new Exception("Reseller API is not configured. Keys cannot be generated without the provider API. Please configure it in admin settings.");
            }

            // Device ID is required for key purchase
            $deviceId = trim($order['device_id'] ?? '');
            $requiresDeviceId = (int)($plan['requires_device_id'] ?? 0);

            if ($requiresDeviceId && empty($deviceId)) {
                throw new Exception("Device ID is required for this product but was not provided.");
            }

            // Call the reseller API to get a REAL key
            $providerPid = $plan['provider_pid'] ?? '';
            $providerDuration = $plan['provider_duration'] ?? '';

            if (empty($providerPid)) {
                throw new Exception("Provider PID is not set for product: " . ($plan['mod_name'] ?? 'Unknown'));
            }
            if (empty($providerDuration)) {
                throw new Exception("Provider duration is not set for this plan.");
            }

            // Release the DB lock while making the external API call
            $pdo->commit();
            $pdo->beginTransaction();

            // Re-lock the order to verify it's still pending
            $stmt = $pdo->prepare("SELECT * FROM payment_orders WHERE payment_id = ? FOR UPDATE");
            $stmt->execute([$paymentId]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$order || ($order['status'] === 'paid' || $order['status'] === 'completed')) {
                $pdo->rollBack();
                return true;
            }

            // Call reseller API (outside transaction lock to avoid timeout)
            $apiResult = buyKeyFromReseller($providerPid, $providerDuration, $deviceId);

            if (!$apiResult['success'] || empty($apiResult['key'])) {
                $errorMsg = $apiResult['error'] ?? 'Unknown reseller API error';
                error_log("[PaymentGateway] Reseller API failed for payment $paymentId: $errorMsg");
                throw new Exception("Failed to generate key from provider: " . $errorMsg);
            }

            $realKey = $apiResult['key'];

            // Create completed transaction
            $reference = "Plan purchase: " . ($plan['plan_name'] ?? 'Plan') . " (Auto-paid)";
            $stmt = $pdo->prepare("INSERT INTO transactions (user_id, amount, type, reference, status, plan_id, upi_txn_id) VALUES (?, ?, 'purchase', ?, 'completed', ?, ?)");
            $stmt->execute([$userId, $amount, $reference, $planId, $utr ?: $paymentId]);
            $txnId = $pdo->lastInsertId();

            // Store the REAL key from the reseller API (NO random/fake keys)
            // Reseller pricing: agar buyer reseller hai to reseller_price store karo
            $buyerIsReseller = isUserReseller($userId);
            $storedPrice = getEffectivePrice($plan, $buyerIsReseller);

            $stmt = $pdo->prepare("INSERT INTO license_keys (mod_id, license_key, provider_key, duration, duration_type, price, status, sold_to, sold_at, device_id)
                                   VALUES (?, ?, ?, ?, ?, ?, 'sold', ?, NOW(), ?)");
            $stmt->execute([
                $plan['mod_id'],
                $realKey,
                $realKey,
                $plan['duration'],
                $plan['duration_type'],
                $storedPrice,
                $userId,
                $deviceId ?: null,
            ]);
        }

        // Mark payment order paid
        $stmt = $pdo->prepare("UPDATE payment_orders SET status = 'paid', utr = ?, paid_at = NOW() WHERE payment_id = ?");
        $stmt->execute([$utr, $paymentId]);

        $pdo->commit();

        // ============================================================
        // AUTO-RESELLER: Total spend check karke user ko
        // automatically reseller promote karo agar 500rs (threshold)
        // spend ho gaya. Wallet recharge ya plan purchase - dono me.
        // ============================================================
        try {
            checkAndPromoteReseller($userId);
        } catch (Exception $e) {
            // Reseller promotion failure shouldn't fail the payment
            error_log("[PaymentGateway] Reseller promotion check failed for user $userId: " . $e->getMessage());
        }

        return true;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[PaymentGateway] fulfillPaymentOrder error for $paymentId: " . $e->getMessage());
        return false;
    }
}

/**
 * Build the public base URL of this site (for redirect_url).
 * Detects HTTPS correctly even behind reverse proxies / Cloudflare / LiteSpeed.
 */
function siteBaseUrl() {
    // Detect HTTPS — works behind Cloudflare, LiteSpeed, nginx, Apache proxies
    $isHttps = false;
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $isHttps = true;
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strpos($_SERVER['HTTP_X_FORWARDED_PROTO'], 'https') === 0) {
        $isHttps = true;
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on') {
        $isHttps = true;
    } elseif (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        $isHttps = true;
    } elseif (!empty($_SERVER['REQUEST_SCHEME']) && $_SERVER['REQUEST_SCHEME'] === 'https') {
        $isHttps = true;
    } elseif (!empty($_SERVER['CF_VISITOR']) && strpos($_SERVER['CF_VISITOR'], 'https') !== false) {
        $isHttps = true;
    }
    $scheme = $isHttps ? 'https' : 'http';

    if (!empty($_SERVER['HTTP_HOST'])) {
        $host = $_SERVER['HTTP_HOST'];
    } elseif (!empty($_SERVER['SERVER_NAME'])) {
        $host = $_SERVER['SERVER_NAME'];
    } else {
        $host = 'localhost';
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($dir === '/' || $dir === '.') {
        $dir = '';
    }
    return $scheme . '://' . $host . $dir;
}

/**
 * Returns the base URL to use for the gateway's redirect_url.
 *
 * The site may be accessible via multiple domains. If the admin sets
 * "site_base" in config/payment.json (e.g. "https://keysmaster.info"), that
 * domain is ALWAYS used for the redirect URL, regardless of which domain the
 * user is browsing on. This guarantees the gateway can always reach the
 * payment-success page.
 *
 * If site_base is empty, falls back to siteBaseUrl() (auto-detect).
 *
 * @return string e.g. "https://keysmaster.info"
 */
function paymentSiteBase() {
    $cfg = getPaymentConfig();
    $configured = trim($cfg['site_base'] ?? '');
    if ($configured !== '') {
        $url = $configured;
        if (stripos($url, 'http://') === 0) {
            $url = 'https://' . substr($url, 7);
        }
        return rtrim($url, '/');
    }
    return siteBaseUrl();
}
