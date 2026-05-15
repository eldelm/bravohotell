<?php
// ============================================================
// api/auth.php  –  Login / Logout
// ============================================================
// POST /api/auth.php?action=login   { username, password }
// POST /api/auth.php?action=logout
// GET  /api/auth.php?action=me
// ============================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/helpers.php';

session_start();

$action = $_GET['action'] ?? '';

// ── LOGIN ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
    $data = json_decode(file_get_contents('php://input'), true) ?? $_POST;

    $missing = missingFields($data, ['username', 'password']);
    if ($missing) {
        jsonResponse(['error' => 'Missing fields: ' . implode(', ', $missing)], 422);
    }

    $pdo  = getDB();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([clean($data['username'])]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($data['password'], $user['password_hash'])) {
        jsonResponse(['error' => 'Invalid username or password.'], 401);
    }

    // Store minimal user info in session
    $_SESSION['user'] = [
        'id'        => $user['id'],
        'username'  => $user['username'],
        'full_name' => $user['full_name'],
        'role'      => $user['role'],
    ];

    jsonResponse([
        'message' => 'Login successful.',
        'user'    => $_SESSION['user'],
    ]);
}

// ── LOGOUT ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'logout') {
    session_destroy();
    jsonResponse(['message' => 'Logged out successfully.']);
}

// ── CURRENT USER ──────────────────────────────────────────
if ($action === 'me') {
    if (empty($_SESSION['user'])) {
        jsonResponse(['error' => 'Not authenticated.'], 401);
    }
    jsonResponse(['user' => $_SESSION['user']]);
}

jsonResponse(['error' => 'Unknown action.'], 400);
