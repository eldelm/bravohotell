-- ============================================================
-- Hotel Management System - Database Schema
-- ============================================================

CREATE DATABASE IF NOT EXISTS hotel_management;
USE hotel_management;

-- ============================================================
-- ROOM TYPES
-- ============================================================
CREATE TABLE room_types (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,           -- e.g. Standard, Deluxe, Suite
    description TEXT,
    capacity    INT NOT NULL DEFAULT 2,
    amenities   TEXT,                            -- comma-separated list
    image_url   VARCHAR(255),
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ============================================================
-- ROOMS
-- ============================================================
CREATE TABLE rooms (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    room_number  VARCHAR(10) NOT NULL UNIQUE,
    room_type_id INT NOT NULL,
    floor        INT NOT NULL DEFAULT 1,
    status       ENUM('available','occupied','maintenance','reserved') DEFAULT 'available',
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE RESTRICT
);

-- ============================================================
-- PRICING  (allows per-date-range pricing)
-- ============================================================
CREATE TABLE room_pricing (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    room_type_id INT NOT NULL,
    price_per_night DECIMAL(10,2) NOT NULL,
    start_date   DATE NOT NULL,
    end_date     DATE NOT NULL,
    label        VARCHAR(100),                   -- e.g. "Summer Rate", "Weekend"
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (room_type_id) REFERENCES room_types(id) ON DELETE CASCADE,
    CHECK (end_date >= start_date)
);

-- ============================================================
-- GUESTS
-- ============================================================
CREATE TABLE guests (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    full_name    VARCHAR(150) NOT NULL,
    email        VARCHAR(150) NOT NULL UNIQUE,
    phone        VARCHAR(30),
    id_number    VARCHAR(50),                    -- passport / national ID
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ============================================================
-- RESERVATIONS
-- ============================================================
CREATE TABLE reservations (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    guest_id        INT NOT NULL,
    room_id         INT NOT NULL,
    check_in_date   DATE NOT NULL,
    check_out_date  DATE NOT NULL,
    total_price     DECIMAL(10,2) NOT NULL,
    status          ENUM('pending','confirmed','checked_in','checked_out','cancelled') DEFAULT 'pending',
    special_requests TEXT,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (guest_id) REFERENCES guests(id) ON DELETE RESTRICT,
    FOREIGN KEY (room_id)  REFERENCES rooms(id)  ON DELETE RESTRICT,
    CHECK (check_out_date > check_in_date)
);

-- ============================================================
-- CHECK-IN / CHECK-OUT LOG
-- ============================================================
CREATE TABLE checkin_checkout_log (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT NOT NULL,
    action         ENUM('check_in','check_out') NOT NULL,
    action_time    DATETIME DEFAULT CURRENT_TIMESTAMP,
    performed_by   VARCHAR(100),                 -- manager/staff name
    notes          TEXT,
    FOREIGN KEY (reservation_id) REFERENCES reservations(id) ON DELETE CASCADE
);

-- ============================================================
-- MANAGER / STAFF USERS
-- ============================================================
CREATE TABLE users (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    username     VARCHAR(80) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name    VARCHAR(150),
    role         ENUM('admin','manager','staff') DEFAULT 'staff',
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ============================================================
-- SEED DATA
-- ============================================================

INSERT INTO room_types (name, description, capacity, amenities) VALUES
('Standard',  'Comfortable room with basic amenities',                    2, 'WiFi,TV,Air Conditioning'),
('Deluxe',    'Spacious room with city view and premium amenities',        2, 'WiFi,TV,Mini Bar,Air Conditioning,Balcony'),
('Suite',     'Luxury suite with separate living area and ocean view',     4, 'WiFi,TV,Mini Bar,Jacuzzi,Air Conditioning,Balcony,Living Room'),
('Family',    'Large room ideal for families with children',               5, 'WiFi,TV,Air Conditioning,Extra Beds,Kitchenette');

INSERT INTO rooms (room_number, room_type_id, floor) VALUES
('101', 1, 1), ('102', 1, 1), ('103', 1, 1),
('201', 2, 2), ('202', 2, 2),
('301', 3, 3),
('401', 4, 4), ('402', 4, 4);

-- Base pricing (fallback date range covers several years)
INSERT INTO room_pricing (room_type_id, price_per_night, start_date, end_date, label) VALUES
(1, 80.00,  '2024-01-01', '2026-12-31', 'Standard Rate'),
(2, 130.00, '2024-01-01', '2026-12-31', 'Standard Rate'),
(3, 250.00, '2024-01-01', '2026-12-31', 'Standard Rate'),
(4, 180.00, '2024-01-01', '2026-12-31', 'Standard Rate');

-- Peak-season pricing
INSERT INTO room_pricing (room_type_id, price_per_night, start_date, end_date, label) VALUES
(1, 110.00, '2025-07-01', '2025-08-31', 'Summer Peak'),
(2, 175.00, '2025-07-01', '2025-08-31', 'Summer Peak'),
(3, 320.00, '2025-07-01', '2025-08-31', 'Summer Peak'),
(4, 230.00, '2025-07-01', '2025-08-31', 'Summer Peak');

INSERT INTO users (username, password_hash, full_name, role) VALUES
-- password: admin123  (bcrypt)
('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Admin User', 'admin'),
('manager1', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Jane Smith', 'manager');
