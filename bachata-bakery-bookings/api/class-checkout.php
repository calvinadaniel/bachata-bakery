<?php
/**
 * api/class-checkout.php
 *
 * POST — Cookie class booking checkout (Square).
 *
 * Flow mirrors checkout.php:
 *   rate limit → captcha → validate → reserve seats → Square order → payment → paid
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failClass(405, 'method_not_allowed', 'Method not allowed.');
}
if (!str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    failClass(415, 'invalid_input', 'Content-Type must be application/json.');
}

require_once __DIR__ . '/helpers/time_gate.php';
require_once __DIR__ . '/helpers/class_catalog.php';
require_once __DIR__ . '/helpers/class_checkout_lib.php';
require_once __DIR__ . '/helpers/class_store.php';
require_once __DIR__ . '/helpers/square.php';
require_once __DIR__ . '/helpers/captcha.php';
require_once __DIR__ . '/helpers/store.php';

const CLASS_NOT_CHARGED = 'Something went wrong on our end. You have not been charged.';

try {
    $now    = new DateTimeImmutable('now', _bakeryTz());
    $pdo    = db();
    $ipHash = clientIpHash();

    if (($limited = checkRateLimit($pdo, $ipHash)) !== null) {
        failClass(429, 'rate_limited', $limited);
    }
    recordAttempt($pdo, $ipHash, 'attempt');

    $body = json_decode((string) file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);

    if (($captchaError = verifyCaptcha(is_array($body) ? ($body['captcha_token'] ?? null) : null)) !== null) {
        failClass(422, 'captcha_failed', $captchaError);
    }

    $classId = is_array($body) ? ($body['class_id'] ?? null) : null;
    if (!is_int($classId) && !(is_string($classId) && ctype_digit($classId))) {
        failClass(422, 'invalid_input', 'Select a class.');
    }
    $classId = (int) $classId;

    $row = getClassRow($pdo, $classId);
    if ($row === null) {
        failClass(422, 'invalid_input', 'Class not found.');
    }
    $class = publicClassPayload($pdo, $row);

    $result = validateClassCheckout($body, $class);
    if ($result['errors'] !== []) {
        failClass(422, 'invalid_input', implode(' ', $result['errors']));
    }
    $booking = $result['booking'];
    $ref     = makeClassBookingRef($now);

    try {
        $bookingId = reserveClassBooking($pdo, $ref, $booking);
    } catch (CheckoutRejected $e) {
        failClass($e->httpCode, $e->errorCode, $e->getMessage());
    }

    $locationId = squareLocationId();

    $orderRes = squareRequest('orders', buildClassOrderBody($booking, $locationId, $ref));
    $sqOrder  = $orderRes['data']['order'] ?? null;

    if ($orderRes['error'] !== null || $orderRes['status'] !== 200 || $sqOrder === null) {
        logClassSquareFailure('CreateOrder', $ref, $orderRes);
        failClassBooking($pdo, $bookingId, $booking['class_id'], $booking['seats_total']);
        failClass(500, 'server_error', CLASS_NOT_CHARGED);
    }

    if ((int) ($sqOrder['total_money']['amount'] ?? -1) !== $booking['total_cents']) {
        error_log("[bachata-bakery] class-checkout {$ref}: Square total ≠ computed {$booking['total_cents']}");
        failClassBooking($pdo, $bookingId, $booking['class_id'], $booking['seats_total'], $sqOrder['id']);
        failClass(500, 'server_error', CLASS_NOT_CHARGED);
    }

    $payRes  = squareRequest('payments', buildClassPaymentBody($booking, $locationId, $ref, $sqOrder['id']));
    $payment = $payRes['data']['payment'] ?? null;
    $payStatus = is_array($payment) ? (string) ($payment['status'] ?? '') : '';
    // ACH stays PENDING for 1–3 business days. Keep the reserved seats and let
    // payment.updated mark the booking paid or failed.
    $achPending = $payStatus === 'PENDING'
        && is_array($payment)
        && (($payment['source_type'] ?? '') === 'BANK_ACCOUNT' || isset($payment['bank_account_details']));

    if ($payRes['error'] !== null) {
        logClassSquareFailure('CreatePayment', $ref, $payRes);
        failClass(500, 'server_error', 'We couldn’t confirm your payment. Please check your email for a Square receipt before trying again.');
    }

    if ($payRes['status'] !== 200 || ($payStatus !== 'COMPLETED' && !$achPending)) {
        logClassSquareFailure('CreatePayment', $ref, $payRes);
        failClassBooking($pdo, $bookingId, $booking['class_id'], $booking['seats_total'], $sqOrder['id']);
        recordAttempt($pdo, $ipHash, 'declined');
        failClass(402, 'card_declined', squareDeclineMessage($payRes['data']['errors'][0]['code'] ?? ''));
    }

    if ($achPending) {
        recordClassBookingCharge($pdo, $bookingId, $sqOrder['id'], (string) $payment['id']);
    } else {
        markClassBookingPaid($pdo, $bookingId, $sqOrder['id'], $payment['id']);
        recordAttempt($pdo, $ipHash, 'paid');
    }

    try {
        require_once __DIR__ . '/helpers/mailer.php';
        sendClassBookingConfirmation([
            'ach_pending' => $achPending,
            'booking_ref' => $ref,
            'name'        => $booking['contact']['first'],
            'email'       => $booking['contact']['email'],
            'class_title' => $booking['class_title'],
            'date_label'  => $booking['date_label'],
            'time_label'  => $booking['time_label'],
            'venue'       => $booking['venue'],
            'summary'     => implode(', ', array_map(
                static fn($l) => "{$l['qty']}× {$l['label']}",
                array_merge($booking['seats'], $booking['addons'])
            )),
            'amount_cents'=> $booking['total_cents'],
            'receipt_url' => $payment['receipt_url'] ?? null,
        ]);
        sendClassBookingOwnerAlert([
            'ach_pending' => $achPending,
            'booking_ref' => $ref,
            'name'        => "{$booking['contact']['first']} {$booking['contact']['last']}",
            'email'       => $booking['contact']['email'],
            'phone'       => $booking['contact']['phone'],
            'class_title' => $booking['class_title'],
            'date_label'  => $booking['date_label'],
            'seats_total' => $booking['seats_total'],
            'summary'     => implode(', ', array_map(
                static fn($l) => "{$l['qty']}× {$l['label']}",
                array_merge($booking['seats'], $booking['addons'])
            )),
            'amount_cents'=> $booking['total_cents'],
        ]);
    } catch (Throwable $mailErr) {
        error_log('[bachata-bakery] class booking mail failed: ' . $mailErr->getMessage());
    }

    echo json_encode([
        'success'        => true,
        'payment_status' => $achPending ? 'pending' : 'paid',
        'reference_id'   => $ref,
        'order_id'     => $sqOrder['id'],
        'receipt_url'  => $payment['receipt_url'] ?? null,
        'total_cents'  => $booking['total_cents'],
        'class'        => [
            'title'      => $booking['class_title'],
            'date_label' => $booking['date_label'],
            'time_label' => $booking['time_label'],
            'venue'      => $booking['venue'],
        ],
        'items'        => array_map(
            static fn(array $l) => ['name' => $l['name'], 'qty' => $l['qty'], 'line_cents' => $l['line_cents']],
            $booking['lines']
        ),
    ], JSON_UNESCAPED_UNICODE);

} catch (JsonException) {
    failClass(400, 'invalid_input', 'Invalid JSON body.');
} catch (Throwable $e) {
    error_log('[bachata-bakery] class-checkout.php unhandled: ' . $e->getMessage());
    failClass(500, 'server_error', CLASS_NOT_CHARGED);
}

function logClassSquareFailure(string $call, string $ref, array $res): void
{
    $first = $res['data']['errors'][0] ?? [];
    error_log(sprintf(
        '[bachata-bakery] class-checkout %s %s failed (HTTP %d): %s %s — %s',
        $ref,
        $call,
        $res['status'],
        $res['error'] ?? '',
        $first['code'] ?? '',
        $first['detail'] ?? ''
    ));
}

function failClass(int $httpCode, string $errorCode, string $message): never
{
    http_response_code($httpCode);
    echo json_encode(['success' => false, 'error_code' => $errorCode, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}
