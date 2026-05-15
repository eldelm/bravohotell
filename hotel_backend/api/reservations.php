<?php
// ============================================================
// api/reservations.php  –  Reservation Management
// ============================================================
// GET    /api/reservations.php              – list all (manager+)
// GET    /api/reservations.php?id=5         – get one
// POST   /api/reservations.php              – create (public/guest)
// PATCH  /api/reservations.php?id=5&action=confirm   – confirm
// PATCH  /api/reservations.php?id=5&action=cancel    – cancel
// ============================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/helpers.php';

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id'])     ? (int)$_GET['id']     : null;
$action = $_GET['action'] ?? '';
$pdo    = getDB();

// ── LIST ─────────────────────────────────────────────────
if ($method === 'GET' && !$id) {
    requireRole(['admin', 'manager', 'staff']);

    $status = $_GET['status'] ?? null;
    $from   = $_GET['from']   ?? null;
    $to     = $_GET['to']     ?? null;

    $where  = [];
    $params = [];
    if ($status) { $where[] = 'res.status = ?';          $params[] = $status; }
    if ($from)   { $where[] = 'res.check_in_date >= ?';  $params[] = $from;   }
    if ($to)     { $where[] = 'res.check_out_date <= ?'; $params[] = $to;     }

    $sql = "
        SELECT
            res.*,
            g.full_name AS guest_name, g.email AS guest_email, g.phone AS guest_phone,
            r.room_number, rt.name AS room_type
        FROM reservations res
        JOIN guests     g  ON g.id  = res.guest_id
        JOIN rooms      r  ON r.id  = res.room_id
        JOIN room_types rt ON rt.id = r.room_type_id
    ";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY res.check_in_date DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    jsonResponse($stmt->fetchAll());
}

// ── GET ONE ───────────────────────────────────────────────
if ($method === 'GET' && $id) {
    $stmt = $pdo->prepare("
        SELECT res.*, g.full_name, g.email, g.phone, g.id_number,
               r.room_number, rt.name AS room_type_name
        FROM reservations res
        JOIN guests g     ON g.id  = res.guest_id
        JOIN rooms r      ON r.id  = res.room_id
        JOIN room_types rt ON rt.id = r.room_type_id
        WHERE res.id = ?
    ");
    $stmt->execute([$id]);
    $res = $stmt->fetch();
    if (!$res) jsonResponse(['error' => 'Reservation not found.'], 404);
    jsonResponse($res);
}

// ── CREATE ────────────────────────────────────────────────
if ($method === 'POST') {
    $data    = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $missing = missingFields($data, ['room_id', 'check_in_date', 'check_out_date',
                                      'guest_name', 'guest_email']);
    if ($missing) jsonResponse(['error' => 'Missing: ' . implode(', ', $missing)], 422);

    if (!isValidDate($data['check_in_date']) || !isValidDate($data['check_out_date'])) {
        jsonResponse(['error' => 'Invalid date format.'], 422);
    }
    if ($data['check_in_date'] >= $data['check_out_date']) {
        jsonResponse(['error' => 'check_out must be after check_in.'], 422);
    }

    $roomId   = (int)$data['room_id'];
    $checkIn  = $data['check_in_date'];
    $checkOut = $data['check_out_date'];

    // Verify room exists and is not maintenance
    $room = $pdo->prepare('SELECT r.*, rt.id AS type_id FROM rooms r JOIN room_types rt ON rt.id = r.room_type_id WHERE r.id = ?');
    $room->execute([$roomId]);
    $room = $room->fetch();
    if (!$room) jsonResponse(['error' => 'Room not found.'], 404);
    if ($room['status'] === 'maintenance') jsonResponse(['error' => 'Room is under maintenance.'], 409);

    // Double-check availability
    $conflict = $pdo->prepare("
        SELECT id FROM reservations
        WHERE room_id = ?
          AND status NOT IN ('cancelled','checked_out')
          AND check_in_date  < ?
          AND check_out_date > ?
    ");
    $conflict->execute([$roomId, $checkOut, $checkIn]);
    if ($conflict->fetch()) jsonResponse(['error' => 'Room is not available for those dates.'], 409);

    // Resolve price
    $nights = (int)(new DateTime($checkIn))->diff(new DateTime($checkOut))->days;
    $pricing = $pdo->prepare("
        SELECT price_per_night FROM room_pricing
        WHERE room_type_id = ? AND start_date <= ? AND end_date >= ?
        ORDER BY start_date DESC LIMIT 1
    ");
    $pricing->execute([$room['type_id'], $checkIn, $checkOut]);
    $priceRow = $pricing->fetch();
    if (!$priceRow) jsonResponse(['error' => 'No pricing configured for this room type and dates.'], 409);
    $totalPrice = round((float)$priceRow['price_per_night'] * $nights, 2);

    // Upsert guest
    $guestStmt = $pdo->prepare('SELECT id FROM guests WHERE email = ?');
    $guestStmt->execute([clean($data['guest_email'])]);
    $guest = $guestStmt->fetch();

    if ($guest) {
        $guestId = $guest['id'];
        $pdo->prepare('UPDATE guests SET full_name=?, phone=?, id_number=? WHERE id=?')
            ->execute([
                clean($data['guest_name']),
                clean($data['guest_phone'] ?? ''),
                clean($data['guest_id_number'] ?? ''),
                $guestId
            ]);
    } else {
        $pdo->prepare('INSERT INTO guests (full_name, email, phone, id_number) VALUES (?,?,?,?)')
            ->execute([
                clean($data['guest_name']),
                clean($data['guest_email']),
                clean($data['guest_phone'] ?? ''),
                clean($data['guest_id_number'] ?? ''),
            ]);
        $guestId = (int)$pdo->lastInsertId();
    }

    // Create reservation
    $pdo->prepare("
        INSERT INTO reservations (guest_id, room_id, check_in_date, check_out_date, total_price, special_requests, status)
        VALUES (?, ?, ?, ?, ?, ?, 'pending')
    ")->execute([
        $guestId, $roomId, $checkIn, $checkOut, $totalPrice,
        clean($data['special_requests'] ?? '')
    ]);
    $reservationId = (int)$pdo->lastInsertId();

    jsonResponse([
        'message'        => 'Reservation created. Awaiting confirmation.',
        'reservation_id' => $reservationId,
        'total_price'    => $totalPrice,
        'nights'         => $nights,
        'status'         => 'pending',
    ], 201);
}

// ── CONFIRM / CANCEL ──────────────────────────────────────
if ($method === 'PATCH' && $id && in_array($action, ['confirm', 'cancel'])) {
    requireRole(['admin', 'manager', 'staff']);

    $stmt = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
    $stmt->execute([$id]);
    $res = $stmt->fetch();
    if (!$res) jsonResponse(['error' => 'Reservation not found.'], 404);

    if ($action === 'confirm') {
        if ($res['status'] !== 'pending') {
            jsonResponse(['error' => "Cannot confirm a reservation with status '{$res['status']}'."], 409);
        }
        $pdo->prepare("UPDATE reservations SET status='confirmed' WHERE id=?")->execute([$id]);
        // Mark room as reserved
        $pdo->prepare("UPDATE rooms SET status='reserved' WHERE id=?")->execute([$res['room_id']]);
        jsonResponse(['message' => 'Reservation confirmed.', 'reservation_id' => $id]);
    }

    if ($action === 'cancel') {
        if (in_array($res['status'], ['checked_in', 'checked_out'])) {
            jsonResponse(['error' => "Cannot cancel a reservation that is already {$res['status']}."], 409);
        }
        $pdo->prepare("UPDATE reservations SET status='cancelled' WHERE id=?")->execute([$id]);
        $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$res['room_id']]);
        jsonResponse(['message' => 'Reservation cancelled.', 'reservation_id' => $id]);
    }
}

jsonResponse(['error' => 'Method or action not allowed.'], 405);
