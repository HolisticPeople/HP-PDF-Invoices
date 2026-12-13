<?php
/**
 * Invoice Template
 * 
 * @var \HP_PDFI\Invoice $invoice
 * @var \WC_Order $order
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$printer_friendly = $invoice->printer_friendly;
$show_paid_price = $invoice->show_paid_price;
$logo_id = get_option( 'hp_pdfi_logo' );
if ( ! $logo_id ) {
	$wpo_settings = get_option( 'wpo_wcpdf_settings_general' );
	$logo_id = isset( $wpo_settings['header_logo'] ) ? $wpo_settings['header_logo'] : '';
}
$logo_url = $logo_id ? wp_get_attachment_url( $logo_id ) : '';

$shop_name = get_option( 'hp_pdfi_shop_name' );
if ( ! $shop_name ) {
	$shop_name = get_bloginfo( 'name' );
}

$shop_address = get_option( 'hp_pdfi_shop_address' );
if ( ! $shop_address ) {
	$wpo_settings = get_option( 'wpo_wcpdf_settings_general' );
	if ( isset( $wpo_settings['shop_address_line_1']['default'] ) ) {
		$shop_address = $wpo_settings['shop_address_line_1']['default'];
		if ( ! empty( $wpo_settings['shop_address_line_2']['default'] ) ) $shop_address .= "\n" . $wpo_settings['shop_address_line_2']['default'];
		$city_line = array_filter( array(
			$wpo_settings['shop_address_city']['default'] ?? '',
			$wpo_settings['shop_address_state']['default'] ?? '',
			$wpo_settings['shop_address_postcode']['default'] ?? '',
		) );
		if ( ! empty( $city_line ) ) $shop_address .= "\n" . implode( ' ', $city_line );
		if ( ! empty( $wpo_settings['shop_address_country']['default'] ) ) $shop_address .= "\n" . $wpo_settings['shop_address_country']['default'];
	}
}

$prefix = get_option( 'hp_pdfi_invoice_prefix', '' );
?>
<!DOCTYPE html>
<html>
<head>
	<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
	<style>
		body {
			font-family: 'dejavu sans', sans-serif;
			font-size: 10pt;
			color: #333;
			margin: 0;
			padding: 0;
		}
		table {
			width: 100%;
			border-collapse: collapse;
			margin-bottom: 20px;
		}
		th, td {
			padding: 4px 8px;
			text-align: left;
			vertical-align: top;
		}
		.header-table td {
			padding: 0;
			vertical-align: top;
		}
		.logo {
			max-height: 40px;
			max-width: 125px;
		}
		.shop-info {
			text-align: right;
			line-height: 1.2;
		}
		.document-type-label {
			font-size: 24pt;
			margin: 10px 0;
			<?php if ( ! $printer_friendly ) : ?>
			background: #000;
			color: #fff;
			padding: 10px;
			<?php endif; ?>
		}
		.document-type-label small {
			font-size: 10pt;
			margin-left: 8pt;
			vertical-align: middle;
		}
		.order-data-addresses td {
			width: 33%;
		}
		.order-data-addresses td table {
			margin-bottom: 0;
		}
		.order-data-addresses td table th {
			width: 55%;
			padding: 2px 4px;
			white-space: nowrap;
		}
		.order-data-addresses td table td {
			width: 45%;
			padding: 2px 4px;
			white-space: nowrap;
		}
		.order-details th {
			<?php if ( ! $printer_friendly ) : ?>
			background: #eee;
			<?php endif; ?>
			border-bottom: 2px solid #ccc;
		}
		.order-details td {
			border-bottom: 1px solid #eee;
		}
		.price-column {
			text-align: right;
			white-space: nowrap;
		}
		.quantity-column {
			text-align: center;
		}
		.totals-table {
			width: 100%;
			page-break-inside: avoid;
		}
		.totals-table th {
			text-align: right;
			width: 70%;
		}
		.totals-table td {
			text-align: right;
			font-weight: bold;
			width: 30%;
		}
		.discount-summary {
			margin-top: 30px;
			border-top: 1px solid #ccc;
			padding-top: 10px;
		}
		.discount-summary h3 {
			font-size: 12pt;
			margin-bottom: 5px;
		}
		.discount-line {
			font-weight: bold;
		}
		.totals-section th,
		.totals-section td {
			padding-top: 12px;
			border-bottom: none;
		}
		.totals-section th {
			text-align: left;
			font-size: 11pt;
			text-transform: uppercase;
			letter-spacing: 0.04em;
		}
		.totals-emphasis th,
		.totals-emphasis td {
			font-size: 11pt;
		}
		.strikethrough {
			text-decoration: line-through;
			color: #999;
			font-size: 0.9em;
		}
		.discount-badge {
			color: #4caf50;
			font-size: 0.85em;
		}
		.product-image {
			width: 40px;
			height: 40px;
			margin-right: 10px;
			vertical-align: middle;
		}
		<?php if ( $printer_friendly ) : ?>
		.logo {
			filter: grayscale(100%);
		}
		<?php endif; ?>
	</style>
</head>
<body>

<table class="header-table">
	<tr>
		<td>
			<?php if ( $logo_url ) : ?>
				<img src="<?php echo $logo_url; ?>" class="logo">
			<?php else : ?>
				<h2><?php echo $shop_name; ?></h2>
			<?php endif; ?>
		</td>
		<td class="shop-info">
			<strong><?php echo $shop_name; ?></strong><br>
			<?php echo nl2br( $shop_address ); ?>
		</td>
	</tr>
</table>

<h1 class="document-type-label">
	<?php _e( 'INVOICE', 'hp-pdf-invoices' ); ?>
	<?php if ( $invoice->is_paid_in_full() ) : ?>
		<small><?php echo esc_html( __( 'PAID', 'hp-pdf-invoices' ) ); ?></small>
	<?php endif; ?>
</h1>

<table class="order-data-addresses">
	<tr>
		<td>
			<h3><?php _e( 'Billing Address', 'hp-pdf-invoices' ); ?></h3>
			<?php echo $order->get_formatted_billing_address(); ?><br>
			<?php echo $order->get_billing_email(); ?><br>
			<?php echo $order->get_billing_phone(); ?>
		</td>
		<td>
			<h3><?php _e( 'Shipping Address', 'hp-pdf-invoices' ); ?></h3>
			<?php echo $order->get_formatted_shipping_address(); ?>
		</td>
		<td>
			<table>
				<tr>
					<th><?php _e( 'Invoice Number:', 'hp-pdf-invoices' ); ?></th>
					<td><?php echo $prefix . $order->get_order_number(); ?></td>
				</tr>
				<tr>
					<th><?php _e( 'Invoice Date:', 'hp-pdf-invoices' ); ?></th>
					<td><?php echo date_i18n( get_option( 'date_format' ) ); ?></td>
				</tr>
				<tr>
					<th><?php _e( 'Order Number:', 'hp-pdf-invoices' ); ?></th>
					<td><?php echo $order->get_order_number(); ?></td>
				</tr>
				<tr>
					<th><?php _e( 'Order Date:', 'hp-pdf-invoices' ); ?></th>
					<td><?php echo date_i18n( get_option( 'date_format' ), strtotime( $order->get_date_created() ) ); ?></td>
				</tr>
				<?php $payment_method = $invoice->get_payment_method_display(); ?>
				<?php if ( $payment_method !== '' ) : ?>
					<tr>
						<th><?php _e( 'Payment Method:', 'hp-pdf-invoices' ); ?></th>
						<td><?php echo esc_html( $payment_method ); ?></td>
					</tr>
				<?php endif; ?>
			</table>
		</td>
	</tr>
</table>

<table class="order-details">
	<thead>
		<tr>
			<th><?php _e( 'Product', 'hp-pdf-invoices' ); ?></th>
			<th class="quantity-column"><?php _e( 'Qty', 'hp-pdf-invoices' ); ?></th>
			<th class="price-column"><?php _e( 'Price', 'hp-pdf-invoices' ); ?></th>
			<th class="price-column"><?php _e( 'Total', 'hp-pdf-invoices' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $invoice->get_order_items() as $item ) : ?>
			<tr>
				<td>
					<?php if ( $item['image'] ) : ?>
						<img src="<?php echo $item['image']; ?>" class="product-image">
					<?php endif; ?>
					<strong><?php echo $item['name']; ?></strong><br>
					<small>SKU: <?php echo $item['sku']; ?></small>
				</td>
				<td class="quantity-column"><?php echo $item['quantity']; ?></td>
				<td class="price-column">
					<?php if ( $item['has_discount'] ) : ?>
						<?php echo $item['price']; ?>
						<span class="strikethrough"><?php echo $item['original_price']; ?></span>
						<?php if ( $item['discount_percent'] > 0 ) : ?>
							<br><span class="discount-badge">(<?php echo round( $item['discount_percent'] ); ?>% off)</span>
						<?php endif; ?>
					<?php elseif ( ! $show_paid_price ) : ?>
						<?php echo $item['original_price']; ?>
					<?php else : ?>
						<?php echo $item['price']; ?>
					<?php endif; ?>
				</td>
				<td class="price-column">
					<?php if ( $item['has_discount'] ) : ?>
						<?php echo $item['total']; ?>
						<span class="strikethrough"><?php echo $item['original_total']; ?></span>
					<?php elseif ( ! $show_paid_price ) : ?>
						<?php echo $item['original_total']; ?>
					<?php else : ?>
						<?php echo $item['total']; ?>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<table class="totals-table">
	<?php foreach ( $invoice->get_totals() as $total ) : ?>
		<?php if ( ! empty( $total['is_section'] ) ) : ?>
		<tr class="totals-section">
			<th colspan="2"><?php echo esc_html( $total['label'] ); ?></th>
		</tr>
		<?php else : ?>
		<tr class="<?php echo esc_attr( trim( ( isset( $total['class'] ) ? $total['class'] : '' ) . ' ' . ( ! empty( $total['bold'] ) ? 'totals-emphasis' : '' ) ) ); ?>">
			<th><?php echo $total['label']; ?></th>
			<td><?php echo $total['value']; ?></td>
		</tr>
		<?php endif; ?>
	<?php endforeach; ?>
</table>

<div style="clear: both;"></div>

<?php if ( $order->get_customer_note() ) : ?>
	<div class="customer-notes">
		<h3><?php _e( 'Customer Notes', 'hp-pdf-invoices' ); ?></h3>
		<?php echo nl2br( $order->get_customer_note() ); ?>
	</div>
<?php endif; ?>

</body>
</html>
