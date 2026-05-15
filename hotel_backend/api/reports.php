<?php
// ============================================================
// api/reports.php  –  Manager Dashboard Reports
// ============================================================
// All endpoints require manager or admin role.
//
// GET /api/reports.php?report=summary
//       Overall hotel snapshot (occupancy, revenue, counts)
//
// GET /api/reports.php?report=occupancy&from=YYYY-MM-DD&to=YYYY-MM-DD
//       Day-by-day occupancy rate in a date range
//
// GET /api/reports.php?report=revenue&from=YYYY-MM-DD&to=YYYY-MM-DD
//       Revenue breakdown (by month or by room type)
//
// GET /api/reports.php?report=reservations_by_status
//       Count of reservations grouped by status
//
// GET /api/reports.php?report=top_room_types&from=YYYY-MM-DD&to=YYYY-MM-DD
//       Most booked room types in a period
//
// GET /api/reports.php?report=checkins_today
//       Reservations checking in or out today
// ============================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Method not allowed.'], 405);
}

requireRole(['admin', 'manager']);

$pdo    = getDB();
$report = $_GET['report'] ?? '';
$from   = $_GET['from']   ?? date('Y-m-01');           // default: first of month
$to     = $_GET['to']     ?? date('Y-m-t');            // default: last of month

// ── SUMMARY ───────────────────────────────────────────────
if ($report === 'summary') {
    $today = date('Y-m-d');

    // Total rooms
    $totalRooms = (int)$pdo->query('SELECT COUNT(*) FROM rooms')->fetchColumn();

    // Currently occupied
    $occupied = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='occupied'")->fetchColumn();

    // Available right now
    $available = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='available'")->fetchColumn();

    // Under maintenance
    $maintenance = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='maintenance'")->fetchColumn();

    // Occupancy rate today
    $occupancyRate = $totalRooms > 0 ? round($occupied / $totalRooms * 100, 1) : 0;

    // Revenue this month
    $revenueMonth = $pdo->prepare("
        SELECT COALESCE(SUM(total_price), 0)
        FROM reservations
        WHERE status IN ('confirmed','checked_in','checked_out')
          AND check_in_date >= ?  AND check_in_date <= ?
    ");
    $revenueMonth->execute([date('Y-m-01'), $today]);
    $revenueMonthTotal = (float)$revenueMonth->fetchColumn();

    // Total reservations this month
    $resThisMonth = $pdo->prepare("
        SELECT COUNT(*) FROM reservations
        WHERE check_in_date >= ? AND check_in_date <= ?
    ");
    $resThisMonth->execute([date('Y-m-01'), $today]);
    $resCount = (int)$resThisMonth->fetchColumn();

    // Pending confirmations
    $pending = (int)$pdo->query("SELECT COUNT(*) FROM reservations WHERE status='pending'")->fetchColumn();

    // Guests checked in right now
    $checkedIn = (int)$pdo->query("SELECT COUNT(*) FROM reservations WHERE status='checked_in'")->fetchColumn();

    jsonResponse([
        'report'          => 'summary',
        'as_of'           => $today,
        'total_rooms'     => $totalRooms,
        'occupied'        => $occupied,
        'available'       => $available,
        'maintenance'     => $maintenance,
        'occupancy_rate_pct' => $occupancyRate,
        'revenue_this_month' => $revenueMonthTotal,
        'reservations_this_month' => $resCount,
        'pending_confirmations'   => $pending,
        'guests_checked_in_now'   => $checkedIn,
    ]);
}

// ── OCCUPANCY (day-by-day) ────────────────────────────────
if ($report === 'occupancy') {
    if (!isValidDate($from) || !isValidDate($to)) {
        jsonResponse(['error' => 'Invalid date format.'], 422);
    }

    $totalRooms = (int)$pdo->query('SELECT COUNT(*) FROM rooms WHERE status != "maintenance"')->fetchColumn();

    // For each day in range, count how many rooms had an active reservation
    $stmt = $pdo->prepare("
        SELECT DATE(d.day) AS day,
               COUNT(DISTINCT res.room_id) AS rooms_occupied
        FROM (
            SELECT DATE_ADD(?, INTERVAL seq.n DAY) AS day
            FROM (
                SELECT a.N + b.N * 10 + c.N * 100 AS n
                FROM
                    (SELECT 0 AS N UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4
                     UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a,
                    (SELECT 0 AS N UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4
                     UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b,
                    (SELECT 0 AS N UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4
                     UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) c
            ) seq
            WHERE DATE_ADD(?, INTERVAL seq.n DAY) <= ?
        ) d
        LEFT JOIN reservations res
            ON  res.status NOT IN ('cancelled')
            AND res.check_in_date  <= d.day
            AND res.check_out_date >  d.day
        GROUP BY d.day
        ORDER BY d.day
    ");
    $stmt->execute([$from, $from, $to]);
    $rows = $stmt->fetchAll();

    $data = array_map(fn($r) => [
        'date'           => $r['day'],
        'rooms_occupied' => (int)$r['rooms_occupied'],
        'total_rooms'    => $totalRooms,
        'occupancy_pct'  => $totalRooms > 0
            ? round((int)$r['rooms_occupied'] / $totalRooms * 100, 1)
            : 0,
    ], $rows);

    jsonResponse(['report' => 'occupancy', 'from' => $from, 'to' => $to, 'data' => $data]);
}

// ── REVENUE ───────────────────────────────────────────────
if ($report === 'revenue') {
    if (!isValidDate($from) || !isValidDate($to)) {
        jsonResponse(['error' => 'Invalid date format.'], 422);
    }

    // By month
    $byMonth = $pdo->prepare("
        SELECT DATE_FORMAT(check_in_date,'%Y-%m') AS month,
               COUNT(*)                           AS reservations,
               SUM(total_price)                   AS revenue
        FROM reservations
        WHERE status NOT IN ('cancelled','pending')
          AND check_in_date BETWEEN ? AND ?
        GROUP BY month ORDER BY month
    ");
    $byMonth->execute([$from, $to]);

    // By room type
    $byType = $pdo->prepare("
        SELECT rt.name AS room_type,
               COUNT(res.id)      AS reservations,
               SUM(res.total_price) AS revenue
        FROM reservations res
        JOIN rooms r      ON r.id  = res.room_id
        JOIN room_types rt ON rt.id = r.room_type_id
        WHERE res.status NOT IN ('cancelled','pending')
          AND res.check_in_date BETWEEN ? AND ?
        GROUP BY rt.name ORDER BY revenue DESC
    ");
    $byType->execute([$from, $to]);

    // Total
    $total = $pdo->prepare("
        SELECT COALESCE(SUM(total_price),0)
        FROM reservations
        WHERE status NOT IN ('cancelled','pending')
          AND check_in_date BETWEEN ? AND ?
    ");
    $total->execute([$from, $to]);

    jsonResponse([
        'report'        => 'revenue',
        'from'          => $from,
        'to'            => $to,
        'total_revenue' => (float)$total->fetchColumn(),
        'by_month'      => $byMonth->fetchAll(),
        'by_room_type'  => $byType->fetchAll(),
    ]);
}

// ── RESERVATIONS BY STATUS ────────────────────────────────
if ($report === 'reservations_by_status') {
    $rows = $pdo->query("
        SELECT status, COUNT(*) AS count
        FROM reservations
        GROUP BY status ORDER BY FIELD(status,'pending','confirmed','checked_in','checked_out','cancelled')
    ")->fetchAll();
    jsonResponse(['report' => 'reservations_by_status', 'data' => $rows]);
}

// ── TOP ROOM TYPES ────────────────────────────────────────
if ($report === 'top_room_types') {
    if (!isValidDate($from) || !isValidDate($to)) {
        jsonResponse(['error' => 'Invalid date format.'], 422);
    }
    $stmt = $pdo->prepare("
        SELECT rt.name AS room_type,
               COUNT(res.id)        AS bookings,
               SUM(res.total_price) AS total_revenue,
               AVG(DATEDIFF(res.check_out_date, res.check_in_date)) AS avg_nights
        FROM reservations res
        JOIN rooms r       ON r.id   = res.room_id
        JOIN room_types rt ON rt.id  = r.room_type_id
        WHERE res.status NOT IN ('cancelled')
          AND res.check_in_date BETWEEN ? AND ?
        GROUP BY rt.name ORDER BY bookings DESC
    ");
    $stmt->execute([$from, $to]);
    jsonResponse(['report' => 'top_room_types', 'from' => $from, 'to' => $to, 'data' => $stmt->fetchAll()]);
}

// ── CHECK-INS / CHECK-OUTS TODAY ─────────────────────────
if ($report === 'checkins_today') {
    $today = date('Y-m-d');

    $arriving = $pdo->prepare("
        SELECT res.id, res.check_in_date, res.check_out_date, res.status,
               g.full_name AS guest, r.room_number, rt.name AS room_type
        FROM reservations res
        JOIN guests g ON g.id = res.guest_id
        JOIN rooms r  ON r.id = res.room_id
        JOIN room_types rt ON rt.id = r.room_type_id
        WHERE res.check_in_date = ? AND res.status IN ('confirmed','checked_in')
        ORDER BY res.id
    ");
    $arriving->execute([$today]);

    $departing = $pdo->prepare("
        SELECT res.id, res.check_in_date, res.check_out_date, res.status,
               g.full_name AS guest, r.room_number, rt.name AS room_type
        FROM reservations res
        JOIN guests g ON g.id = res.guest_id
        JOIN rooms r  ON r.id = res.room_id
        JOIN room_types rt ON rt.id = r.room_type_id
        WHERE res.check_out_date = ? AND res.status = 'checked_in'
        ORDER BY res.id
    ");
    $departing->execute([$today]);

    jsonResponse([
        'report'    => 'checkins_today',
        'date'      => $today,
        'arriving'  => $arriving->fetchAll(),
        'departing' => $departing->fetchAll(),
    ]);
}

jsonResponse(['error' => "Unknown report type '$report'. Valid: summary, occupancy, revenue, reservations_by_status, top_room_types, checkins_today."], 400);
