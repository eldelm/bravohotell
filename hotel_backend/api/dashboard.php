<?php
// GET /api/dashboard.php
require_once __DIR__ . '/../config/helpers.php';

$db = getDB();

// Ümumi statistika
$stats = [];

$stats['total_rooms'] = (int)$db->query("SELECT COUNT(*) FROM rooms")->fetchColumn();
$stats['occupied']    = (int)$db->query("SELECT COUNT(*) FROM rooms WHERE status='occupied'")->fetchColumn();
$stats['available']   = (int)$db->query("SELECT COUNT(*) FROM rooms WHERE status='available'")->fetchColumn();
$stats['reserved']    = (int)$db->query("SELECT COUNT(*) FROM rooms WHERE status='reserved'")->fetchColumn();
$stats['occupancy_rate'] = $stats['total_rooms']
    ? round(($stats['occupied'] + $stats['reserved']) / $stats['total_rooms'] * 100, 1)
    : 0;

// Bu ayki gəlir
$stats['monthly_revenue'] = (float)$db->query("
    SELECT COALESCE(SUM(total_price),0) FROM reservations
    WHERE status IN ('confirmed','checked_in','checked_out')
      AND MONTH(check_in_date) = MONTH(CURDATE())
      AND YEAR(check_in_date)  = YEAR(CURDATE())
")->fetchColumn();

// Bugün giriş / çıxış
$stats['checkins_today']  = (int)$db->query("
    SELECT COUNT(*) FROM reservations
    WHERE check_in_date = CURDATE() AND status IN ('confirmed','checked_in')
")->fetchColumn();
$stats['checkouts_today'] = (int)$db->query("
    SELECT COUNT(*) FROM reservations
    WHERE check_out_date = CURDATE() AND status IN ('checked_in','checked_out')
")->fetchColumn();

// Son 6 ay gəlir
$monthly = $db->query("
    SELECT DATE_FORMAT(check_in_date,'%Y-%m') AS month,
           SUM(total_price) AS revenue,
           COUNT(*) AS reservations
    FROM reservations
    WHERE status IN ('confirmed','checked_in','checked_out')
      AND check_in_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
    GROUP BY month ORDER BY month
")->fetchAll();

// Otaq növünə görə dolulma
$by_type = $db->query("
    SELECT rt.name,
           COUNT(r.id) AS total,
           SUM(r.status IN ('occupied','reserved')) AS occupied
    FROM room_types rt
    LEFT JOIN rooms r ON r.room_type_id = rt.id
    GROUP BY rt.id, rt.name
")->fetchAll();

// Son 10 rezervasiya
$recent = $db->query("
    SELECT res.id, res.check_in_date, res.check_out_date,
           res.total_price, res.status,
           g.full_name, g.phone,
           r.room_number, rt.name AS room_type
    FROM reservations res
    JOIN guests g    ON g.id = res.guest_id
    JOIN rooms r     ON r.id = res.room_id
    JOIN room_types rt ON rt.id = r.room_type_id
    ORDER BY res.created_at DESC
    LIMIT 10
")->fetchAll();

respond([
    'stats'          => $stats,
    'monthly_revenue'=> $monthly,
    'by_room_type'   => $by_type,
    'recent'         => $recent,
]);
