<?php
declare(strict_types=1);

use Karasani\PayPing\Accounting\PaymentJournalPolicy;

require_once __DIR__ . '/../../api/payping/Accounting/PaymentJournalPolicy.php';

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}
function rejects(callable $work, string $message): void {
    try {
        $work();
    } catch (DomainException $e) {
        return;
    }
    check(false, $message);
}

$accounts = [
    'payping_clearing' => ['id' => 107, 'type' => 'asset', 'nature' => 'debit'],
    'ar' => ['id' => 103, 'type' => 'asset', 'nature' => 'debit'],
    'customer_advances' => ['id' => 206, 'type' => 'liability', 'nature' => 'credit'],
];

$preSale = PaymentJournalPolicy::resolve(['sales_journal_posted' => 0], $accounts);
check($preSale['debit_account_id'] === 107, 'pre-sale debit must be PayPing clearing');
check($preSale['credit_account_id'] === 206, 'pre-sale credit must be customer advances');
check($preSale['credit_system_key'] === 'customer_advances', 'pre-sale credit key must be customer advances');

$postSale = PaymentJournalPolicy::resolve(['sales_journal_posted' => 1], $accounts);
check($postSale['debit_account_id'] === 107, 'post-sale debit must be PayPing clearing');
check($postSale['credit_account_id'] === 103, 'post-sale credit must be accounts receivable');
check($postSale['credit_system_key'] === 'ar', 'post-sale credit key must be AR');

$badClearing = $accounts;
$badClearing['payping_clearing']['nature'] = 'credit';
rejects(fn() => PaymentJournalPolicy::resolve(['sales_journal_posted' => 0], $badClearing),
    'incompatible clearing account must be rejected');

$badAr = $accounts;
$badAr['ar']['type'] = 'liability';
rejects(fn() => PaymentJournalPolicy::resolve(['sales_journal_posted' => 1], $badAr),
    'incompatible AR account must be rejected');

$missingAdvance = $accounts;
unset($missingAdvance['customer_advances']);
rejects(fn() => PaymentJournalPolicy::resolve(['sales_journal_posted' => 0], $missingAdvance),
    'missing customer advances account must be rejected');

$ordersRoute = file_get_contents(__DIR__ . '/../../api/routes/orders.php');
$wooRoute = file_get_contents(__DIR__ . '/../../api/woo_routes.php');
$migration = file_get_contents(__DIR__ . '/../../database/003-accounting-integrity.sql');
$settlementsRoute = file_get_contents(__DIR__ . '/../../api/routes/settlements.php');
$accountingCore = file_get_contents(__DIR__ . '/../../api/acc_auto.php');

$accountingRoute = file_get_contents(__DIR__ . '/../../api/routes/accounting.php');
$journalPanel = file_get_contents(__DIR__ . '/../../panel/journal.html');
$settlementsPanel = file_get_contents(__DIR__ . '/../../panel/settlements.html');

check(is_string($ordersRoute) && str_contains($ordersRoute,
    "\$allowedPaymentTypes = ['cash', 'credit', 'check', 'consignment'];"),
    'order API must allow only CRM settlement types');
check(!str_contains($ordersRoute, "\$allowedPaymentTypes = ['cash', 'credit', 'check', 'consignment', 'online'];"),
    'order API must not accept online as a settlement type');
check(is_string($wooRoute) && str_contains($wooRoute, "\$payType = 'cash';"),
    'WooCommerce must persist an existing CRM settlement type');
check(is_string($wooRoute) && str_contains($wooRoute, "\$paid ? 1 : 0"),
    'WooCommerce paid status must remain separately preserved');
check(is_string($migration) && str_contains($migration, 'uq_accounts_company_system_key'),
    'database migration must enforce unique system account mapping per tenant');
check(is_string($migration) && str_contains($migration, "'payping_clearing'"),
    'database migration must map PayPing clearing account');
check(is_string($settlementsRoute) && preg_match('/SELECT id, final_amount(?:, delivery_status)? FROM orders[\\s\\S]*?FOR UPDATE/', $settlementsRoute) === 1,
    'manual invoice receipt must lock the same order row as PayPing finalization');
check(is_string($settlementsRoute) && str_contains($settlementsRoute, 'reservation_state = \'active\''),
    'manual invoice receipt must account for active PayPing reservations');
check(is_string($settlementsRoute) && str_contains($settlementsRoute, '$amount > $available'),
    'manual invoice receipt must reject overpayment beyond the invoice balance');
check(is_string($settlementsRoute) && str_contains($settlementsRoute, '$pdo->beginTransaction()'),
    'manual receipt insert and CRM accounting journal must share a transaction');
check(is_string($settlementsRoute) && !str_contains($settlementsRoute, 'DATE_SUB(NOW(), INTERVAL 2 MINUTE)'),
    'manual receipt deduplication must not suppress legitimate same-value receipts by time window');
check(is_string($settlementsRoute) && str_contains($settlementsRoute, 'AND reference = ?'),
    'manual receipts with a supplied external reference must deduplicate by that reference');
check(is_string($settlementsRoute) && str_contains($settlementsRoute, "AND check_number = ? AND check_date = ?"),
    'manual checks without an external reference must deduplicate by check identity');
$duplicateCheckPosition = strpos($settlementsRoute, '// Deduplicate only by a real receipt identity.');
$balanceCheckPosition = strpos($settlementsRoute, '$amount > $available');
check($duplicateCheckPosition !== false && $balanceCheckPosition !== false
      && $duplicateCheckPosition < $balanceCheckPosition,
    'manual receipt retries must be recognized before the overpayment guard');

check(is_string($accountingCore) && str_contains($accountingCore,
    'function acc_auto_settlement(int $cid, int $sid, int $uid, bool $throwOnError = false): void'),
    'manual settlement accounting must expose opt-in strict journal failure mode');
check(is_string($settlementsRoute) && str_contains($settlementsRoute,
    'acc_auto_settlement($cid, $nid, (int)($u[\'uid\'] ?? 0), true)'),
    'manual receipt route must require successful journal posting when accounting is enabled');
check(is_string($accountingCore) && str_contains($accountingCore,
    'if ($throwOnError) throw $e;'),
    'strict manual receipt accounting must rethrow journal failures to trigger transaction rollback');

check(is_string($accountingCore) && str_contains($accountingCore,
    'function acc_auto_check_status(int $cid, int $sid, int $uid, string $status, bool $throwOnError = false): void'),
    'check accounting must expose opt-in strict journal failure mode');
check(is_string($settlementsRoute) && preg_match('/SELECT id, method, amount, check_status FROM settlements[\\s\\S]*?FOR UPDATE/', $settlementsRoute) === 1,
    'check status updates must lock the settlement row');
check(is_string($settlementsRoute) && str_contains($settlementsRoute,
    'acc_auto_check_status($cid, $sid, (int)($u[\'uid\'] ?? 0), $st, true)'),
    'check status route must require successful journal posting when accounting is enabled');
check(is_string($settlementsRoute) && str_contains($settlementsRoute,
    'مرجوعی باید با مبلغ منفی و به فاکتور مشخص متصل باشد'),
    'credit notes must be negative and linked to one invoice');
check(is_string($settlementsRoute) && str_contains($settlementsRoute,
    '$availableForCredit = max(0, (int)$order[\'final_amount\'] - $collected - $reserved)'),
    'credit notes must not exceed the invoice balance after active reservations');
check(is_string($settlementsRoute) && str_contains($settlementsRoute,
    'Terminal states cannot be reversed without an explicit reversal journal.'),
    'cleared or bounced checks must not be reversed without a reversal journal');
check(is_string($settlementsRoute) && str_contains($settlementsRoute,
    'SELECT order_id, store_id FROM settlements'),
    'check status changes must identify invoice/store before acquiring payment locks');

$accountingWriter = file_get_contents(__DIR__ . '/../../api/acc_core.php');
check(is_string($accountingWriter) && str_contains($accountingWriter,
    'string $status = \'posted\', bool $throwOnError = false'),
    'accounting writer must support strict failure propagation');
check(is_string($accountingCore) && str_contains($accountingCore,
    '\'settlement\', $sid, \'posted\', $throwOnError'),
    'manual settlement journal writer must propagate strict mode');
check(is_string($accountingCore) && str_contains($accountingCore,
    '$ref, $sid, \'posted\', $throwOnError'),
    'check journal writer must propagate strict mode');


check(is_string($accountingRoute) && str_contains($accountingRoute, 'e.created_actor_type'),
    'journal list API must expose automated actor attribution');
check(is_string($settlementsRoute) && str_contains($settlementsRoute, 'st.created_actor_type')
      && str_contains($settlementsRoute, 'st.source_ref'),
    'settlement APIs must expose actor and source identity');
check(is_string($journalPanel) && str_contains($journalPanel, "created_actor_type==='system'"),
    'journal list and detail must visibly distinguish system-created entries');
check(is_string($settlementsPanel) && str_contains($settlementsPanel, "r.source==='payping'"),
    'settlement list must visibly identify PayPing-created receipts');

echo 'VERIFY_ACCOUNTING_INTEGRITY_TESTS=PASS (' . $checks . " checks)\\n";
