<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
define( 'HP_PDFI_PATH', dirname( __DIR__ ) . '/' );

function __( $text, $domain = '' ) { return $text; }
function _e( $text, $domain = '' ) { echo __( $text, $domain ); }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function get_option( $name, $default = false ) { return $name === 'hp_pdfi_shop_name' ? 'Test Shop' : $default; }
function date_i18n( $format, $timestamp = false ) { return '2026-12-13'; }
function wc_get_order_status_name( $status ) { return $status; }

require_once HP_PDFI_PATH . 'includes/Invoice.php';
require_once HP_PDFI_PATH . 'includes/DOCXMaker.php';
require_once HP_PDFI_PATH . 'includes/ExcelMaker.php';

class PaymentMethodOrder {

	public function __construct( public string $title = '', public string $method = '' ) {}
	public function get_id() { return 42; }
	public function get_payment_method() { return $this->method; }
	public function get_payment_method_title() { return $this->title; }
	public function get_meta( $key ) { return ''; }
	public function get_order_number() { return '42'; }
	public function get_date_created() { return '2026-12-13'; }
	public function get_status() { return 'completed'; }
	public function get_customer_note() { return ''; }
	public function get_formatted_billing_address() { return ''; }
	public function get_formatted_shipping_address() { return ''; }

	public function __call( $method, $arguments ) {
		if ( str_starts_with( $method, 'get_billing_' ) || str_starts_with( $method, 'get_shipping_' ) ) {
			return '';
		}
		throw new BadMethodCallException( $method );
	}
}

class PaymentMethodInvoice extends HP_PDFI\Invoice {
	public function is_paid_in_full(): bool { return false; }
	public function get_order_items() { return array(); }
	public function get_totals() { return array(); }
	public function get_raw_totals() { return array(); }
}

class PaymentMethodDocxSection {
	public array $text = array();
	public function addTable( $style ) { return $this; }
	public function addRow() {}
	public function addCell( $width ) { return $this; }
	public function addText( $text, $font, $paragraph ) { $this->text[] = $text; }
}

class PaymentMethodDocxMaker extends HP_PDFI\DOCXMaker {
	public array $sanitized = array();

	public function __construct( HP_PDFI\Invoice $invoice ) {
		$this->invoice = $invoice;
		$this->order = $invoice->order;
	}

	protected function sanitizeText( $text, $label = '' ) {
		$this->sanitized[ $label ] = (string) $text;
		return (string) $text;
	}

	public function order_info(): array {
		$section = new PaymentMethodDocxSection();
		$this->addAddressesAndOrderInfo( $section );
		return $section->text;
	}
}

class PaymentMethodSheet {
	public const FILL_SOLID = 'solid';
	public array $cells = array();
	public function getColumnDimension( $column ) { return $this; }
	public function getStyle( $cell ) { return $this; }
	public function setWidth( $width ) {}
	public function applyFromArray( $style ) {}
	public function setCellValue( $cell, $value ) { $this->cells[ $cell ] = $value; }
}

class PaymentMethodExcelMaker extends HP_PDFI\ExcelMaker {
	public function __construct( HP_PDFI\Invoice $invoice ) {
		$this->invoice = $invoice;
		$this->order = $invoice->order;
	}

	public function order_info(): array {
		$sheet = new PaymentMethodSheet();
		$this->buildOrderDetailsSheet( $sheet );
		return $sheet->cells;
	}
}

class PaymentMethodCoreDisplay {
	public static function get_payment_method_label( string $method, string $title ) {
		return match ( $method ) {
			'eao_stripe_live' => 'Credit card',
			'stripe' => $title === '' ? 'Credit card' : $title,
			'empty-label' => '',
			'invalid-label' => array(),
			'unknown-method' => 'UNKNOWN-METHOD',
			default => $title,
		};
	}
}

function same( $expected, $actual, string $message ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function evidence( string $kind, string $source, int $amount ): array {
	return array( 'kind' => $kind, 'source' => $source, 'amount_minor' => $amount );
}

$order = new PaymentMethodOrder();
$invoice = new PaymentMethodInvoice( $order );
same( '', $invoice->get_payment_method_display(), 'Missing Core with no Woo title' );
same( 'Woo title', HP_PDFI\Invoice::payment_method_display_for_order( new PaymentMethodOrder( ' Woo title ' ) ), 'Missing Core with a Woo title' );

class_alias( PaymentMethodCoreDisplay::class, 'HP_Core\Services\OrderPaymentDisplay' );
class_alias( PaymentMethodSheet::class, 'PhpOffice\PhpSpreadsheet\Style\Fill' );

if ( ! function_exists( 'hp_core_order_collection_snapshot_v1' ) ) {
	function hp_core_order_collection_snapshot_v1( $order ) {
		$GLOBALS['snapshot_reads']++;
		if ( $GLOBALS['snapshot'] instanceof Throwable ) {
			throw $GLOBALS['snapshot'];
		}
		return $GLOBALS['snapshot'];
	}
}

$snapshot_reads = 0;
$check = evidence( 'settlement', 'manual_check', 100 );
$bank = evidence( 'settlement', 'manual_bank_transfer', 200 );
$reversal = evidence( 'reversal', 'manual_check', 100 );
$valid = array( 'contract_version' => '2.0', 'available' => true, 'order_id' => 42, 'evidence' => array( $check ), 'exception_codes' => array() );
$snapshot = $valid;

foreach ( array( '' => 'Woo title', 'empty-label' => 'Woo title', 'invalid-label' => 'Woo title', 'stripe' => 'Stripe' ) as $method => $expected ) {
	$title = $method === 'stripe' ? ' Stripe ' : ' Woo title ';
	same( $expected, HP_PDFI\Invoice::payment_method_display_for_order( new PaymentMethodOrder( $title, $method ) ), 'Woo title and Core label for ' . $method );
}
same( 'Stripe (EAO Live)', HP_PDFI\Invoice::payment_method_display_for_order( new PaymentMethodOrder( 'Stripe (EAO Live)', 'eao_stripe_live' ) ), 'A Stripe title takes precedence over the Core label' );
same( 0, $snapshot_reads, 'A Woo title bypasses the snapshot' );
same( 'Credit card', HP_PDFI\Invoice::payment_method_display_for_order( new PaymentMethodOrder( '', 'stripe' ) ), 'A recognized Core label fills an empty Woo title' );
same( 0, $snapshot_reads, 'A recognized Core label bypasses the snapshot' );
same( 'Check', $invoice->get_payment_method_display(), 'An empty Woo title and method use the hand payment' );
foreach ( array( 'empty-label', 'invalid-label', 'unknown-method' ) as $method ) {
	same( 'Check', HP_PDFI\Invoice::payment_method_display_for_order( new PaymentMethodOrder( '', $method ) ), 'An unusable Core label falls back to the hand payment for ' . $method );
}

$cases = array(
	'Check'               => array( $check ),
	'Check, Bank transfer' => array( $check, $bank, $check ),
	''                    => array( $check, $reversal ),
	'Bank transfer'       => array( $check, $bank, $reversal ),
	'Bank transfer, Check' => array( $reversal, $bank, $check, $check ),
	'Cash, Other'         => array( evidence( 'settlement', 'manual_cash', 50 ), evidence( 'settlement', 'manual_other', 80 ), evidence( 'refund', 'manual_cash', 50 ) ),
);
foreach ( $cases as $expected => $rows ) {
	$snapshot['evidence'] = $rows;
	same( $expected, $invoice->get_payment_method_display(), 'Net hand payments for ' . $expected );
}

$snapshot = array_replace( $valid, array( 'exception_codes' => array( 'some_exception' ) ) );
$snapshot['evidence'] = array( $check, false, array( 'kind' => 'reversal', 'source' => 'manual_check', 'amount_minor' => '100' ), evidence( 'settlement', 'manual_other', -1 ), evidence( 'settlement', 'unknown_source', 30 ) );
same( 'Check', $invoice->get_payment_method_display(), 'Ignore malformed rows and accept a valid snapshot with exceptions' );

foreach ( array( 'available' => false, 'order_id' => 43, 'contract_version' => '1.0', 'evidence' => null ) as $field => $value ) {
	$snapshot = array_replace( $valid, array( $field => $value ) );
	same( '', $invoice->get_payment_method_display(), 'Reject invalid snapshot field ' . $field );
}
$snapshot = new Error( 'Core read failed' );
same( '', $invoice->get_payment_method_display(), 'Catch a snapshot Throwable' );

$docx = new PaymentMethodDocxMaker( $invoice );
$excel = new PaymentMethodExcelMaker( $invoice );
$snapshot = $valid;
same( 1, preg_match( '~<tr>\s*<th>Payment Method:</th>\s*<td>Check</td>\s*</tr>~', $invoice->get_html() ), 'PDF template renders the payment row' );
same( true, in_array( 'Payment Method: Check', $docx->order_info(), true ), 'DOCX renders the payment line' );
same( 'Check', $docx->sanitized['payment_method'] ?? null, 'DOCX sends the label through the payment method sanitizer' );
$cells = $excel->order_info();
$payment_cell = array_search( 'Payment Method:', $cells, true );
same( true, is_string( $payment_cell ), 'Excel renders the payment label' );
same( 'Check', $cells[ 'B' . substr( $payment_cell, 1 ) ], 'Excel renders the payment value' );

$snapshot['evidence'] = array( $check, $reversal );
same( false, str_contains( $invoice->get_html(), 'Payment Method:' ), 'PDF template omits the empty row' );
same( array(), preg_grep( '/^Payment Method:/', $docx->order_info() ), 'DOCX omits the empty line' );
same( false, in_array( 'Payment Method:', $excel->order_info(), true ), 'Excel omits the empty row' );

$order->title = '<Card & cash>';
same( true, str_contains( $invoice->get_html(), '<td>&lt;Card &amp; cash&gt;</td>' ), 'PDF escapes the payment label' );

echo "Invoice payment labels, Core fallback, and export rows passed.\n";
