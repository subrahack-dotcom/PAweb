<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'config/database.php';

// CSRF Protection Functions
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

function verify_csrf() {
    if (!isset($_POST['csrf_token']) || !hash_equals(csrf_token(), $_POST['csrf_token'])) {
        die('CSRF token validation failed. Please go back and refresh the page.');
    }
}

// Check if user is logged in and session is valid
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

// Check if user is admin
function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

// Redirect to login if not logged in
function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit();
    }
}

// Redirect to admin panel if not admin
function requireAdmin() {
    requireLogin();
    if (!isAdmin()) {
        header('Location: dashboard.php');
        exit();
    }
}

// Redirect to user panel if admin tries to access user pages
function requireUser() {
    requireLogin();
    if (isAdmin()) {
        header('Location: admin.php');
        exit();
    }
}

// Login function without one device restriction
function login(string $username, string $password, bool $forceLogout = false) {
    $pdo = getDBConnection();
    
    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR email = ?");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['email'] = $user['email'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['balance'] = $user['balance'];
        return true;
    }
    return false;
}

// Register function
function register(string $username, string $email, string $password, ?string $referralCode = null) {
    $pdo = getDBConnection();
    
    // Check if referral code is valid (check both user codes and admin codes)
    $referredBy = null;
    $referralType = null;
    
    if ($referralCode) {
        // First check admin-generated referral codes
        $stmt = $pdo->prepare("SELECT created_by FROM referral_codes WHERE code = ? AND status = 'active' AND expires_at > NOW()");
        $stmt->execute([$referralCode]);
        $adminReferral = $stmt->fetchColumn();
        
        if ($adminReferral) {
            $referredBy = $adminReferral;
            $referralType = 'admin';
        } else {
            // Check user-generated referral codes
            $stmt = $pdo->prepare("SELECT id FROM users WHERE referral_code = ? AND role = 'user'");
            $stmt->execute([$referralCode]);
            $referredBy = $stmt->fetchColumn();
            if ($referredBy) {
                $referralType = 'user';
            }
        }
    }
    
    // Generate unique referral code for new user
    do {
        $userReferralCode = strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 8));
        $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE referral_code = ?");
        $checkStmt->execute([$userReferralCode]);
        $exists = $checkStmt->fetchColumn() > 0;
    } while ($exists);
    
    try {
        $pdo->beginTransaction();
        
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (username, email, password, referral_code, referred_by) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$username, $email, $hashedPassword, $userReferralCode, $referredBy]);
        
        $userId = $pdo->lastInsertId();
        
        // Handle referral logic
        if ($referredBy) {
            // Deactivate the referral code after use (one-time use only)
            if ($referralType === 'admin') {
                // Deactivate admin-generated referral code
                $stmt = $pdo->prepare("UPDATE referral_codes SET status = 'inactive' WHERE code = ?");
                $stmt->execute([$referralCode]);
            } else if ($referralType === 'user') {
                // For user codes, we'll track usage in a separate table or mark as used
                // For now, we'll deactivate the user's referral code and generate a new one
                $newUserReferralCode = strtoupper(substr(md5(uniqid()), 0, 8));
                $stmt = $pdo->prepare("UPDATE users SET referral_code = ? WHERE id = ?");
                $stmt->execute([$newUserReferralCode, $referredBy]);
            }
            
            // New user starts with ₹0 balance (no welcome bonus)
            // Only give bonus to referrer
            $stmt = $pdo->prepare("UPDATE users SET balance = balance + 50 WHERE id = ?");
            $stmt->execute([$referredBy]);
            
            try {
                $stmt = $pdo->prepare("INSERT INTO transactions (user_id, type, amount, status, reference, created_at) VALUES (?, 'balance_add', 50, 'completed', 'Referral Bonus', NOW())");
                $stmt->execute([$referredBy]);
            } catch (Exception $e) {
                // Ignore transaction errors
            }
        }
        
        $pdo->commit();
        return $userId; // Return user ID for auto-login
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}

// Logout function
function logout() {
    session_destroy();
    header('Location: login.php');
    exit();
}

// ---------------------------------------------------------------------------
// Google OAuth login helper
// Called by google-callback.php after we receive a verified Google user profile.
// $profile = ['id'=>..., 'email'=>..., 'name'=>..., 'given_name'=>...]
// - If a user with this (google, oauth_uid) exists -> log them in.
// - Else if a user with this email exists -> link Google to that account -> log in.
// - Else create a new user (password NULL, username from name/email) -> log in.
// Returns true on success, false on failure.
// ---------------------------------------------------------------------------
function google_oauth_login(array $profile) {
    $pdo = getDBConnection();
    $oauthUid   = (string)($profile['id'] ?? '');
    $email      = trim($profile['email'] ?? '');
    $name       = trim($profile['name'] ?? '');
    $givenName  = trim($profile['given_name'] ?? '');

    if ($oauthUid === '' || $email === '') {
        return false;
    }

    // 1) Existing user linked to this Google account?
    $stmt = $pdo->prepare("SELECT * FROM users WHERE oauth_provider = 'google' AND oauth_uid = ? LIMIT 1");
    $stmt->execute([$oauthUid]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // 2) Existing user with same email? Link Google to it.
    if (!$user) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            $stmt = $pdo->prepare("UPDATE users SET oauth_provider='google', oauth_uid=? WHERE id=?");
            $stmt->execute([$oauthUid, $user['id']]);
        }
    }

    // 3) No matching user -> create a new one.
    if (!$user) {
        // Build a unique username from name (preferred) or email prefix.
        $base = $givenName !== '' ? preg_replace('/[^a-zA-Z0-9_]/', '', $givenName) : '';
        if ($base === '') {
            $base = preg_replace('/[^a-zA-Z0-9_]/', '', explode('@', $email)[0]);
        }
        if ($base === '') {
            $base = 'user';
        }
        $username = $base;
        $i = 1;
        while (true) {
            $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
            $check->execute([$username]);
            if ($check->fetchColumn() == 0) break;
            $username = $base . $i++;
        }

        // Generate a referral code for the new user
        do {
            $refCode = strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 8));
            $cs = $pdo->prepare("SELECT COUNT(*) FROM users WHERE referral_code = ?");
            $cs->execute([$refCode]);
        } while ($cs->fetchColumn() > 0);

        $stmt = $pdo->prepare(
            "INSERT INTO users (username, email, password, referral_code, oauth_provider, oauth_uid, role, balance)
             VALUES (?, ?, NULL, ?, 'google', ?, 'user', 0.00)"
        );
        $stmt->execute([$username, $email, $refCode, $oauthUid]);
        $userId = $pdo->lastInsertId();

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$user) {
        return false;
    }

    // Set session (same keys as normal login())
    $_SESSION['user_id']  = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['email']    = $user['email'];
    $_SESSION['role']     = $user['role'];
    $_SESSION['balance']  = $user['balance'];
    return true;
}

// Force logout from all devices
function forceLogoutAllDevices(int $userId) {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ?");
    $stmt->execute([$userId]);
}

// Clean up expired sessions (older than 24 hours)
function cleanupExpiredSessions() {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
    $stmt->execute();
}

// Check if user has active session from another device
function hasActiveSession(int $userId) {
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM user_sessions WHERE user_id = ? AND session_id != ?");
    $stmt->execute([$userId, session_id()]);
    return $stmt->fetchColumn() > 0;
}

// Reset device - logout from all devices using username/email
function resetDevice(string $username, string $password) {
    $pdo = getDBConnection();
    
    // Verify user credentials
    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        return 'user_not_found';
    }
    
    // Verify password
    $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$user['id']]);
    $hashedPassword = $stmt->fetchColumn();
    
    if (!password_verify($password, $hashedPassword)) {
        return 'invalid_password';
    }
    // Clear device lock for all keys belonging to this user
    $stmt = $pdo->prepare("UPDATE license_keys SET device_id = NULL WHERE sold_to = ?");
    $stmt->execute([$user['id']]);
    
    return 'success';
}

// Get user data
function getUserData($userId = null) {
    if (!$userId) {
        $userId = $_SESSION['user_id'];
    }
    
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Update user balance
function updateBalance(int $userId, float $amount, string $type = 'balance_add', ?string $reference = null) {
    $pdo = getDBConnection();
    
    try {
        $pdo->beginTransaction();
        
        // Update user balance
        $stmt = $pdo->prepare("UPDATE users SET balance = balance + ? WHERE id = ?");
        $stmt->execute([$amount, $userId]);
        
        // Add transaction record
        $stmt = $pdo->prepare("INSERT INTO transactions (user_id, amount, type, reference, status) VALUES (?, ?, ?, ?, 'completed')");
        $stmt->execute([$userId, $amount, $type, $reference]);
        
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}


?>