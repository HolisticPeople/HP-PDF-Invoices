<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ );

function __( $text, $domain = '' ) { return $text; }
function wc_get_price_decimals() { return 2; }
function wc_price( $value, $options = array() ) { return '$' . number_format( $value, 2, '.', ',' ); }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function get_woocommerce_currency_symbol( $currency ) { return '$'; }

require_once dirname( __DIR__ ) . '/includes/Invoice.php';
require_once dirname( __DIR__ ) . '/includes/DOCXMaker.php';

class WC_Order {

	public int $classification_calls = 0;

	public function __construct(
		private array $items,
		private float $shipping,
		private float $total,
		public mixed $classification
	) {}

	public function get_items( $type = 'line_item' ) { return $type === 'line_item' ? $this->items : array(); }
	public function get_fees() { return array(); }
	public function get_meta( $key, $single = true, $context = 'view' ) { return ''; }
	public function get_id() { return 42; }
	public function get_status() { return 'pending'; }
	public function get_currency() { return 'USD'; }
	public function get_shipping_total() { return $this->shipping; }
	public function get_total_tax() { return array_sum( array_map( static fn( $item ) => $item->get_total_tax(), $this->items ) ); }
	public function get_total() { return $this->total; }
	public function get_total_paid() { return 0.0; }
}

class WC_Order_Item_Product {

	public function __construct(
		private string $name,
		private float $subtotal,
		private float $total,
		private int $quantity = 1,
		private float $tax = 0.0
	) {}

	public function get_name() { return $this->name; }
	public function get_subtotal() { return $this->subtotal; }
	public function get_total() { return $this->total; }
	public function get_quantity() { return $this->quantity; }
	public function get_total_tax() { return $this->tax; }
	public function get_meta( $key, $single = true ) { return ''; }
	public function get_product() { return null; }
}

class Test_Docx_Alignment {
	const CENTER = 'center';
	const END = 'end';
}

class_alias( Test_Docx_Alignment::class, 'PhpOffice\PhpWord\SimpleType\Jc' );

class Test_Docx_Section {

	public array $rows = array();

	public function addTable( $style ) { return $this; }
	public function addRow() { $this->rows[] = array(); }
	public function addCell( $width, $style = array() ) { return $this; }
	public function addText( $text, $font = array(), $paragraph = array() ) { $this->rows[ array_key_last( $this->rows ) ][] = $text; }
	public function addTextBreak( $count ) {}
}

class Test_Docx_Maker extends HP_PDFI\DOCXMaker {

	public function __construct( HP_PDFI\Invoice $invoice ) {
		$this->invoice = $invoice;
		$this->order = $invoice->order;
	}

	protected function sanitizeText( $text, $label = '' ) { return (string) $text; }

	public function product_rows(): array {
		$section = new Test_Docx_Section();
		$this->addProductsTable( $section );
		return array_slice( $section->rows, 1 );
	}
}

function same( $expected, $actual, string $message ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function invoice_snapshot( HP_PDFI\Invoice $invoice ): array {
	return array(
		'items'       => $invoice->get_order_items(),
		'raw_items'   => $invoice->get_raw_order_items(),
		'docx_items'  => ( new Test_Docx_Maker( $invoice ) )->product_rows(),
		'totals'      => $invoice->get_totals(),
		'raw_totals'  => array_column( $invoice->get_raw_totals(), null, 'key' ),
		'order_total' => $invoice->get_order_total_amount(),
		'balance_due' => $invoice->get_balance_due_amount(),
	);
}

$goods = new WC_Order_Item_Product( 'SO-1', 100.00, 100.00, 2 );
$charge = new WC_Order_Item_Product( 'SO-2', 12.00, 12.00 );
$stock = new WC_Order_Item_Product( 'Stock', 30.00, 30.00 );
$roles = array( 101 => array( 'role' => 'goods' ), 202 => array( 'role' => 'shipping_charge' ) );
$stock_roles = array_replace( $roles, array( 101 => array( 'role' => 'stock' ) ) );
$classified = array( 'known' => true, 'is_special' => true, 'lines' => $roles );
$stock_classified = array_replace( $classified, array( 'lines' => $stock_roles ) );
$base_items = array( 101 => $goods, 202 => $charge );

// Each case supplies its order, the moved item IDs and the expected displayed amounts.
$fixtures = array(
	'A' => array(
		new WC_Order( array( 101 => $goods, 202 => new WC_Order_Item_Product( 'SO-2', 84.20, 84.20 ) ), 0.00, 184.20, $classified ),
		array( 202 ), 100.00, 84.20, 84.20,
	),
	'B' => array( new WC_Order( array( 101 => $stock, 202 => $charge ), 5.00, 47.00, $stock_classified ), array( 202 ), 30.00, 17.00, 12.00 ),
	'C' => array(
		new WC_Order( array(
			101 => new WC_Order_Item_Product( 'Stock', 100.00, 90.00 ),
			202 => new WC_Order_Item_Product( 'SO-2', 20.00, 18.00 ),
		), 0.00, 108.00, $stock_classified ),
		array( 202 ), 102.00, 18.00, 18.00,
	),
	'D' => array( new WC_Order( array(
		202 => new WC_Order_Item_Product( 'SO-2', 25.00, 25.00 ),
		303 => new WC_Order_Item_Product( 'Service fee', 4.00, 4.00 ),
	), 0.00, 29.00, array_replace( $classified, array( 'lines' => array(
		202 => array( 'role' => 'goods', 'stand_in' => true ),
		303 => array( 'role' => 'service_fee' ),
	) ) ) ), array() ),
	'E' => array( new WC_Order( $base_items, 0.00, 112.00, array_replace( $classified, array( 'is_special' => false ) ) ), array() ),
	'F' => array( new WC_Order( $base_items, 0.00, 112.00, array_replace( $classified, array( 'known' => false ) ) ), array() ),
	'G' => array( new WC_Order( $base_items, 0.00, 112.00, new Error( 'Core read failed' ) ), array() ),
	'H' => array(
		new WC_Order( array( 101 => $goods, 202 => new WC_Order_Item_Product( 'SO-2', 12.00, 12.00, tax: 1.20 ) ), 0.00, 113.20, $classified ),
		array( 202 ), 100.00, 12.00, 12.00,
	),
	'I' => array(
		new WC_Order( array(
			101 => new WC_Order_Item_Product( 'SO-1', 100.004, 90.004 ),
			202 => new WC_Order_Item_Product( 'SO-2', 12.004, 12.004 ),
		), 0.00, 102.01, $classified ),
		array( 202 ), 100.01, 12.00, 12.00,
	),
	'J' => array(
		new WC_Order( array( 101 => $goods, 202 => new WC_Order_Item_Product( 'SO-2', 12.005, 12.005 ) ), 0.00, 112.01, $classified ),
		array( 202 ), 100.00, 12.01, 12.01,
	),
	'K' => array( new WC_Order( array( 101 => $goods, 202 => new WC_Order_Item_Product( 'SO-2', -12.00, -12.00 ) ), 0.00, 88.00, $classified ), array() ),
	'L' => array( new WC_Order( array( 101 => $goods, 202 => new WC_Order_Item_Product( 'SO-2', 0.00, 0.00 ) ), 0.00, 100.00, $classified ), array() ),
	'missing lines' => array( new WC_Order( $base_items, 0.00, 112.00, array( 'known' => true, 'is_special' => true ) ), array() ),
	'non-array lines' => array( new WC_Order( $base_items, 0.00, 112.00, array_replace( $classified, array( 'lines' => 'unknown' ) ) ), array() ),
	'non-array result' => array( new WC_Order( $base_items, 0.00, 112.00, null ), array() ),
	'non-boolean known' => array( new WC_Order( $base_items, 0.00, 112.00, array_replace( $classified, array( 'known' => 1 ) ) ), array() ),
	'non-boolean special' => array( new WC_Order( $base_items, 0.00, 112.00, array_replace( $classified, array( 'is_special' => 1 ) ) ), array() ),
	'ineligible classifications' => array( new WC_Order( $base_items, 0.00, 112.00, array_replace( $classified, array( 'lines' => array(
		101 => 'shipping_charge',
		202 => array( 'role' => 'SHIPPING_CHARGE' ),
		'0202' => array( 'role' => 'shipping_charge' ),
		999 => array( 'role' => 'shipping_charge' ),
	) ) ) ), array() ),
	'multiple charges' => array(
		new WC_Order( array(
			101 => $goods,
			202 => new WC_Order_Item_Product( 'SO-2', 12.003, 12.003 ),
			303 => new WC_Order_Item_Product( 'Second SO-2', 5.003, 5.003 ),
		), 2.005, 119.02, array_replace( $classified, array( 'lines' => $roles + array( 303 => $roles[202] ) ) ) ),
		array( 202, 303 ), 100.00, 19.02, 17.01,
	),
);

if ( ( $argv[1] ?? '' ) === 'absent' ) {
	same( false, function_exists( 'hp_order_special_v1' ), 'Core classification is genuinely absent' );
	$baselines = array();
	foreach ( $fixtures as $case => list( $order ) ) {
		$invoice = new HP_PDFI\Invoice( $order );
		same( array(), $invoice->get_special_shipping_line_ids(), "$case absent charge IDs" );
		$baselines[ $case ] = invoice_snapshot( $invoice );
	}
	echo json_encode( $baselines, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION );
	exit( 0 );
} else {
	function hp_order_special_v1( $order ) {
		++$order->classification_calls;
		if ( $order->classification instanceof Throwable ) {
			throw $order->classification;
		}
		return $order->classification;
	}
}

$process = proc_open( array( PHP_BINARY, __FILE__, 'absent' ), array( 1 => array( 'pipe', 'w' ), 2 => STDERR ), $pipes );
if ( ! is_resource( $process ) ) {
	throw new RuntimeException( 'Could not start the absent-contract fixtures' );
}
$output = stream_get_contents( $pipes[1] );
fclose( $pipes[1] );
same( 0, proc_close( $process ), 'Absent-contract fixture process' );
$baselines = json_decode( $output, true, flags: JSON_THROW_ON_ERROR );

foreach ( $fixtures as $case => $fixture ) {
	list( $order, $moved_ids ) = $fixture;
	$invoice = new HP_PDFI\Invoice( $order );
	$actual = invoice_snapshot( $invoice );
	$expected = $baselines[ $case ];

	if ( $moved_ids ) {
		list( , , $subtotal, $shipping, $amount ) = $fixture;
		$keep_item = static fn( $item ) => ! in_array( $item['id'], $moved_ids, true );
		$kept_items = array_values( array_filter( $expected['items'], $keep_item ) );
		$kept_names = array_column( $kept_items, 'name' );
		$expected['items'] = $kept_items;
		$expected['raw_items'] = array_values( array_filter( $expected['raw_items'], $keep_item ) );
		$expected['docx_items'] = array_values( array_filter( $expected['docx_items'], static fn( $row ) => in_array( $row[0], $kept_names, true ) ) );
		$expected['raw_totals']['items_subtotal']['raw_value'] = $subtotal;
		$expected['raw_totals']['shipping']['raw_value'] = $shipping;
		$expected['totals']['items_subtotal']['value'] = wc_price( $subtotal );
		$expected['totals']['shipping']['value'] = wc_price( $shipping );
		same( $amount, $invoice->get_special_shipping_amount(), "$case charge amount" );
	}

	same( $order->get_total(), $actual['order_total'], "$case Order Total amount" );
	same( $order->get_total(), $actual['raw_totals']['order_total']['raw_value'], "$case Order Total row" );
	same( $order->get_total(), $actual['balance_due'], "$case Balance Due amount" );
	same( $order->get_total(), $actual['raw_totals']['balance_due']['raw_value'], "$case Balance Due row" );
	same( $moved_ids, $invoice->get_special_shipping_line_ids(), "$case charge IDs" );
	$printed_ids = array_column( $actual['items'], 'id' );
	$dropped_ids = array_values( array_diff( array_keys( $order->get_items() ), $printed_ids ) );
	same( $dropped_ids, $invoice->get_special_shipping_line_ids(), "$case DOCX skip list matches dropped item IDs" );
	same( 1, $order->classification_calls, "$case Core classification is memoised" );
	foreach ( $expected as $field => $value ) {
		same( $value, $actual[ $field ], "$case $field" );
	}
}

same( -12.00, $baselines['C']['raw_totals']['total_product_discount']['raw_value'], 'C Product Discount includes the charge line discount' );
same( 1.20, $baselines['H']['raw_totals']['tax']['raw_value'], 'H charge line tax stays in the Tax row' );

echo "Special-order shipping rows, item IDs, and unchanged totals and balances passed.\n";
