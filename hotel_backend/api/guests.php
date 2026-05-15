<?php
// GET /api/guests.php?status=checked_in   — filter by status
// GET /api/guests.php                     — all active
require_once __DIR__ . '/../config/helpers.php';

$db     = getDB();
$status = $_GET['status'] ?? null;

$sql = "
    SELECT res.id AS reservation_id,
           res.check_in_date, res.check_out_date,
           res.total_price, res.status, res.special_requests,
           g.id AS guest_id, g.full_name, g.email, g.phone,
           r.room_number, rt.name AS room_type
    FROM reservations res
    JOIN guests g    ON g.id = res.guest_id
    JOIN rooms r     ON r.id = res.room_id
    JOIN room_types rt ON rt.id = r.room_type_id
    WHERE res.status != 'cancelled'
";
$params = [];
if ($status) {
    $sql .= " AND res.status = ?";
    $params[] = $status;
}
$sql .= " ORDER BY res.check_in_date DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
respond($stmt->fetchAll());
