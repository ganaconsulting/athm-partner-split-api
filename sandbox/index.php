<?php
/**
 * ATH Móvil Partner Split — sandbox.
 *
 * A stand-in for ATH Móvil's Payment Button API (github.com/evertec/ATHM-Payment-Button-API) with the proposed
 * partner-split extension added. Same paths, fields and envelopes as the real API, so an integration written
 * against it needs only the base URL changed. Not affiliated with Evertec; no real money moves.
 *
 * Endpoints (all POST, JSON body; responses {"status":"success","data":…} or
 * {"status":"error","message":…,"errorcode":…,"data":null}, like ATH Móvil):
 *   /api/business-transaction/ecommerce/payment               open a ticket (optional "partner": {partnerId, feeAmount})
 *   /api/business-transaction/ecommerce/business/findPayment  read a ticket (now with the split)
 *   /api/business-transaction/ecommerce/authorization         take the money (Bearer auth_token) and split it
 *   /api/business-transaction/ecommerce/business/cancel       cancel an open ticket
 *   /api/business-transaction/ecommerce/refund                refund (optional "refundPartnerFee": true)
 *   /api/business-transaction/partner/link                    the merchant consents to a partner (fee cap)
 *   /api/business-transaction/partner/unlink                  the merchant withdraws that consent
 *   /api/business-transaction/partner/fees                    the partner's fee report (X-Partner-Key)
 *   /sandbox/approve                                          SANDBOX ONLY: plays the customer approving in the app
 * GET / answers a short description of the sandbox.
 */

declare(strict_types=1);

const TICKET_SECONDS = 600;          // ATH Móvil's default ticket timeout
const MIN_TOTAL      = 1.00;         // ATH Móvil: 1.00 to 1,500.00 per payment
const MAX_TOTAL      = 1500.00;

$config = require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// ── Routing ─────────────────────────────────────────────────────────────────
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($base !== '' && str_starts_with($path, $base)) {
    $path = substr($path, strlen($base));
}
$path   = '/' . trim($path, '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET' && ($path === '/' || $path === '/index.php')) {
    respond_raw(200, [
        'name'          => 'ATH Móvil Partner Split — sandbox',
        'about'         => 'A stand-in for the ATH Móvil Payment Button API with a proposed partner split. Not affiliated with Evertec. No real money moves.',
        'documentation' => $config['docs_url'] ?? '',
        'demo'          => [
            'merchant_public_token'  => 'sandbox-merchant-public-0001',
            'merchant_private_token' => 'sandbox-merchant-private-0001',
            'partner_id'             => 'MYSHOP-0001',
            'partner_key'            => 'sandbox-partner-key-0001',
        ],
    ]);
}
if ($method !== 'POST') {
    fail(405, 'Use POST.', 'SBX_0405');
}

$routes = [
    '/api/business-transaction/ecommerce/payment'              => 'route_payment',
    '/api/business-transaction/ecommerce/business/findPayment' => 'route_find_payment',
    '/api/business-transaction/ecommerce/authorization'        => 'route_authorization',
    '/api/business-transaction/ecommerce/business/cancel'      => 'route_cancel',
    '/api/business-transaction/ecommerce/refund'               => 'route_refund',
    '/api/business-transaction/partner/link'                   => 'route_partner_link',
    '/api/business-transaction/partner/unlink'                 => 'route_partner_unlink',
    '/api/business-transaction/partner/fees'                   => 'route_partner_fees',
    '/sandbox/approve'                                         => 'route_sandbox_approve',
];
if (!isset($routes[$path])) {
    fail(404, 'Unknown endpoint: ' . $path, 'SBX_0404');
}

$raw  = (string) file_get_contents('php://input');
$body = $raw === '' ? [] : json_decode($raw, true);
if (!is_array($body)) {
    fail(400, 'The body must be JSON.', 'SBX_0400');
}
$db = new PDO($config['dsn'], $config['user'], $config['password'], [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec("SET time_zone = '+00:00'");

try {
    $routes[$path]($db, $body);
} catch (Throwable $e) {
    error_log('athm sandbox: ' . $e->getMessage());
    fail(500, 'Sandbox error.', 'SBX_0500');
}

// ── Endpoints ───────────────────────────────────────────────────────────────

/** POST …/ecommerce/payment — ATH Móvil's request, plus an optional "partner" object (needs X-Partner-Key). */
function route_payment(PDO $db, array $b): never
{
    $merchant = merchant_by_public($db, (string) ($b['publicToken'] ?? ''));
    $total    = money_in($b['total'] ?? null);
    if ($total === null || $total < MIN_TOTAL || $total > MAX_TOTAL) {
        fail(400, 'total must be between 1.00 and 1500.00.', 'SBX_0001');
    }
    $phone = preg_replace('/\D+/', '', (string) ($b['phoneNumber'] ?? ''));
    if (strlen($phone) !== 10) {
        fail(400, 'phoneNumber must be 10 digits.', 'SBX_0002');
    }

    $partnerRowId = null;
    $fee = 0.00;
    if (isset($b['partner'])) {
        if (!is_array($b['partner'])) {
            fail(400, 'partner must be an object: {"partnerId", "feeAmount"}.', 'PTNR_0001');
        }
        $partner = partner_from_header($db, (string) ($b['partner']['partnerId'] ?? ''));
        $link    = active_link($db, (int) $merchant['id'], (int) $partner['id']);
        if (!$link) {
            fail(403, 'This merchant has not linked partner ' . $partner['partner_id'] . '.', 'PTNR_0003');
        }
        $fee = money_in($b['partner']['feeAmount'] ?? null);
        if ($fee === null || $fee <= 0 || $fee >= $total) {
            fail(400, 'partner.feeAmount must be more than 0.00 and less than total.', 'PTNR_0004');
        }
        $cap = round($total * (float) $link['max_fee_percent'] / 100, 2);
        if ($fee > $cap + 0.0001) {
            fail(400, sprintf('partner.feeAmount %.2f is over the %.2f%% this merchant allows (%.2f).', $fee, $link['max_fee_percent'], $cap), 'PTNR_0005');
        }
        $partnerRowId = (int) $partner['id'];
    }

    $ecommerceId = bin2hex(random_bytes(12));
    $authToken   = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO sbx_tickets (ecommerce_id, merchant_id, partner_id, total, subtotal, tax, partner_fee, merchant_net,
                                           phone_number, metadata1, metadata2, items_json, auth_token_hash, expires_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . TICKET_SECONDS . ' SECOND))')
       ->execute([
           $ecommerceId, (int) $merchant['id'], $partnerRowId, $total, money_in($b['subtotal'] ?? null), money_in($b['tax'] ?? null),
           $fee, round($total - $fee, 2), $phone,
           mb_substr((string) ($b['metadata1'] ?? ''), 0, 40), mb_substr((string) ($b['metadata2'] ?? ''), 0, 40),
           isset($b['items']) ? json_encode($b['items']) : null, hash('sha256', $authToken),
       ]);
    ok(['ecommerceId' => $ecommerceId, 'auth_token' => $authToken]);
}

/** POST …/business/findPayment — the ticket as ATH Móvil reports it today, plus the split. */
function route_find_payment(PDO $db, array $b): never
{
    $merchant = merchant_by_public($db, (string) ($b['publicToken'] ?? ''));
    $ticket   = ticket_for_merchant($db, (string) ($b['ecommerceId'] ?? ''), (int) $merchant['id']);
    ok(ticket_view($db, $ticket, $merchant));
}

/** SANDBOX ONLY — stands in for the customer pressing "Approve" in the ATH Móvil app: OPEN → CONFIRM. */
function route_sandbox_approve(PDO $db, array $b): never
{
    $ticket = ticket_by_id($db, (string) ($b['ecommerceId'] ?? ''));
    if ($ticket['status'] !== 'OPEN') {
        fail(409, 'Only an OPEN ticket can be approved (this one is ' . $ticket['status'] . ').', 'SBX_0010');
    }
    $db->prepare("UPDATE sbx_tickets SET status = 'CONFIRM' WHERE id = ?")->execute([$ticket['id']]);
    ok(['ecommerceId' => $ticket['ecommerce_id'], 'ecommerceStatus' => 'CONFIRM']);
}

/** POST …/authorization (Authorization: Bearer <auth_token>) — takes the money; with a partner, splits it. */
function route_authorization(PDO $db, array $b): never
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $token  = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
    if ($token === '') {
        fail(401, 'Send the ticket\'s auth_token as "Authorization: Bearer <auth_token>".', 'SBX_0401');
    }
    $stmt = $db->prepare('SELECT * FROM sbx_tickets WHERE auth_token_hash = ?');
    $stmt->execute([hash('sha256', $token)]);
    $ticket = $stmt->fetch();
    if (!$ticket) {
        fail(401, 'token.invalid', 'SBX_0402');
    }
    $ticket = expire_if_due($db, $ticket);
    if ($ticket['status'] !== 'CONFIRM') {
        fail(409, 'Only a CONFIRM ticket can be authorized (this one is ' . $ticket['status'] . ').', 'SBX_0011');
    }
    $reference = 'SBX' . date('ymd') . random_int(100000000, 999999999);
    $db->prepare("UPDATE sbx_tickets SET status = 'COMPLETED', reference_number = ?, completed_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'CONFIRM'")
       ->execute([$reference, $ticket['id']]);
    $merchant = $db->query('SELECT * FROM sbx_merchants WHERE id = ' . (int) $ticket['merchant_id'])->fetch();
    ok(ticket_view($db, ticket_by_id($db, $ticket['ecommerce_id']), $merchant));
}

/** POST …/business/cancel — cancels an OPEN or CONFIRM ticket. */
function route_cancel(PDO $db, array $b): never
{
    $merchant = merchant_by_public($db, (string) ($b['publicToken'] ?? ''));
    $ticket   = ticket_for_merchant($db, (string) ($b['ecommerceId'] ?? ''), (int) $merchant['id']);
    if (!in_array($ticket['status'], ['OPEN', 'CONFIRM'], true)) {
        fail(409, 'Only an OPEN or CONFIRM ticket can be cancelled (this one is ' . $ticket['status'] . ').', 'SBX_0012');
    }
    $db->prepare("UPDATE sbx_tickets SET status = 'CANCEL' WHERE id = ?")->execute([$ticket['id']]);
    ok('Payment Cancelled.');
}

/**
 * POST …/refund — ATH Móvil's request (both merchant keys), plus optional "refundPartnerFee": true, which gives back
 * the partner's fee in proportion. Example: $185.00 paid with a $0.93 fee; refund $92.50 with refundPartnerFee →
 * $0.47 comes back from the partner and $92.03 from the merchant.
 */
function route_refund(PDO $db, array $b): never
{
    $merchant = merchant_by_public($db, (string) ($b['publicToken'] ?? ''));
    if (!hash_equals((string) $merchant['private_token'], (string) ($b['privateToken'] ?? ''))) {
        fail(401, 'privateToken is invalid', 'SBX_0403');
    }
    $stmt = $db->prepare('SELECT * FROM sbx_tickets WHERE reference_number = ? AND merchant_id = ?');
    $stmt->execute([(string) ($b['referenceNumber'] ?? ''), $merchant['id']]);
    $ticket = $stmt->fetch();
    if (!$ticket || $ticket['status'] !== 'COMPLETED') {
        fail(404, 'referenceNumber does not match a completed payment of this merchant.', 'SBX_0020');
    }
    $amount = money_in($b['amount'] ?? null);
    $left   = round((float) $ticket['total'] - (float) $ticket['total_refunded'], 2);
    if ($amount === null || $amount <= 0 || $amount > $left + 0.0001) {
        fail(400, sprintf('amount must be more than 0.00 and at most %.2f (what is left of this payment).', $left), 'SBX_0021');
    }
    $partnerPart = 0.00;
    if (!empty($b['refundPartnerFee']) && (float) $ticket['partner_fee'] > 0) {
        $feeLeft     = round((float) $ticket['partner_fee'] - (float) $ticket['partner_fee_refunded'], 2);
        $partnerPart = min($feeLeft, round($amount * (float) $ticket['partner_fee'] / (float) $ticket['total'], 2));
        // the last refund that empties the payment also empties the fee
        if (abs($amount - $left) < 0.0001) {
            $partnerPart = $feeLeft;
        }
    }
    $merchantPart = round($amount - $partnerPart, 2);
    $reference    = 'SBXR' . date('ymd') . random_int(10000000, 99999999);
    $db->beginTransaction();
    $db->prepare('INSERT INTO sbx_refunds (refund_reference, ticket_id, amount, partner_fee_refunded, merchant_refunded, message) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([$reference, $ticket['id'], $amount, $partnerPart, $merchantPart, mb_substr((string) ($b['message'] ?? ''), 0, 50)]);
    $db->prepare('UPDATE sbx_tickets SET total_refunded = total_refunded + ?, partner_fee_refunded = partner_fee_refunded + ? WHERE id = ?')
       ->execute([$amount, $partnerPart, $ticket['id']]);
    $db->commit();
    $after = ticket_by_id($db, $ticket['ecommerce_id']);
    ok([
        'refund' => [
            'transactionType'    => 'REFUND',
            'status'             => 'COMPLETED',
            'refundedAmount'     => money_out($amount),
            'partnerFeeRefunded' => money_out($partnerPart),
            'merchantRefunded'   => money_out($merchantPart),
            'referenceNumber'    => $reference,
            'date'               => gmdate('Y-m-d H:i:s'),
        ],
        'originalTransaction' => ticket_view($db, $after, $merchant),
    ]);
}

/**
 * POST …/partner/link — the merchant consents to a partner adding a fee to its payments, up to maxFeePercent.
 * In production this is a screen in the ATH Business app (or a "Connect with ATH Móvil" page); the sandbox takes
 * the merchant's two keys instead.
 */
function route_partner_link(PDO $db, array $b): never
{
    $merchant = merchant_by_public($db, (string) ($b['publicToken'] ?? ''));
    if (!hash_equals((string) $merchant['private_token'], (string) ($b['privateToken'] ?? ''))) {
        fail(401, 'privateToken is invalid', 'SBX_0403');
    }
    $partner = partner_by_id($db, (string) ($b['partnerId'] ?? ''));
    $pct = money_in($b['maxFeePercent'] ?? null);
    if ($pct === null || $pct <= 0 || $pct > 10) {
        fail(400, 'maxFeePercent must be more than 0 and at most 10.', 'PTNR_0006');
    }
    $db->prepare('INSERT INTO sbx_partner_links (merchant_id, partner_id, max_fee_percent) VALUES (?, ?, ?)
                  ON DUPLICATE KEY UPDATE max_fee_percent = VALUES(max_fee_percent), unlinked_at = NULL, linked_at = CURRENT_TIMESTAMP')
       ->execute([$merchant['id'], $partner['id'], $pct]);
    ok(['partnerId' => $partner['partner_id'], 'partnerName' => $partner['partner_name'], 'maxFeePercent' => money_out($pct), 'linked' => true]);
}

/** POST …/partner/unlink — the merchant withdraws its consent; later payments can't carry that partner's fee. */
function route_partner_unlink(PDO $db, array $b): never
{
    $merchant = merchant_by_public($db, (string) ($b['publicToken'] ?? ''));
    if (!hash_equals((string) $merchant['private_token'], (string) ($b['privateToken'] ?? ''))) {
        fail(401, 'privateToken is invalid', 'SBX_0403');
    }
    $partner = partner_by_id($db, (string) ($b['partnerId'] ?? ''));
    $db->prepare('UPDATE sbx_partner_links SET unlinked_at = UTC_TIMESTAMP() WHERE merchant_id = ? AND partner_id = ?')
       ->execute([$merchant['id'], $partner['id']]);
    ok(['partnerId' => $partner['partner_id'], 'linked' => false]);
}

/** POST …/partner/fees (X-Partner-Key) — the partner's fees per payment between two dates (UTC), with refunds. */
function route_partner_fees(PDO $db, array $b): never
{
    $partner = partner_from_header($db, (string) ($b['partnerId'] ?? ''));
    $from = (string) ($b['fromDate'] ?? gmdate('Y-m-d', strtotime('-30 days')));
    $to   = (string) ($b['toDate'] ?? gmdate('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        fail(400, 'fromDate and toDate are YYYY-MM-DD.', 'PTNR_0007');
    }
    $stmt = $db->prepare("SELECT t.*, m.business_name FROM sbx_tickets t JOIN sbx_merchants m ON m.id = t.merchant_id
                           WHERE t.partner_id = ? AND t.status = 'COMPLETED' AND DATE(t.completed_at) BETWEEN ? AND ?
                           ORDER BY t.completed_at");
    $stmt->execute([$partner['id'], $from, $to]);
    $rows = [];
    $sum  = ['fees' => 0.0, 'refunded' => 0.0];
    foreach ($stmt->fetchAll() as $t) {
        $rows[] = [
            'referenceNumber'    => $t['reference_number'],
            'businessName'       => $t['business_name'],
            'total'              => money_out((float) $t['total']),
            'partnerFee'         => money_out((float) $t['partner_fee']),
            'partnerFeeRefunded' => money_out((float) $t['partner_fee_refunded']),
            'completedAt'        => $t['completed_at'],
        ];
        $sum['fees']     += (float) $t['partner_fee'];
        $sum['refunded'] += (float) $t['partner_fee_refunded'];
    }
    ok([
        'partnerId' => $partner['partner_id'], 'fromDate' => $from, 'toDate' => $to,
        'payments'  => $rows,
        'totals'    => ['partnerFees' => money_out($sum['fees']), 'partnerFeesRefunded' => money_out($sum['refunded']),
                        'net' => money_out($sum['fees'] - $sum['refunded'])],
    ]);
}

// ── Helpers ─────────────────────────────────────────────────────────────────

/** A ticket as findPayment / authorization show it: ATH Móvil's fields, plus partnerFee, merchantNet and "partner". */
function ticket_view(PDO $db, array $t, array $merchant): array
{
    $view = [
        'ecommerceStatus'     => $t['status'],
        'ecommerceId'         => $t['ecommerce_id'],
        'referenceNumber'     => $t['reference_number'],
        'businessName'        => $merchant['business_name'],
        'transactionDate'     => $t['completed_at'],
        'subTotal'            => $t['subtotal'] !== null ? money_out((float) $t['subtotal']) : null,
        'tax'                 => $t['tax'] !== null ? money_out((float) $t['tax']) : null,
        'total'               => money_out((float) $t['total']),
        'totalRefundedAmount' => money_out((float) $t['total_refunded']),
        'metadata1'           => $t['metadata1'],
        'metadata2'           => $t['metadata2'],
        'items'               => $t['items_json'] ? json_decode($t['items_json'], true) : [],
        // proposed fields
        'partnerFee'          => money_out((float) $t['partner_fee']),
        'merchantNet'         => money_out((float) $t['merchant_net']),
        'partner'             => null,
    ];
    if ($t['partner_id']) {
        $p = $db->query('SELECT partner_id, partner_name FROM sbx_partners WHERE id = ' . (int) $t['partner_id'])->fetch();
        $view['partner'] = ['partnerId' => $p['partner_id'], 'partnerName' => $p['partner_name'],
                            'feeAmount' => money_out((float) $t['partner_fee']), 'feeRefunded' => money_out((float) $t['partner_fee_refunded'])];
    }
    return $view;
}

function merchant_by_public(PDO $db, string $publicToken): array
{
    $stmt = $db->prepare('SELECT * FROM sbx_merchants WHERE public_token = ?');
    $stmt->execute([$publicToken]);
    $m = $stmt->fetch();
    if (!$m) {
        fail(400, 'publicToken is invalid', 'SBX_0030');
    }
    return $m;
}

function partner_by_id(PDO $db, string $partnerId): array
{
    $stmt = $db->prepare('SELECT * FROM sbx_partners WHERE partner_id = ?');
    $stmt->execute([$partnerId]);
    $p = $stmt->fetch();
    if (!$p) {
        fail(404, 'partnerId is unknown.', 'PTNR_0002');
    }
    return $p;
}

/** The partner named in the body, proven by its X-Partner-Key header. */
function partner_from_header(PDO $db, string $partnerId): array
{
    $p   = partner_by_id($db, $partnerId);
    $key = (string) ($_SERVER['HTTP_X_PARTNER_KEY'] ?? '');
    if ($key === '' || !hash_equals((string) $p['partner_key_hash'], hash('sha256', $key))) {
        fail(401, 'X-Partner-Key is missing or wrong for ' . $partnerId . '.', 'PTNR_0008');
    }
    return $p;
}

function active_link(PDO $db, int $merchantId, int $partnerRowId): ?array
{
    $stmt = $db->prepare('SELECT * FROM sbx_partner_links WHERE merchant_id = ? AND partner_id = ? AND unlinked_at IS NULL');
    $stmt->execute([$merchantId, $partnerRowId]);
    return $stmt->fetch() ?: null;
}

function ticket_by_id(PDO $db, string $ecommerceId): array
{
    $stmt = $db->prepare('SELECT * FROM sbx_tickets WHERE ecommerce_id = ?');
    $stmt->execute([$ecommerceId]);
    $t = $stmt->fetch();
    if (!$t) {
        fail(409, 'EcommerceId does not exist', 'BTRA_0031');
    }
    return expire_if_due($db, $t);
}

function ticket_for_merchant(PDO $db, string $ecommerceId, int $merchantId): array
{
    $t = ticket_by_id($db, $ecommerceId);
    if ((int) $t['merchant_id'] !== $merchantId) {
        fail(409, 'EcommerceId does not exist', 'BTRA_0031');
    }
    return $t;
}

/** An OPEN or CONFIRM ticket past its timeout reads CANCEL, as ATH Móvil reports expired tickets. */
function expire_if_due(PDO $db, array $t): array
{
    if (in_array($t['status'], ['OPEN', 'CONFIRM'], true) && strtotime($t['expires_at'] . ' UTC') < time()) {
        $db->prepare("UPDATE sbx_tickets SET status = 'CANCEL' WHERE id = ?")->execute([$t['id']]);
        $t['status'] = 'CANCEL';
    }
    return $t;
}

/** A money value from JSON (number or numeric string) rounded to cents, or null. */
function money_in(mixed $v): ?float
{
    if ($v === null || $v === '' || !is_numeric($v)) {
        return null;
    }
    return round((float) $v, 2);
}

function money_out(float $v): string
{
    return number_format($v, 2, '.', '');
}

function ok(mixed $data): never
{
    respond_raw(200, ['status' => 'success', 'data' => $data]);
}

function fail(int $http, string $message, string $code): never
{
    respond_raw($http, ['status' => 'error', 'message' => $message, 'errorcode' => $code, 'data' => null]);
}

function respond_raw(int $http, array $payload): never
{
    http_response_code($http);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}
