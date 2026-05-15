<?php
// ============================================================
// api/room_types.php  –  CRUD for Room Types
// ============================================================
// GET    /api/room_types.php          – list all
// GET    /api/room_types.php?id=1     – get one
// POST   /api/room_types.php          – create  (manager+)
// PUT    /api/room_types.php?id=1     – update  (manager+)
// DELETE /api/room_types.php?id=1     – delete  (admin only)
// ============================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/helpers.php';

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;
$pdo    = getDB();

// ── LIST / GET ONE ────────────────────────────────────────
if ($method === 'GET') {
    if ($id) {
        $stmt = $pdo->prepare('SELECT * FROM room_types WHERE id = ?');
        $stmt->execute([$id]);
        $type = $stmt->fetch();
        if (!$type) jsonResponse(['error' => 'Room type not found.'], 404);
        jsonResponse($type);
    }

    $types = $pdo->query('SELECT * FROM room_types ORDER BY name')->fetchAll();
    jsonResponse($types);
}

// ── CREATE ────────────────────────────────────────────────
if ($method === 'POST') {
    requireRole(['admin', 'manager']);
    $data    = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $missing = missingFields($data, ['name', 'capacity']);
    if ($missing) jsonResponse(['error' => 'Missing: ' . implode(', ', $missing)], 422);

    $stmt = $pdo->prepare(
        'INSERT INTO room_types (name, description, capacity, amenities, image_url)
         VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        clean($data['name']),
        clean($data['description'] ?? ''),
        (int)$data['capacity'],
        clean($data['amenities'] ?? ''),
        clean($data['image_url'] ?? ''),
    ]);

    jsonResponse(['message' => 'Room type created.', 'id' => (int)$pdo->lastInsertId()], 201);
}

// ── UPDATE ────────────────────────────────────────────────
if ($method === 'PUT') {
    requireRole(['admin', 'manager']);
    if (!$id) jsonResponse(['error' => 'ID required.'], 422);

    $data = json_decode(file_get_contents('php://input'), true) ?? [];

    $fields = [];
    $params = [];
    foreach (['name','description','capacity','amenities','image_url'] as $col) {
        if (isset($data[$col])) {
            $fields[] = "$col = ?";
            $params[] = $col === 'capacity' ? (int)$data[$col] : clean($data[$col]);
        }
    }
    if (!$fields) jsonResponse(['error' => 'Nothing to update.'], 422);

    $params[] = $id;
    $pdo->prepare('UPDATE room_types SET ' . implode(', ', $fields) . ' WHERE id = ?')
        ->execute($params);

    jsonResponse(['message' => 'Room type updated.']);
}

// ── DELETE ────────────────────────────────────────────────
if ($method === 'DELETE') {
    requireRole(['admin']);
    if (!$id) jsonResponse(['error' => 'ID required.'], 422);

    $pdo->prepare('DELETE FROM room_types WHERE id = ?')->execute([$id]);
    jsonResponse(['message' => 'Room type deleted.']);
}

jsonResponse(['error' => 'Method not allowed.'], 405);
