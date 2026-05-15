<?php
// ============================================================
// api/availability.php  –  Availability & Pricing
// ============================================================
// GET /api/availability.php
//       ?check_in=YYYY-MM-DD
//       &check_out=YYYY-MM-DD
//       [&room_type_id=2]        (optional filter)
//
// Returns available rooms with computed price for the date range.
// Price is resolved from room_pricing by finding the MOST SPECIFIC
// (latest-starting) pricing period that overlaps the requested range.
// ============================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => 'Method not allowed.'], 405);
}

// ── Validate inputs ───────────────────────────────────────
$checkIn  = $_GET['check_in']  ?? '';
$checkOut = $_GET['check_out'] ?? '';
$typeId   = isset($_GET['room_type_id']) ? (int)$_GET['room_type_id'] : null;

if (!$checkIn || !$checkOut) {
    jsonResponse(['error' => 'check_in and check_out are required (YYYY-MM-DD).'], 422);
}
if (!isValidDate($checkIn) || !isValidDate($checkOut)) {
    jsonResponse(['error' => 'Invalid date format. Use YYYY-MM-DD.'], 422);
}
if ($checkIn >= $checkOut) {
    jsonResponse(['error' => 'check_out must be after check_in.'], 422);
}

$pdo   = getDB();
$nights = (int)(new DateTime($checkIn))->diff(new DateTime($checkOut))->days;

// ── Find rooms NOT reserved/occupied in the date range ────
$typeSql = $typeId ? 'AND r.room_type_id = :type_id' : '';

$sql = "
    SELECT
        r.id            AS room_id,
        r.room_number,
        r.floor,
        r.status        AS current_status,
        rt.id           AS type_id,
        rt.name         AS type_name,
        rt.description,
        rt.capacity,
        rt.amenities
    FROM rooms r
    JOIN room_types rt ON rt.id = r.room_type_id
    WHERE r.status NOT IN ('maintenance')
      $typeSql
      AND r.id NOT IN (
          SELECT room_id FROM reservations
          WHERE status NOT IN ('cancelled', 'checked_out')
            AND check_in_date  < :check_out
            AND check_out_date > :check_in
      )
    ORDER BY rt.name, r.room_number
";

$stmt = $pdo->prepare($sql);
$stmt->bindValue(':check_in',  $checkIn);
$stmt->bindValue(':check_out', $checkOut);
if ($typeId) $stmt->bindValue(':type_id', $typeId, PDO::PARAM_INT);
$stmt->execute();
$rooms = $stmt->fetchAll();

// ── Resolve price per night for each room type ────────────
// Strategy: pick the pricing row with the latest start_date that
// overlaps the requested date range (most-specific wins).
$priceCache = [];

function getPriceForType(PDO $pdo, int $typeId, string $checkIn, string $checkOut): ?array {
    global $priceCache;
    $key = "$typeId|$checkIn|$checkOut";
    if (isset($priceCache[$key])) return $priceCache[$key];

    $stmt = $pdo->prepare("
        SELECT price_per_night, label
        FROM room_pricing
        WHERE room_type_id = ?
          AND start_date <= ?
          AND end_date   >= ?
        ORDER BY start_date DESC
        LIMIT 1
    ");
    $stmt->execute([$typeId, $checkIn, $checkOut]);
    $row = $stmt->fetch() ?: null;
    $priceCache[$key] = $row;
    return $row;
}

// ── Build response ────────────────────────────────────────
$result = [];
foreach ($rooms as $room) {
    $pricing = getPriceForType($pdo, $room['type_id'], $checkIn, $checkOut);

    $pricePerNight = $pricing ? (float)$pricing['price_per_night'] : null;
    $totalPrice    = $pricePerNight !== null ? round($pricePerNight * $nights, 2) : null;

    $result[] = [
        'room_id'         => $room['room_id'],
        'room_number'     => $room['room_number'],
        'floor'           => $room['floor'],
        'room_type_id'    => $room['type_id'],
        'room_type_name'  => $room['type_name'],
        'description'     => $room['description'],
        'capacity'        => $room['capacity'],
        'amenities'       => array_map('trim', explode(',', $room['amenities'])),
        'price_per_night' => $pricePerNight,
        'pricing_label'   => $pricing['label'] ?? null,
        'nights'          => $nights,
        'total_price'     => $totalPrice,
        'currency'        => 'USD',
    ];
}

jsonResponse([
    'check_in'   => $checkIn,
    'check_out'  => $checkOut,
    'nights'     => $nights,
    'available'  => count($result),
    'rooms'      => $result,
]);
