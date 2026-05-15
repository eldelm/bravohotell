<?php
// ============================================================
// config/helpers.php  –  shared utilities
// ============================================================

/**
 * Send a JSON response and exit.
 */
function jsonResponse(mixed $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Return only selected keys from an array.
 */
function pick(array $arr, array $keys): array {
    return array_intersect_key($arr, array_flip($keys));
}

/**
 * Validate that required POST/GET fields are present.
 * Returns an array of missing field names.
 */
function missingFields(array $data, array $required): array {
    $missing = [];
    foreach ($required as $field) {
        if (!isset($data[$field]) || trim((string)$data[$field]) === '') {
            $missing[] = $field;
        }
    }
    return $missing;
}

/**
 * Sanitise a string input.
 */
function clean(string $value): string {
    return htmlspecialchars(strip_tags(trim($value)), ENT_QUOTES, 'UTF-8');
}

/**
 * Check that a date string is valid (YYYY-MM-DD).
 */
function isValidDate(string $date): bool {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

/**
 * Start a session and return whether the logged-in user has one of the given roles.
 */
function requireRole(array $roles = ['admin', 'manager', 'staff']): array {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['user'])) {
        jsonResponse(['error' => 'Unauthorized – please log in.'], 401);
    }
    if (!in_array($_SESSION['user']['role'], $roles, true)) {
        jsonResponse(['error' => 'Forbidden – insufficient permissions.'], 403);
    }
    return $_SESSION['user'];
}
