<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);

function __($text, $domain = '') { return $text; }
function wc_get_price_decimals() { return 2; }
function wc_price($value, $options = []) { return '$' . number_format($value, 2, '.', ','); }
function wp_json_encode($value) { return json_encode($value); }
function wp_strip_all_tags($value) { return strip_tags($value); }
function eao_calculate_total_item_level_discounts($order) { return 110.73; }

require_once dirname(__DIR__) . '/includes/Invoice.php';

class WC_Order {
    public function __construct(
        private array $lines,
        private float $total,
        private float $shipping = 0.0,
        private float $tax = 0.0,
        public array $meta = [],
        private array $coupons = [],
        private array $fees = [],
        private int $id = 42
    ) {}

    public function get_items($type = '') {
        return match ($type) {
            '', 'line_item' => $this->lines,
            'coupon' => $this->coupons,
            default => [],
        };
    }

    public function get_fees() { return $this->fees; }
    public function get_meta($key, $single = true, $context = 'view') { return $this->meta[$key] ?? ''; }
    public function get_id() { return $this->id; }
    public function get_status() { return 'pending'; }
    public function get_currency() { return 'USD'; }
    public function get_shipping_total() { return $this->shipping; }
    public function get_total_tax() { return $this->tax; }
    public function get_total() { return $this->total; }
    public function get_total_paid() { return 0.0; }
}

class WC_Order_Item_Product {
    public function __construct(private float $subtotal, private float $total, private array $meta = []) {}
    public function get_subtotal() { return $this->subtotal; }
    public function get_total() { return $this->total; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
}

class WC_Order_Item_Coupon {
    public function __construct(private string $code, private float $discount) {}
    public function get_code() { return $this->code; }
    public function get_discount() { return $this->discount; }
}

class WC_Order_Item_Fee {
    public function __construct(private string $name, private float $total, private array $meta = []) {}
    public function get_name() { return $this->name; }
    public function get_total() { return $this->total; }
    public function get_total_tax() { return 0.0; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
}

function same($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function rows_reconcile(HP_PDFI\Invoice $invoice): array {
    $rows = array_column($invoice->get_raw_totals(), null, 'key');
    same('items_subtotal', array_key_first($rows), 'Items Subtotal starts the statement');

    $sum = 0.0;
    foreach ($rows as $key => $row) {
        if ($key === 'order_total') {
            same(true, abs($sum - $row['raw_value']) <= 0.005, 'Rows reconcile for order ' . $invoice->order->get_id());
            return $rows;
        }
        $sum += $row['raw_value'] ?? 0.0;
    }

    throw new RuntimeException('Missing Order Total row');
}

$roundingLines = [
    [35.94, 30.55, '15.00'],
    [36, 30.60, '15.00'],
    [33.95, 28.86, '15.00'],
    [27, 22.95, '15.00'],
    [29.99, 25.49, '15.00'],
    [36, 30.60, '15.00'],
    [34.98, 29.73, '15.00'],
    [39.99, 33.99, '15.00'],
    [31.9, 27.12, '15.00'],
    [39.99, 33.99, '15.00'],
    [32.95, 29.66, '10.00', '1'],
    [46.41, 41.77, '10.00', '1'],
    [24, 20.40, '15.00'],
    [17.95, 15.26, '15.00'],
    [24, 20.40, '15.00'],
    [38.95, 33.11, '15.00'],
    [27, 14.00, '48.15', '1'],
    [18, 15.30, '15.00'],
    [71.95, 61.16, '15.00'],
    [20.56, 17.48, '0.00'],
    [37.5, 31.88, '0.00'],
];
$lines = [];
foreach ($roundingLines as $line) {
    [$subtotal, $total, $percent] = $line;
    $meta = ['_eao_item_discount_percent' => $percent];
    if (isset($line[3])) {
        $meta['_eao_exclude_global_discount'] = $line[3];
    }
    $lines[] = new WC_Order_Item_Product($subtotal, $total, $meta);
}
$order = new WC_Order($lines, 638.40, shipping: 44.10, meta: ['_eao_global_product_discount_percent' => '15.00'], id: 133989);
$invoice = new HP_PDFI\Invoice($order);
same(705.01, $invoice->get_items_total_gross_amount(), 'Order 133989 gross subtotal');
same(110.71, $invoice->get_total_product_discount_amount(), 'Order 133989 saved line discount');
same(594.30, $invoice->get_products_total_net_amount(), 'Order 133989 net products total');
same($order->get_total(), $invoice->get_order_total_amount(), 'Order 133989 charges total');
$rows = rows_reconcile($invoice);
same(-110.71, $rows['total_product_discount']['raw_value'], 'Order 133989 Product Discount row');
same($order->get_total(), $rows['order_total']['raw_value'], 'Order 133989 Order Total row');

$order->meta['_hp_payment_collection_status'] = 'paid';
$rows = rows_reconcile(new HP_PDFI\Invoice($order));
same(-638.40, $rows['payments_received']['raw_value'], 'Order 133989 Paid row');
same('Paid in Full', $rows['balance_due']['text_value'], 'Order 133989 marked-paid balance');

$excluded = ['_eao_exclude_global_discount' => '1'];
$order = new WC_Order([
    new WC_Order_Item_Product(83, 83, $excluded),
    new WC_Order_Item_Product(124.5, 124.5, $excluded),
    new WC_Order_Item_Product(199, 199, $excluded),
], 406.50, meta: ['_eao_global_product_discount_percent' => '18.00']);
$rows = rows_reconcile(new HP_PDFI\Invoice($order));
same(false, isset($rows['total_product_discount']), 'Excluded lines have no Product Discount row');
same($order->get_total(), $rows['order_total']['raw_value'], 'Excluded lines Order Total row');

$order = new WC_Order([
    new WC_Order_Item_Product(50, 40.00, ['_eao_item_discount_percent' => '20.00']),
    new WC_Order_Item_Product(110, 57.86),
], 97.86);
$invoice = new HP_PDFI\Invoice($order);
same(62.14, $invoice->get_total_product_discount_amount(), 'Hand-priced lines product discount');
$rows = rows_reconcile($invoice);
same(-62.14, $rows['total_product_discount']['raw_value'], 'Hand-priced lines Product Discount row');
same($order->get_total(), $rows['order_total']['raw_value'], 'Hand-priced lines Order Total row');

$pointsMeta = ['_ywpar_coupon_amount' => 5, '_ywpar_coupon_points' => 50];
$order = new WC_Order([
    new WC_Order_Item_Product(100, 90),
    new WC_Order_Item_Product(50, 45),
], 145.00, shipping: 10, meta: $pointsMeta, coupons: [new WC_Order_Item_Coupon('ywpar_discount_123', 5)]);
$invoice = new HP_PDFI\Invoice($order);
same(10.00, $invoice->get_total_product_discount_amount(), 'Points coupon is excluded from the product discount');
$rows = rows_reconcile($invoice);
same(-10.00, $rows['total_product_discount']['raw_value'], 'Points coupon Product Discount row');
same(-5.00, $rows['points_discount']['raw_value'], 'Points coupon Points row');
same($order->get_total(), $rows['order_total']['raw_value'], 'Points coupon Order Total row');

$order = new WC_Order([
    new WC_Order_Item_Product(100, 87),
    new WC_Order_Item_Product(50, 45),
], 142.00, shipping: 10, meta: $pointsMeta, coupons: [
    new WC_Order_Item_Coupon('YWPAR_discount_123', 5),
    new WC_Order_Item_Coupon('welcome10', 3),
]);
$invoice = new HP_PDFI\Invoice($order);
same(13.00, $invoice->get_total_product_discount_amount(), 'Ordinary coupon is included in the product discount');
$rows = rows_reconcile($invoice);
same(-13.00, $rows['total_product_discount']['raw_value'], 'Combined coupons Product Discount row');
same(-5.00, $rows['points_discount']['raw_value'], 'Combined coupons Points row');
same($order->get_total(), $rows['order_total']['raw_value'], 'Combined coupons Order Total row');

$order = new WC_Order([new WC_Order_Item_Product(200, 180)], 173.70, shipping: 12, tax: 7.20, fees: [
    new WC_Order_Item_Fee('Discount', -10),
    new WC_Order_Item_Fee('Handling', 4.50),
    new WC_Order_Item_Fee('Wallet credit', -20, ['_hp_wallet_fee_type' => 'store_credit']),
]);
$rows = rows_reconcile(new HP_PDFI\Invoice($order));
same(193.70, $rows['order_total']['raw_value'], 'Fees Order Total row before store credit');
same(-20.00, $rows['store_credit_applied']['raw_value'], 'Fees Store Credit row');
same($order->get_total(), $rows['balance_due']['raw_value'], 'Fees balance after store credit');

$order = new WC_Order([new WC_Order_Item_Product(20, 25.00)], 25.00);
$invoice = new HP_PDFI\Invoice($order);
same(25.00, $invoice->get_items_total_gross_amount(), 'Gross subtotal when the saved line total is higher');
$rows = rows_reconcile($invoice);
same(false, isset($rows['total_product_discount']), 'No Product Discount row when the line price increased');
same($order->get_total(), $rows['order_total']['raw_value'], 'Increased price Order Total row');

echo "Invoice totals reconcile with saved WooCommerce line amounts.\n";
