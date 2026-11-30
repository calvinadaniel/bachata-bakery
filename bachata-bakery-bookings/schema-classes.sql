-- =============================================================
-- Bachata Bakery — Cookie class bookings (additive)
-- schema-classes.sql
--
-- Run on a database that already has schema.sql (preorder tables).
-- Safe to re-run: uses IF NOT EXISTS.
-- =============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS classes (
    id            INT UNSIGNED      AUTO_INCREMENT PRIMARY KEY,
    slug          VARCHAR(80)       NOT NULL UNIQUE,
    title         VARCHAR(160)      NOT NULL,
    subtitle      VARCHAR(255)      DEFAULT NULL,
    venue         VARCHAR(255)      NOT NULL,
    starts_at     DATETIME          NOT NULL,
    ends_at       DATETIME          NOT NULL,
    age_policy    VARCHAR(120)      DEFAULT NULL,
    capacity      SMALLINT UNSIGNED NOT NULL,
    seats_sold    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status        ENUM('draft','open','closed','sold_out') NOT NULL DEFAULT 'draft',
    description   TEXT              DEFAULT NULL,
    created_at    DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_status_starts (status, starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_price_tiers (
    id            INT UNSIGNED      AUTO_INCREMENT PRIMARY KEY,
    class_id      INT UNSIGNED      NOT NULL,
    code          VARCHAR(40)       NOT NULL,
    label         VARCHAR(80)       NOT NULL,
    price_cents   INT UNSIGNED      NOT NULL,
    sort_order    SMALLINT UNSIGNED NOT NULL DEFAULT 0,

    UNIQUE KEY uq_class_tier (class_id, code),
    CONSTRAINT fk_tier_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_addons (
    id            INT UNSIGNED      AUTO_INCREMENT PRIMARY KEY,
    class_id      INT UNSIGNED      NOT NULL,
    code          VARCHAR(40)       NOT NULL,
    label         VARCHAR(120)      NOT NULL,
    price_cents   INT UNSIGNED      NOT NULL,
    max_qty       SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    sort_order    SMALLINT UNSIGNED NOT NULL DEFAULT 0,

    UNIQUE KEY uq_class_addon (class_id, code),
    CONSTRAINT fk_addon_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_bookings (
    id                INT UNSIGNED      AUTO_INCREMENT PRIMARY KEY,
    booking_ref       VARCHAR(20)       NOT NULL UNIQUE,
    class_id          INT UNSIGNED      NOT NULL,
    customer_name     VARCHAR(120)      NOT NULL,
    customer_email    VARCHAR(180)      NOT NULL,
    customer_phone    VARCHAR(20)       DEFAULT NULL,
    seats_total       SMALLINT UNSIGNED NOT NULL,
    seats_json        TEXT              NOT NULL,
    addons_json       TEXT              DEFAULT NULL,
    summary           VARCHAR(255)      DEFAULT NULL,
    amount_cents      INT UNSIGNED      NOT NULL,
    payment_status    ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
    square_order_id   VARCHAR(80)       DEFAULT NULL,
    square_payment_id VARCHAR(80)       DEFAULT NULL,
    special_notes     TEXT              DEFAULT NULL,
    created_at        DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_class_status (class_id, payment_status),
    INDEX idx_email (customer_email),
    CONSTRAINT fk_booking_class FOREIGN KEY (class_id) REFERENCES classes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
