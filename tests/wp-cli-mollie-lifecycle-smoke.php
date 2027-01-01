<?php
/** Mollie lifecycle decision and durable pending-order regression in WordPress. */
if (!defined('ABSPATH')) {
    throw new RuntimeException('WordPress runtime required.');
}

class PontifexSmokePayment {
    private bool $paid;
    private bool $refund;
    private bool $chargeback;
    public function __construct(bool $paid, bool $refund = false, bool $chargeback = false) {
        $this->paid = $paid;
        $this->refund = $refund;
        $this->chargeback = $chargeback;
    }
    public function isPaid(): bool { return $this->paid; }
    public function hasRefunds(): bool { return $this->refund; }
    public function hasChargebacks(): bool { return $this->chargeback; }
}
// Exercise the public payment-success renderer with the real Mollie v4 enum.
require_once PONTIFEX_OI_PATH . 'public/class-payment-success-shortcode.php';
class PontifexEnumStatusPaymentSuccessShortcode extends \PontifexOI\PublicPart\PaymentSuccessShortcode {
    public static ?\Mollie\Api\Resources\Payment $fixture = null;

    protected static function fetch_payment(string $payment_id): ?\Mollie\Api\Resources\Payment {
        return self::$fixture;
    }
}
$enum_payment = new \Mollie\Api\Resources\Payment(new \Mollie\Api\MollieApiClient());
$enum_payment->status = \Mollie\Api\Types\PaymentStatus::Paid;
$enum_payment->paidAt = gmdate(DATE_ATOM);
$enum_payment->_links = (object) [];
PontifexEnumStatusPaymentSuccessShortcode::$fixture = $enum_payment;
$enum_token = 'pontifex_enum_status_' . bin2hex(random_bytes(8));
set_transient('mollie_payment_id_for_token_' . $enum_token, 'tr_enum_status', MINUTE_IN_SECONDS);
$previous_get = $_GET;
try {
    $_GET = ['order_token' => $enum_token];
    $enum_confirmation = PontifexEnumStatusPaymentSuccessShortcode::render([]);
} finally {
    $_GET = $previous_get;
    delete_transient('mollie_payment_id_for_token_' . $enum_token);
}
if (strpos($enum_confirmation, 'Betaling ontvangen') === false
    || strpos($enum_confirmation, 'We hebben je betaling bevestigd.') === false
    || strpos($enum_confirmation, 'Betaling nog niet bevestigd') !== false) {
    throw new RuntimeException('Mollie v4 PaymentStatus enum must render the confirmed payment-success message.');
}

$scenarios = [
    [[true, false, false], [], 'process'],
    [[true, false, false], ['complete' => true], 'already_complete'],
    [[false, false, false], [], 'not_paid'],
    [[true, true, false], ['complete' => true], 'refund_review'],
    [[true, false, true], ['complete' => true], 'chargeback_review'],
    [[false, true, true], [], 'chargeback_review'],
];
foreach ($scenarios as [$flags, $state, $expected]) {
    $decision = pontifex_oi_webhook_decision(new PontifexSmokePayment(...$flags), $state);
    if ($decision !== $expected) {
        throw new RuntimeException('Mollie refund/chargeback post-completion decision regression.');
    }
}

$token = 'pontifex_order_' . bin2hex(random_bytes(16));
$payment = 'tr_ci_test_' . substr(hash('sha256', $token), 0, 12);
$order = ['order_email' => 'pending@example.test', 'candidate_fullname' => ['Candidate']];
if (!\PontifexOI\Helpers\PendingOrders::create($token, $order)) {
    throw new RuntimeException('Durable pending storage must succeed.');
}
if (\PontifexOI\Helpers\PendingOrders::get_order($token, 'tr_wrongref') !== null) {
    throw new RuntimeException('A foreign payment id must not read pending candidate details.');
}
if (!\PontifexOI\Helpers\PendingOrders::set_payment_id($token, $payment)
    || \PontifexOI\Helpers\PendingOrders::payment_id($token) !== $payment
    || \PontifexOI\Helpers\PendingOrders::get_order($token, $payment) !== $order) {
    throw new RuntimeException('Payment id and pending candidate order must be bound durably.');
}
\PontifexOI\Helpers\PendingOrders::mark_complete($token);
if (\PontifexOI\Helpers\PendingOrders::get_order($token, $payment) !== null
    || \PontifexOI\Helpers\PendingOrders::payment_id($token) !== $payment) {
    throw new RuntimeException('Completed orders must drop transient candidate PII and retain lookup reference.');
}
\PontifexOI\Helpers\PendingOrders::discard($token);
if (\PontifexOI\Helpers\PendingOrders::payment_id($token) !== '') {
    throw new RuntimeException('Pending option cleanup failed.');
}
global $wpdb;
$index = $wpdb->get_var(
    "SHOW INDEX FROM {$wpdb->prefix}pontifex_oi_registrations WHERE Key_name = 'pontifex_unique_order_id'"
);
if ($index === null) {
    throw new RuntimeException('Clean WordPress must have an atomic unique payment ID index.');
}
$registered_id = 'tr_retry_' . substr(hash('sha256', wp_generate_uuid4()), 0, 16);
$first = \PontifexOI\Helpers\Registrations::save($registered_id, ['order_email' => 'original@example.test']);
$second = \PontifexOI\Helpers\Registrations::save($registered_id, ['order_email' => 'changed@example.test']);
$still_original = \PontifexOI\Helpers\Registrations::find_order($registered_id);
$wpdb->delete($wpdb->prefix . 'pontifex_oi_registrations', ['order_id' => $registered_id], ['%s']);
if (!$first || $second !== $first || ($still_original['order_email'] ?? '') !== 'original@example.test') {
    throw new RuntimeException('A webhook replay must never overwrite an existing buyer record.');
}

// Pending PII expiry creates only a payment-id reconciliation marker.
$expiring_token = 'pontifex_order_' . bin2hex(random_bytes(16));
$expiring_id = 'tr_expire_' . substr(hash('sha256', $expiring_token), 0, 10);
\PontifexOI\Helpers\PendingOrders::create($expiring_token, ['order_email' => 'expiring@example.test']);
\PontifexOI\Helpers\PendingOrders::set_payment_id($expiring_token, $expiring_id);
$hash = hash('sha256', $expiring_token);
$pending_key = 'pontifex_pending_' . $hash;
$record = get_option($pending_key);
$record['created_at'] = time() - 31 * DAY_IN_SECONDS;
update_option($pending_key, $record, false);
\PontifexOI\Helpers\PendingOrders::cleanup_expired();
$review = get_option('pontifex_review_' . $hash);
if (get_option($pending_key, false) !== false
    || !is_array($review)
    || ($review['payment_id'] ?? '') !== $expiring_id) {
    throw new RuntimeException('Expired pending buyer data must be erased, leaving only provider reconciliation.');
}
// Expired pending payments must remain visible to an authorized administrator.
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once PONTIFEX_OI_PATH . 'admin/class-admin.php';
$previous_user_id = get_current_user_id();
wp_set_current_user(1);
set_current_screen('toplevel_page_pontifex_oi_main');
ob_start();
\PontifexOI\Admin\Admin::get_instance()->render_reconciliation_notice();
$review_notice = ob_get_clean();
wp_set_current_user(0);
ob_start();
\PontifexOI\Admin\Admin::get_instance()->render_reconciliation_notice();
$unauthorized_notice = ob_get_clean();
wp_set_current_user($previous_user_id);
if (strpos($review_notice, 'Pontifex-betaling') === false || $unauthorized_notice !== '') {
    throw new RuntimeException('Expired payment review must be visible only to authorized administrators.');
}
delete_option('pontifex_review_' . $hash);

if (pontifex_oi_webhook_mail_decision([]) !== 'send'
    || pontifex_oi_webhook_mail_decision(['mail_attempted' => true]) !== 'needs_review'
    || pontifex_oi_webhook_mail_decision(['mail_sent' => true]) !== 'already_sent') {
    throw new RuntimeException('Uncertain mail delivery must never trigger automatic retry.');
}
$soap_stub = new \PontifexOI\Api\SoapClient();
if ($soap_stub->sendRegistration(['test' => true]) !== false) {
    throw new RuntimeException('Unimplemented SOAP registration must never report success.');
}


/**
 * Never mutate an existing registrations table just because an admin opens
 * wp-admin. On clean CI we can simulate an old installation without the index.
 */
$table = $wpdb->prefix . 'pontifex_oi_registrations';
$other = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
if ($other !== 0) {
    throw new RuntimeException('Migration smoke requires an empty disposable registrations table.');
}
$dropped = $wpdb->query("ALTER TABLE {$table} DROP INDEX pontifex_unique_order_id");
if ($dropped === false) {
    throw new RuntimeException('CI fixture could not temporarily drop payment index.');
}
$legacy_id = 'tr_legacy_' . substr(hash('sha256', wp_generate_uuid4()), 0, 14);
$fixture_id = \PontifexOI\Helpers\Registrations::save($legacy_id, ['order_email' => 'legacy@example.test']);
if (!$fixture_id || pontifex_oi_ensure_unique_registration_index() !== false
    || get_option('pontifex_oi_order_index_checked') !== 'needs_migration'
    || $wpdb->get_var("SHOW INDEX FROM {$table} WHERE Key_name = 'pontifex_unique_order_id'") !== null) {
    throw new RuntimeException('Existing registrations must block automatic schema migration.');
}
$wpdb->delete($table, ['order_id' => $legacy_id], ['%s']);
if (!pontifex_oi_ensure_unique_registration_index()
    || get_option('pontifex_oi_order_index_checked') !== 'installed') {
    throw new RuntimeException('Empty test database must support controlled unique-index setup.');
}

/**
 * Expiry batch must advance instead of revisiting the first young record.
 * Keep this synthetic test completely separate from real customer PII.
 */
delete_option('pontifex_oi_pending_cleanup_cursor');
$one = static fn ($n) => 1;
add_filter('pontifex_oi_pending_cleanup_batch_size', $one);
$keys = [];
for ($i = 0; $i < 3; $i++) {
    $token = 'pontifex_order_' . bin2hex(random_bytes(16));
    \PontifexOI\Helpers\PendingOrders::create($token, ['order_email' => 'fixture@example.test']);
    $key = 'pontifex_pending_' . hash('sha256', $token);
    $value = get_option($key);
    $value['created_at'] = time() - 40 * DAY_IN_SECONDS;
    update_option($key, $value, false);
    $keys[] = $key;
}
\PontifexOI\Helpers\PendingOrders::cleanup_expired();
$after_one = count(array_filter($keys, static fn ($key) => get_option($key, false) !== false));
if ($after_one !== 2) {
    throw new RuntimeException('A single cursor batch must expire only one pending record.');
}
for ($i = 0; $i < 5; $i++) {
    \PontifexOI\Helpers\PendingOrders::cleanup_expired();
}
remove_filter('pontifex_oi_pending_cleanup_batch_size', $one);
$left = count(array_filter($keys, static fn ($key) => get_option($key, false) !== false));
foreach ($keys as $key) {
    delete_option($key);
}
delete_option('pontifex_oi_pending_cleanup_cursor');
if ($left !== 0) {
    throw new RuntimeException('Pending cleanup must eventually visit every expired record.');
}

echo 'Mollie pure status scenarios + durable pending-order lifecycle: OK' . PHP_EOL;
