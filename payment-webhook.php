<?php
/**
 * payment-webhook.php - Optional callback receiver for the SGVIP gateway.
 *
 * The SGVIP gateway confirms payments via the /api/check-order-status
 * endpoint (which payment-success.php polls), so a webhook is not strictly
 * required. This endpoint is kept as a defensive/manual trigger: it accepts a
 * POST (JSON or form-encoded) containing our order id and then verifies the
 * order with the gateway before fulfilling it.
 *
 * Accepted payload keys: order_id (preferred) | payment_id | oid
 *
 * This endpoint is idempotent: duplicate deliveries for the same order are
 * safely ignored (already-fulfilled orders are not re-processed).
 *
 * No login/CSRF required (external service callback). We respond HTTP 200 always.
 */

require_once __DIR__ . '/includes/payment.php';

ignore_user_abort(true);
set_time_limit(60);

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

// If the caller sends form-encoded instead of JSON, handle that too
if (!is_array($data)) {
    $data = $_POST;
}

http_response_code(200);
header('Content-Type: application/json');

if (!is_array($data)) {
    $data = [];
}

$orderId = trim((string)($data['order_id'] ?? $data['payment_id'] ?? $data['oid'] ?? $_GET['order_id'] ?? $_GET['oid'] ?? ''));

if ($orderId === '') {
    echo json_encode(['success' => false, 'message' => 'Invalid payload']);
    exit;
}

ensurePaymentOrdersTable();

try {
    $pdo = getDBConnection();

    // Verify the order exists locally (prevents spoofed callbacks)
    $stmt = $pdo->prepare("SELECT * FROM payment_orders WHERE payment_id = ? LIMIT 1");
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        // Unknown order - acknowledge to stop retries but do nothing
        echo json_encode(['success' => true, 'message' => 'Unknown order id']);
        exit;
    }

    // Already fulfilled - nothing to do
    if ($order['status'] === 'paid' || $order['status'] === 'completed') {
        echo json_encode(['success' => true, 'message' => 'Already fulfilled']);
        exit;
    }

    // Verify with the gateway (authoritative). Only fulfil if the gateway
    // confirms the order is COMPLETED/SUCCESS.
    $gw = checkPaymentStatus($orderId);
    $gwSaysPaid = !empty($gw['success']) && isset($gw['status']) && strcasecmp($gw['status'], 'paid') === 0;

    if (!$gwSaysPaid) {
        error_log("[PaymentGateway] Webhook received for $orderId but gateway did not confirm payment: " . json_encode($gw));
        echo json_encode(['success' => false, 'message' => 'Payment not confirmed by gateway']);
        exit;
    }

    $utr = $gw['utr'] ?? null;
    $ok = fulfillPaymentOrder($orderId, $utr);

    echo json_encode(['success' => (bool)$ok, 'message' => $ok ? 'Fulfilled' : 'Fulfillment failed']);
} catch (Exception $e) {
    error_log("[PaymentGateway] Webhook error for $orderId: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error']);
}
