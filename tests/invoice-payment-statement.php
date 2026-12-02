<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
function __($text, $domain = '') { return $text; }
function wc_get_price_decimals() { return 2; }
function wc_price($value, $options = []) { return '$' . number_format($value, 2, '.', ','); }
function wp_json_encode($value) { return json_encode($value); }
function wp_strip_all_tags($value) { return strip_tags($value); }
function same($expected, $actual, $message) { if ($expected !== $actual) { throw new RuntimeException($message . ': ' . var_export($actual, true)); } }
class WC_Order {
    public function __construct(public array $meta = [], public string $status = 'pending', public float $total = 656.28, public float $paid = 0.0) {}
    public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    public function get_id() { return 42; }
    public function get_status() { return $this->status; }
    public function get_currency() { return 'USD'; }
    public function get_shipping_total() { return 0; }
    public function get_total_tax() { return 0; }
    public function get_total_paid() { return $this->paid; }
    public function get_fees() { return []; }
    public function get_items($type = '') { return []; }
}
$mode = 'valid';
$reads = 0;
$outstanding = 65628;
$minorUnit = 2;
$GLOBALS['eao_value'] = null;
$test_mode = $argv[2] ?? '';
$test_eao_loader = in_array( $test_mode, [ 'eao-loader', 'eao-loader-missing' ], true );
if ($test_mode !== 'absent-owner') {
    function hp_core_order_collection_snapshot_v1($order) {
        $GLOBALS['reads']++;
        $base = ['contract_version'=>'2.0', 'available'=>true, 'order_id'=>$order->get_id(), 'currency'=>'usd', 'minor_unit'=>$GLOBALS['minorUnit'], 'balance_state'=>'unpaid', 'exception_codes'=>[], 'cash_settled'=>0, 'outstanding'=>$GLOBALS['outstanding']];
        switch ($GLOBALS['mode']) {
            case 'paid': return array_replace($base, ['cash_settled'=>55117, 'outstanding'=>0, 'balance_state'=>'paid']);
            case 'cent': return array_replace($base, ['outstanding'=>1, 'balance_state'=>'partially_paid']);
            case 'wrong_order': return array_replace($base, ['order_id'=>43]);
            case 'wrong_currency': return array_replace($base, ['currency'=>'eur']);
            case 'negative': return array_replace($base, ['outstanding'=>-1]);
            case 'malformed': return array_replace($base, ['cash_settled'=>'bad']);
            case 'unknown_state': return array_replace($base, ['balance_state'=>'banana']);
            case 'exception': return array_replace($base, ['balance_state'=>'exception']);
            case 'unavailable': return ['available'=>false];
            case 'throws': throw new RuntimeException('Owner unavailable');
            default: return $base;
        }
    }
}
if ($test_mode !== 'absent-owner' && ! $test_eao_loader) {
    function eao_points_pending_redemption_discount($order): float {
        if ($GLOBALS['eao_value'] instanceof Throwable) {
            throw $GLOBALS['eao_value'];
        }
        return $GLOBALS['eao_value'] ?? 0.0;
    }
}
$core = $argv[1] ?? '';
if (!is_file($core . '/includes/Services/OrderPaymentDisplay.php')) { throw new RuntimeException('Pass actual Core source checkout.'); }
require_once $core . '/includes/PaymentMeta.php';
require_once $core . '/includes/Services/OrderPaymentDisplay.php';
require_once dirname(__DIR__) . '/includes/Invoice.php';
class InvoiceFixture extends HP_PDFI\Invoice {
    public function get_items_total_gross_amount() { return $this->order->total; }
    public function get_total_product_discount_amount() { return 0.0; }
    public function get_admin_discount_amount() { return 0.0; }
    public function get_additional_charge_amount() { return 0.0; }
}

function statement(InvoiceFixture $invoice): array {
    $before = serialize($invoice->order);
    $readsBefore = $GLOBALS['reads'];
    $rows = $invoice->get_totals();
    $raw = array_column($invoice->get_raw_totals(), null, 'key');
    $due = $invoice->get_balance_due_amount();
    same(array_keys($rows), array_keys($raw), 'All exports share row keys and order');
    foreach ($rows as $key => $row) {
        same(false, isset($row['is_section']), 'No section rows');
        same(rtrim($row['label'], ':'), $raw[$key]['label'], 'Raw export label for ' . $key);
        if (isset($raw[$key]['text_value'])) {
            same(false, isset($raw[$key]['raw_value']), 'Text row has no numeric value for ' . $key);
            same($row['value'], $raw[$key]['text_value'], 'Raw export text for ' . $key);
        } else {
            $amount = $raw[$key]['raw_value'];
            same(($amount < 0 ? '-' : '') . wc_price(abs($amount)), $row['value'], 'Raw export amount for ' . $key);
        }
    }
    same($due <= 0.005 ? 'Paid in Full' : wc_price($due), $rows['balance_due']['value'], 'Public balance matches exports');
    same($readsBefore + (function_exists('hp_core_order_collection_snapshot_v1') ? 1 : 0), $GLOBALS['reads'], 'One cached collection read per invoice when available');
    same($before, serialize($invoice->order), 'Exports perform no order mutation');
    same(false, stripos(serialize([$rows, $raw]), 'review'), 'Customer totals contain no review wording');
    return [$rows, $raw];
}

$pendingPoints = ['_eao_pending_points_to_redeem'=>462];
$selection = ['_eao_current_points_discount'=>['points'=>388,'amount'=>38.80], '_eao_pending_points_to_redeem'=>388, '_eao_pending_store_credit_to_apply'=>144];
if ($test_mode === 'absent-owner') {
    $invoice = new InvoiceFixture(new WC_Order($pendingPoints + ['_eao_current_points_discount'=>['points'=>462,'amount'=>46.20]], 'pending', 418.20));
    [$rows, $raw] = statement($invoice);
    same('-$46.20', $rows['points_discount']['value'], 'Saved snapshot values points without EAO');
    same('$372.00', $rows['order_total']['value'], 'Order total without collection owner');
    same('$372.00', $rows['balance_due']['value'], 'Numeric balance without collection owner');
    same(372.0, $raw['balance_due']['raw_value'], 'Raw balance without collection owner');
    echo "Invoice totals with absent Core collection and EAO functions passed.\n";
    exit(0);
}

if ( $test_eao_loader ) {
	$dir = sys_get_temp_dir() . '/hp-pdfi-eao-' . bin2hex( random_bytes( 8 ) );
	if ( ! mkdir( $dir ) ) {
		throw new RuntimeException( 'Could not create the EAO fixture directory.' );
	}

	$eao_utility_file = $dir . '/eao-utility-functions.php';
	try {
		define( 'EAO_PLUGIN_DIR', $dir . '/' );
		$outstanding = 41820;
		if ( $test_mode === 'eao-loader' ) {
			$fixture = '<?php function eao_points_pending_redemption_discount( $order ) { return 46.20; }';
			if ( false === file_put_contents( $eao_utility_file, $fixture ) ) {
				throw new RuntimeException( 'Could not write the EAO utility fixture.' );
			}

			same( false, function_exists( 'eao_points_pending_redemption_discount' ), 'EAO calculator is missing before export' );
			statement( new InvoiceFixture( new WC_Order( $pendingPoints, 'processing', 418.20 ) ) );
			same( false, function_exists( 'eao_points_pending_redemption_discount' ), 'Finalized order does not load the EAO calculator' );

			[ $rows ] = statement( new InvoiceFixture( new WC_Order( $pendingPoints, 'pending', 418.20 ) ) );
			same( 'Points (462 points):', $rows['points_discount']['label'], 'Pending points label with on-demand EAO' );
			same( '-$46.20', $rows['points_discount']['value'], 'On-demand EAO values saved points' );
			same( '$372.00', $rows['order_total']['value'], 'On-demand EAO reduces the displayed order total' );
			same( '$372.00', $rows['balance_due']['value'], 'On-demand EAO reduces the collection balance' );
			same( true, function_exists( 'eao_points_pending_redemption_discount' ), 'Pending order loads the EAO calculator' );
			echo "Invoice totals with the on-demand EAO calculator passed.\n";
		} else {
			[ $rows ] = statement( new InvoiceFixture( new WC_Order( $pendingPoints, 'pending', 418.20 ) ) );
			same( 'To be applied', $rows['points_discount']['value'], 'Missing EAO utility keeps the points value unknown' );
			same( '$418.20', $rows['order_total']['value'], 'Missing EAO utility leaves the order total unchanged' );
			echo "Invoice totals with a missing EAO utility file passed.\n";
		}
	} finally {
		if ( is_file( $eao_utility_file ) ) {
			unlink( $eao_utility_file );
		}
		rmdir( $dir );
	}
	exit( 0 );
}

$outstanding = 41820;
$GLOBALS['eao_value'] = 46.20;
$invoice = new InvoiceFixture(new WC_Order($pendingPoints, 'pending', 418.20));
[$rows, $raw] = statement($invoice);
same(['items_subtotal', 'points_discount', 'shipping', 'order_total', 'balance_due'], array_keys($rows), 'Order 134121 shape has only the five expected rows');
same('$418.20', $rows['items_subtotal']['value'], 'Items subtotal');
same('Points (462 points):', $rows['points_discount']['label'], 'Pending points label');
same('-$46.20', $rows['points_discount']['value'], 'EAO values saved points');
same(-46.20, $raw['points_discount']['raw_value'], 'Raw points discount');
same('$0.00', $rows['shipping']['value'], 'Zero shipping is shown');
same('$372.00', $rows['order_total']['value'], 'Points reduce the displayed order total');
same('$372.00', $rows['balance_due']['value'], 'Saved points reduce the collection balance');
same(true, $rows['order_total']['bold'], 'Order total is bold');
same(true, $rows['balance_due']['bold'], 'Balance due is bold');
same(418.20, $invoice->get_order_total_amount(), 'Public charges total is unchanged');
same([['label'=>'Points (462 points):', 'value'=>'-$46.20', 'raw'=>46.20]], $invoice->get_discount_summary(), 'Discount summary agrees with the totals block');

$GLOBALS['eao_value'] = 46.199999999;
[, $raw] = statement(new InvoiceFixture(new WC_Order($pendingPoints, 'pending', 418.20)));
same(-46.20, $raw['points_discount']['raw_value'], 'Unrounded EAO value is rounded to cents in exports');
same(372.0, $raw['order_total']['raw_value'], 'Order total stays in cents with an unrounded EAO value');
same(372.0, $raw['balance_due']['raw_value'], 'Balance due stays in cents with an unrounded EAO value');

$outstanding = 65628;
$GLOBALS['eao_value'] = null;
[$rows, $raw] = statement(new InvoiceFixture(new WC_Order($selection)));
same('-$38.80', $rows['points_discount']['value'], 'Saved snapshot supplies the value when EAO returns zero');
same('Store Credit:', $rows['store_credit_applied']['label'], 'Store credit label');
same('-$144.00', $rows['store_credit_applied']['value'], 'Saved credit is displayed');
same('$617.48', $rows['order_total']['value'], 'Only points reduce the order total');
same('$473.48', $rows['balance_due']['value'], 'Saved points and credit reduce the balance');
same(473.48, $raw['balance_due']['raw_value'], 'Raw balance with saved points and credit');

$mode = 'paid';
$paid = new WC_Order(['_hp_wallet_points_redeemed'=>815, '_hp_wallet_points_discount'=>81.50], 'delivered', 632.67);
[$rows, $raw] = statement(new InvoiceFixture($paid));
same('Points (815 points):', $rows['points_discount']['label'], 'Redeemed count on a historical order');
same('-$81.50', $rows['points_discount']['value'], 'Historical points discount');
same('$551.17', $rows['order_total']['value'], 'Historical order total');
same('Paid:', $rows['payments_received']['label'], 'Cash payment label');
same('-$551.17', $rows['payments_received']['value'], 'Cash received comes from Core');
same('Paid in Full', $rows['balance_due']['value'], 'No remaining balance');
same('Paid in Full', $raw['balance_due']['text_value'], 'Raw export carries paid text');

$mode = 'valid';
$outstanding = 47348;
$GLOBALS['eao_value'] = 99.0;
$settled = new WC_Order($selection + ['_hp_wallet_points_redeemed'=>388, '_hp_wallet_points_discount'=>38.80, '_hp_wallet_credit_applied'=>144]);
[$rows] = statement(new InvoiceFixture($settled));
same('-$38.80', $rows['points_discount']['value'], 'Stale saved points are ignored after redemption');
same('-$144.00', $rows['store_credit_applied']['value'], 'Stale saved credit is ignored after application');
same('$617.48', $rows['order_total']['value'], 'Redeemed points reduce the total once');
same('$473.48', $rows['balance_due']['value'], 'Core balance already reflects applied points and credit');

$outstanding = 65628;
foreach (['processing', 'completed', 'shipped', 'delivered', 'cancelled', 'failed', 'refunded'] as $status) {
    [$rows] = statement(new InvoiceFixture(new WC_Order($selection, $status)));
    same(['items_subtotal', 'shipping', 'order_total', 'balance_due'], array_keys($rows), 'No saved selections on ' . $status);
    same('$656.28', $rows['order_total']['value'], 'Unchanged order total on ' . $status);
    same('$656.28', $rows['balance_due']['value'], 'Unchanged balance on ' . $status);
}

$mode = 'cent';
$GLOBALS['eao_value'] = null;
[$rows, $raw] = statement(new InvoiceFixture(new WC_Order()));
same('$0.01', $rows['balance_due']['value'], 'One cent remains due');
same(0.01, $raw['balance_due']['raw_value'], 'One cent remains numeric');

$mode = 'valid';
$minorUnit = 3;
$outstanding = 5;
[, $raw] = statement(new InvoiceFixture(new WC_Order()));
same('Paid in Full', $raw['balance_due']['text_value'], 'Half a cent meets the paid threshold');
$outstanding = 6;
[, $raw] = statement(new InvoiceFixture(new WC_Order()));
same(0.006, $raw['balance_due']['raw_value'], 'Raw balance preserves Core precision above the paid threshold');
$minorUnit = 2;
$outstanding = 65628;

foreach (['wrong_order', 'wrong_currency', 'negative', 'malformed', 'unknown_state', 'exception', 'unavailable', 'throws'] as $mode) {
    [$rows, $raw] = statement(new InvoiceFixture(new WC_Order($selection, 'pending', 656.28, 42.50)));
    same('-$42.50', $rows['payments_received']['value'], 'Fallback cash received for ' . $mode);
    same('$430.98', $rows['balance_due']['value'], 'Numeric fallback balance for ' . $mode);
    same(430.98, $raw['balance_due']['raw_value'], 'Raw fallback balance for ' . $mode);
}

$mode = 'valid';
$invoice = new InvoiceFixture(new WC_Order(['_eao_pending_points_to_redeem'=>300]));
[$rows, $raw] = statement($invoice);
same('Points (300 points):', $rows['points_discount']['label'], 'Points count without a known value');
same('To be applied', $raw['points_discount']['text_value'], 'Count alone does not set a monetary value');
same('$656.28', $rows['order_total']['value'], 'Unknown points value does not reduce the total');
same('$656.28', $rows['balance_due']['value'], 'Unknown points value does not reduce the balance');

foreach (['invalid', ['points'=>388,'amount'=>[38.8]], ['points'=>[388],'amount'=>38.8], ['points'=>388.5,'amount'=>38.8], ['points'=>388,'amount'=>INF], ['points'=>388,'amount'=>-1]] as $bad) {
    [$rows] = statement(new InvoiceFixture(new WC_Order(['_eao_current_points_discount'=>$bad, '_eao_pending_store_credit_to_apply'=>[144]])));
    same(['items_subtotal', 'shipping', 'order_total', 'balance_due'], array_keys($rows), 'Malformed selections are ignored');
    same('$656.28', $rows['balance_due']['value'], 'Malformed selections leave the balance unchanged');
}

[$rows] = statement(new InvoiceFixture(new WC_Order(['_eao_current_points_discount'=>['points'=>388,'amount'=>38.80]], 'on-hold')));
same('Points (388 points):', $rows['points_discount']['label'], 'Snapshot count is used when the pending count is absent');

$GLOBALS['eao_value'] = 20.0;
[$rows] = statement(new InvoiceFixture(new WC_Order($selection, 'draft')));
same('-$20.00', $rows['points_discount']['value'], 'EAO capped value takes precedence over the saved amount');
same('Points (388 points):', $rows['points_discount']['label'], 'Saved count accompanies the EAO value');

$GLOBALS['eao_value'] = new RuntimeException('EAO valuation unavailable');
[$rows] = statement(new InvoiceFixture(new WC_Order($selection, 'auto-draft')));
same('-$38.80', $rows['points_discount']['value'], 'Saved snapshot supplies the value when EAO throws');

echo "Invoice totals, saved and redeemed points, fallback balances, and export parity passed.\n";
