<?php
/**
 * api/helpers/class_checkout_lib.php
 *
 * Pure validation + Square body builders for cookie-class checkout.
 */

declare(strict_types=1);

require_once __DIR__ . '/checkout_lib.php'; // UUID_V4_PATTERN, contact helpers overlap

/**
 * @param array $class Public class payload (tiers/addons/capacity/status)
 * @return array{errors: string[], booking: ?array}
 */
function validateClassCheckout(mixed $body, array $class): array
{
    if (!is_array($body)) {
        return ['errors' => ['Request body must be a JSON object.'], 'booking' => null];
    }

    $errors = [];

    if (($body['agreed'] ?? false) !== true) {
        $errors[] = 'Please check I agree before you pay.';
    }

    $token = $body['token'] ?? null;
    if (!is_string($token) || $token === '' || strlen($token) > 512) {
        $errors[] = 'Payment token is missing.';
    }

    $key = $body['idempotency_key'] ?? null;
    if (!is_string($key) || preg_match(UUID_V4_PATTERN, $key) !== 1) {
        $errors[] = 'Invalid request key. Please refresh and try again.';
    }

    [$contact, $contactErrors] = validateContact($body['contact'] ?? null);
    array_push($errors, ...$contactErrors);

    if (($class['status'] ?? '') !== 'open') {
        $errors[] = 'This class is not open for booking.';
    }

    $tierMap = [];
    foreach ($class['tiers'] ?? [] as $t) {
        $tierMap[$t['code']] = $t;
    }
    $addonMap = [];
    foreach ($class['addons'] ?? [] as $a) {
        $addonMap[$a['code']] = $a;
    }

    $seatLines = [];
    $seatsTotal = 0;
    $rawSeats = $body['seats'] ?? null;
    if (!is_array($rawSeats) || $rawSeats === []) {
        $errors[] = 'Select at least one seat.';
    } else {
        foreach ($rawSeats as $code => $qty) {
            if (!is_string($code) || !isset($tierMap[$code])) {
                $errors[] = 'Unknown ticket type.';
                continue;
            }
            if (!is_int($qty) && !(is_string($qty) && ctype_digit($qty))) {
                $errors[] = 'Invalid seat quantity.';
                continue;
            }
            $qty = (int) $qty;
            if ($qty < 0 || $qty > 20) {
                $errors[] = 'Seat quantity is out of range.';
                continue;
            }
            if ($qty === 0) {
                continue;
            }
            $t = $tierMap[$code];
            $seatLines[] = [
                'code'        => $code,
                'label'       => $t['label'],
                'qty'         => $qty,
                'unit_cents'  => (int) $t['price_cents'],
                'line_cents'  => (int) $t['price_cents'] * $qty,
            ];
            $seatsTotal += $qty;
        }
        if ($seatsTotal < 1) {
            $errors[] = 'Select at least one seat.';
        }
        $remaining = (int) ($class['seats_remaining'] ?? 0);
        if ($seatsTotal > $remaining) {
            $errors[] = $remaining > 0
                ? "Only {$remaining} seat" . ($remaining === 1 ? '' : 's') . ' left for this class.'
                : 'This class is sold out.';
        }
    }

    $addonLines = [];
    $rawAddons = $body['addons'] ?? [];
    if ($rawAddons !== null && !is_array($rawAddons)) {
        $errors[] = 'Invalid add-ons.';
    } elseif (is_array($rawAddons)) {
        foreach ($rawAddons as $code => $qty) {
            if (!is_string($code) || !isset($addonMap[$code])) {
                $errors[] = 'Unknown add-on.';
                continue;
            }
            if (!is_int($qty) && !(is_string($qty) && ctype_digit($qty))) {
                $errors[] = 'Invalid add-on quantity.';
                continue;
            }
            $qty = (int) $qty;
            $max = (int) $addonMap[$code]['max_qty'];
            if ($qty < 0 || $qty > $max) {
                $errors[] = "Add-on quantity for {$addonMap[$code]['label']} must be 0–{$max}.";
                continue;
            }
            if ($qty === 0) {
                continue;
            }
            $a = $addonMap[$code];
            $addonLines[] = [
                'code'       => $code,
                'label'      => $a['label'],
                'qty'        => $qty,
                'unit_cents' => (int) $a['price_cents'],
                'line_cents' => (int) $a['price_cents'] * $qty,
            ];
        }
    }

    $notes = $body['notes'] ?? '';
    if (!is_string($notes)) {
        $errors[] = 'Invalid notes.';
        $notes = '';
    } else {
        $notes = trim($notes);
        if (mb_strlen($notes) > 1000) {
            $errors[] = 'Notes are too long.';
        }
    }

    $total = 0;
    foreach ($seatLines as $l) {
        $total += $l['line_cents'];
    }
    foreach ($addonLines as $l) {
        $total += $l['line_cents'];
    }

    if ($seatLines !== [] && ($body['amount_cents'] ?? null) !== $total) {
        $errors[] = 'Order total does not match. Please refresh and try again.';
    }

    if ($errors !== []) {
        return ['errors' => $errors, 'booking' => null];
    }

    $lines = [];
    foreach ($seatLines as $l) {
        $lines[] = [
            'name'       => $class['title'] . ' — ' . $l['label'],
            'qty'        => $l['qty'],
            'unit_cents' => $l['unit_cents'],
            'line_cents' => $l['line_cents'],
            'kind'       => 'seat',
            'code'       => $l['code'],
            'label'      => $l['label'],
        ];
    }
    foreach ($addonLines as $l) {
        $lines[] = [
            'name'       => $l['label'],
            'qty'        => $l['qty'],
            'unit_cents' => $l['unit_cents'],
            'line_cents' => $l['line_cents'],
            'kind'       => 'addon',
            'code'       => $l['code'],
            'label'      => $l['label'],
        ];
    }

    return [
        'errors'  => [],
        'booking' => [
            'token'       => $token,
            'key'         => strtolower($key),
            'contact'     => $contact,
            'class_id'    => (int) $class['id'],
            'class_title' => $class['title'],
            'date_label'  => $class['date_label'],
            'time_label'  => $class['time_label'],
            'starts_at'   => $class['starts_at'],
            'venue'       => $class['venue'],
            'seats'       => $seatLines,
            'addons'      => $addonLines,
            'lines'       => $lines,
            'seats_total' => $seatsTotal,
            'total_cents' => $total,
            'notes'       => $notes,
        ],
    ];
}

/** BBC-YYYYMMDD-XXXX — distinct from preorder BB- refs for webhook routing. */
function makeClassBookingRef(DateTimeImmutable $now): string
{
    return 'BBC-' . $now->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
}

function buildClassOrderBody(array $booking, string $locationId, string $ref): array
{
    $c = $booking['contact'];
    $lineItems = array_map(
        static fn(array $line) => [
            'name'             => $line['name'],
            'quantity'         => (string) $line['qty'],
            'base_price_money' => ['amount' => $line['unit_cents'], 'currency' => 'USD'],
        ],
        $booking['lines']
    );

    $note = sprintf(
        '%s · %s · %s',
        $booking['class_title'],
        $booking['date_label'],
        $booking['venue']
    );

    return [
        'idempotency_key' => $booking['key'] . '-order',
        'order'           => [
            'location_id'  => $locationId,
            'reference_id' => $ref,
            'line_items'   => $lineItems,
            'fulfillments' => [[
                'type'   => 'PICKUP',
                'state'  => 'PROPOSED',
                'pickup_details' => [
                    'recipient' => [
                        'display_name'  => "{$c['first']} {$c['last']}",
                        'email_address' => $c['email'],
                        'phone_number'  => $c['phone'],
                    ],
                    'schedule_type' => 'SCHEDULED',
                    'pickup_at'     => $booking['starts_at'],
                    'note'          => mb_substr($note, 0, 500),
                ],
            ]],
        ],
    ];
}

function buildClassPaymentBody(array $booking, string $locationId, string $ref, string $squareOrderId): array
{
    $c = $booking['contact'];
    $note = sprintf(
        'Class: %s, %s — %s %s, %s',
        $booking['class_title'],
        $booking['date_label'],
        $c['first'],
        $c['last'],
        $c['phone']
    );

    return [
        'idempotency_key'     => $booking['key'] . '-pay',
        'source_id'           => $booking['token'],
        'amount_money'        => ['amount' => $booking['total_cents'], 'currency' => 'USD'],
        'order_id'            => $squareOrderId,
        'location_id'         => $locationId,
        'reference_id'        => $ref,
        'buyer_email_address' => $c['email'],
        'note'                => mb_substr($note, 0, 500),
        'autocomplete'        => true,
    ];
}
