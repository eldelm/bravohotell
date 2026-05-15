<?php
// ============================================================
// api/checkin_checkout.php  –  Check-in & Check-out
// ============================================================
// POST /api/checkin_checkout.php?action=checkin   { reservation_id, notes }
// POST /api/checkin_checkout.php?action=checkout  { reservation_id, notes }
// GET  /api/checkin_checkout.php                  – full activity log
// GET  /api/checkin_checkout.php?reservation_id=5 – log for one reservation
// ============================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/helpers.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$pdo    = getDB();

// ── ACTIVITY LOG ─────────────────────────────────────────
if ($method === 'GET') {
    requireRole(['admin', 'manager', 'staff']);

    $resId = isset($_GET['reservation_id']) ? (int)$_GET['reservation_id'] : null;

    if ($resId) {
        $stmt = $pdo->prepare("
            SELECT l.*, res.check_in_date, res.check_out_date,
                   g.full_name AS guest_name, r.room_number
            FROM checkin_checkout_log l
            JOIN reservations res ON res.id = l.reservation_id
            JOIN guests g         ON g.id   = res.guest_id
            JOIN rooms r          ON r.id   = res.room_id
            WHERE l.reservation_id = ?
            ORDER BY l.action_time DESC
        ");
        $stmt->execute([$resId]);
    } else {
        $stmt = $pdo->prepare("
            SELECT l.*, res.check_in_date, res.check_out_date,
                   g.full_name AS guest_name, r.room_number
            FROM checkin_checkout_log l
            JOIN reservations res ON res.id = l.reservation_id
            JOIN guests g         ON g.id   = res.guest_id
            JOIN rooms r          ON r.id   = res.room_id
            ORDER BY l.action_time DESC
            LIMIT 200
        ");
        $stmt->execute();
    }
    jsonResponse($stmt->fetchAll());
}

// ── CHECK-IN / CHECK-OUT ──────────────────────────────────
if ($method === 'POST' && in_array($action, ['checkin', 'checkout'])) {
    $user    = requireRole(['admin', 'manager', 'staff']);
    $data    = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $missing = missingFields($data, ['reservation_id']);
    if ($missing) jsonResponse(['error' => 'reservation_id is required.'], 422);

    $resId = (int)$data['reservation_id'];
    $notes = clean($data['notes'] ?? '');

    // Fetch reservation
    $stmt = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
    $stmt->execute([$resId]);
    $res = $stmt->fetch();
    if (!$res) jsonResponse(['error' => 'Reservation not found.'], 404);

    // ── CHECK-IN ─────────────────────────────────────────
    if ($action === 'checkin') {
        if ($res['status'] !== 'confirmed') {
            jsonResponse([
                'error' => "Check-in requires status 'confirmed'. Current status: '{$res['status']}'."
            ], 409);
        }
        $today = date('Y-m-d');
        if ($today < $res['check_in_date']) {
            jsonResponse(['error' => "Check-in date is {$res['check_in_date']}. Today is $today."], 409);
        }

        // Update reservation and room status
        $pdo->prepare("UPDATE reservations SET status='checked_in' WHERE id=?")->execute([$resId]);
        $pdo->prepare("UPDATE rooms SET status='occupied' WHERE id=?")->execute([$res['room_id']]);

        // Log the action
        $pdo->prepare("INSERT INTO checkin_checkout_log (reservation_id, action, performed_by, notes) VALUES (?,?,?,?)")
            ->execute([$resId, 'check_in', $user['full_name'], $notes]);

        jsonResponse(['message' => 'Check-in successful.', 'reservation_id' => $resId]);
    }

    // ── CHECK-OUT ─────────────────────────────────────────
    if ($action === 'checkout') {
        if ($res['status'] !== 'checked_in') {
            jsonResponse([
                'error' => "Check-out requires status 'checked_in'. Current status: '{$res['status']}'."
            ], 409);
        }

        // Update reservation and room status
        $pdo->prepare("UPDATE reservations SET status='checked_out' WHERE id=?")->execute([$resId]);
        $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$res['room_id']]);

        // Log the action
        $pdo->prepare("INSERT INTO checkin_checkout_log (reservation_id, action, performed_by, notes) VALUES (?,?,?,?)")
            ->execute([$resId, 'check_out', $user['full_name'], $notes]);

        jsonResponse(['message' => 'Check-out successful. Room is now available.', 'reservation_id' => $resId]);
    }
}

jsonResponse(['error' => 'Method or action not allowed.'], 405);
