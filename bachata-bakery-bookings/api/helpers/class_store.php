<?php
/**
 * api/helpers/class_store.php
 *
 * Seat reservations for cookie-class checkout (mirrors preorder reserve/fail/paid).
 */

declare(strict_types=1);

require_once __DIR__ . '/class_catalog.php';
require_once __DIR__ . '/store.php'; // CheckoutRejected, rate limit helpers

/**
 * Lock class row, check capacity, insert pending booking, increment seats_sold.
 * Returns class_bookings.id. Throws CheckoutRejected.
 */
function reserveClassBooking(PDO $pdo, string $ref, array $booking): int
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, title, capacity, seats_sold, status FROM classes WHERE id = ? FOR UPDATE'
        );
        $stmt->execute([$booking['class_id']]);
        $class = $stmt->fetch();

        if ($class === false) {
            throw new CheckoutRejected('invalid_input', 'Class not found.', 422);
        }
        if ($class['status'] !== 'open') {
            throw new CheckoutRejected(
                $class['status'] === 'sold_out' ? 'sold_out' : 'form_closed',
                $class['status'] === 'sold_out'
                    ? 'This class is sold out.'
                    : 'This class is not open for booking.',
                $class['status'] === 'sold_out' ? 409 : 403
            );
        }

        $left = (int) $class['capacity'] - (int) $class['seats_sold'];
        $need = (int) $booking['seats_total'];
        if ($need > $left) {
            throw new CheckoutRejected(
                'sold_out',
                $left > 0
                    ? "Only {$left} seat" . ($left === 1 ? '' : 's') . ' left for this class.'
                    : 'This class is sold out.',
                409
            );
        }

        $c = $booking['contact'];
        $summaryParts = array_map(
            static fn(array $l) => "{$l['qty']}× {$l['label']}",
            $booking['seats']
        );
        foreach ($booking['addons'] as $a) {
            $summaryParts[] = "{$a['qty']}× {$a['label']}";
        }
        $summary = implode(', ', $summaryParts);

        $pdo->prepare(
            'INSERT INTO class_bookings
               (booking_ref, class_id, customer_name, customer_email, customer_phone,
                seats_total, seats_json, addons_json, summary, amount_cents,
                payment_status, special_notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?)'
        )->execute([
            $ref,
            $booking['class_id'],
            "{$c['first']} {$c['last']}",
            $c['email'],
            $c['phone'],
            $need,
            json_encode($booking['seats'], JSON_UNESCAPED_UNICODE),
            json_encode($booking['addons'], JSON_UNESCAPED_UNICODE),
            mb_substr($summary, 0, 255),
            $booking['total_cents'],
            $booking['notes'] !== '' ? $booking['notes'] : null,
        ]);
        $bookingId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'UPDATE classes SET seats_sold = seats_sold + ? WHERE id = ?'
        )->execute([$need, $booking['class_id']]);

        $newSold = (int) $class['seats_sold'] + $need;
        if ($newSold >= (int) $class['capacity']) {
            $pdo->prepare("UPDATE classes SET status = 'sold_out' WHERE id = ? AND status = 'open'")
                ->execute([$booking['class_id']]);
        }

        $pdo->commit();
        return $bookingId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Keep a reserved booking pending while an ACH transfer clears. */
function recordClassBookingCharge(PDO $pdo, int $bookingId, string $squareOrderId, string $paymentId): void
{
    $pdo->prepare(
        "UPDATE class_bookings
            SET square_order_id = ?, square_payment_id = ?
          WHERE id = ? AND payment_status = 'pending'"
    )->execute([$squareOrderId, $paymentId, $bookingId]);
}

function markClassBookingPaid(PDO $pdo, int $bookingId, string $squareOrderId, string $paymentId): void
{
    try {
        $pdo->prepare(
            "UPDATE class_bookings
                SET payment_status = 'paid', square_order_id = ?, square_payment_id = ?
              WHERE id = ?"
        )->execute([$squareOrderId, $paymentId, $bookingId]);
    } catch (Throwable $e) {
        error_log("[bachata-bakery] CRITICAL: class payment {$paymentId} succeeded but booking #{$bookingId} update failed: " . $e->getMessage());
    }
}

function failClassBooking(PDO $pdo, int $bookingId, int $classId, int $seats, ?string $squareOrderId = null): void
{
    try {
        $pdo->beginTransaction();
        $pdo->prepare(
            "UPDATE class_bookings
                SET payment_status = 'failed', square_order_id = COALESCE(?, square_order_id)
              WHERE id = ?"
        )->execute([$squareOrderId, $bookingId]);

        $pdo->prepare(
            'UPDATE classes
                SET seats_sold = GREATEST(0, seats_sold - ?),
                    status = CASE
                      WHEN status = \'sold_out\' AND GREATEST(0, seats_sold - ?) < capacity THEN \'open\'
                      ELSE status
                    END
              WHERE id = ?'
        )->execute([$seats, $seats, $classId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[bachata-bakery] CRITICAL: releasing class seats for booking #{$bookingId} failed: " . $e->getMessage());
    }
}

function findClassBooking(PDO $pdo, string $bookingRef, string $paymentId): ?array
{
    if ($bookingRef !== '') {
        $stmt = $pdo->prepare(
            'SELECT id, booking_ref, class_id, seats_total, payment_status, square_payment_id,
                    customer_name, customer_email, amount_cents, summary
               FROM class_bookings WHERE booking_ref = ?'
        );
        $stmt->execute([$bookingRef]);
        $row = $stmt->fetch();
        if ($row !== false) {
            return $row;
        }
    }

    if ($paymentId !== '') {
        $stmt = $pdo->prepare(
            'SELECT id, booking_ref, class_id, seats_total, payment_status, square_payment_id,
                    customer_name, customer_email, amount_cents, summary
               FROM class_bookings WHERE square_payment_id = ?'
        );
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch();
        if ($row !== false) {
            return $row;
        }
    }

    return null;
}
