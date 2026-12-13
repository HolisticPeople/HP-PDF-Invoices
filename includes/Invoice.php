<?php
/**
 * Invoice Document Class
 * 
 * @package HP_PDF_Invoices
 * @version 1.2.19
 * @author Amnon Manneberg
 */
namespace HP_PDFI;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( 'HP_PDFI\Invoice' ) ) :

class Invoice {

	/**
	 * @var \WC_Order
	 */
	public $order;

	public $show_paid_price;
	public $printer_friendly;
	public $show_images;
	private $collection_snapshot_loaded = false;
	private $collection_snapshot = null;
	private ?array $special_shipping_line_ids = null;

	public function __construct( $order ) {
		$this->order = $order;

		// Load options from order meta, with overrides from $_GET for immediate preview
		// Default to FALSE (show original prices + discount breakdown like EAO)
		$this->show_paid_price   = $order->get_meta( '_hp_pdfi_show_paid_price' ) === 'yes';
		$this->printer_friendly = $order->get_meta( '_hp_pdfi_printer_friendly' ) === 'yes';
		$this->show_images       = $order->get_meta( '_hp_pdfi_show_images' ) !== 'no';

		if ( isset( $_GET['hp_pdfi_show_paid_price'] ) ) {
			$this->show_paid_price = $_GET['hp_pdfi_show_paid_price'] === 'yes';
		}
		if ( isset( $_GET['hp_pdfi_printer_friendly'] ) ) {
			$this->printer_friendly = $_GET['hp_pdfi_printer_friendly'] === 'yes';
		}
		if ( isset( $_GET['hp_pdfi_show_images'] ) ) {
			$this->show_images = $_GET['hp_pdfi_show_images'] === 'yes';
		}
	}

	/**
	 * Output PDF invoice
	 */
	public function output() {
		$this->output_pdf();
	}

	/**
	 * Get sanitized filename base with order number and customer name
	 *
	 * @return string
	 */
	protected function get_filename_base() {
		$order_number = $this->order->get_order_number();
		$customer_name = trim( $this->order->get_billing_first_name() . ' ' . $this->order->get_billing_last_name() );
		
		// Sanitize customer name for filename (remove special chars, replace spaces with dashes)
		$customer_name = sanitize_file_name( $customer_name );
		$customer_name = preg_replace( '/[^a-zA-Z0-9\-_]/', '', $customer_name );
		
		if ( empty( $customer_name ) ) {
			return 'invoice-' . $order_number;
		}
		
		return 'invoice-' . $order_number . '-' . $customer_name;
	}

	/**
	 * Output PDF invoice
	 */
	public function output_pdf() {
		$html = $this->get_html();
		$pdf_maker = new PDFMaker( $html );
		$pdf = $pdf_maker->output();

		if ( $pdf ) {
			$filename = $this->get_filename_base() . '.pdf';
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: inline; filename="' . $filename . '"' );
			echo $pdf;
		}
	}

	/**
	 * Output DOCX invoice
	 */
	public function output_docx() {
		// Clear any previous output that might corrupt the binary
		if ( ob_get_level() ) {
			ob_end_clean();
		}
		
		$docx_maker = new DOCXMaker( $this );
		$content = $docx_maker->output();

		if ( $content && $content !== false ) {
			$filename = $this->get_filename_base() . '.docx';
			
			// Ensure no output has been sent
			if ( headers_sent( $file, $line ) ) {
				error_log( "HP-PDF-Invoices: Headers already sent in $file on line $line" );
				wp_die( 'Error generating DOCX: Headers already sent.' );
			}
			
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Content-Length: ' . strlen( $content ) );
			header( 'Cache-Control: max-age=0' );
			header( 'Pragma: public' );
			
			echo $content;
			exit;
		} else {
			wp_die( 'Error generating DOCX document. Check the error log for details.' );
		}
	}

	/**
	 * Output Excel invoice
	 */
	public function output_xlsx() {
		$excel_maker = new ExcelMaker( $this );
		$content = $excel_maker->output();

		if ( $content ) {
			$filename = $this->get_filename_base() . '.xlsx';
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Content-Length: ' . strlen( $content ) );
			header( 'Cache-Control: max-age=0' );
			echo $content;
		}
	}

	public function get_html() {
		ob_start();
		$order = $this->order;
		$invoice = $this;
		include HP_PDFI_PATH . 'templates/invoice.php';
		return ob_get_clean();
	}

	public static function payment_method_display_for_order( $order ): string {
		$title = trim( (string) $order->get_payment_method_title() );
		if ( $title !== '' ) {
			return $title;
		}

		$method = (string) $order->get_payment_method();
		$callback = array( '\\HP_Core\\Services\\OrderPaymentDisplay', 'get_payment_method_label' );
		if ( $method !== '' && is_callable( $callback ) ) {
			$label = call_user_func( $callback, $method, '' );
			if ( is_string( $label ) && trim( $label ) !== '' && strcasecmp( $label, $method ) !== 0 ) {
				return $label;
			}
		}

		if ( ! function_exists( 'hp_core_order_collection_snapshot_v1' ) ) {
			return '';
		}
		try {
			$snapshot = \hp_core_order_collection_snapshot_v1( $order );
		} catch ( \Throwable $error ) {
			return '';
		}
		if ( ! is_array( $snapshot ) || ( $snapshot['contract_version'] ?? null ) !== '2.0'
			|| ( $snapshot['available'] ?? null ) !== true
			|| ( $snapshot['order_id'] ?? null ) !== (int) $order->get_id()
			|| ! is_array( $snapshot['evidence'] ?? null ) ) {
			return '';
		}

		$labels = array(
			'manual_check'         => __( 'Check', 'hp-pdf-invoices' ),
			'manual_bank_transfer' => __( 'Bank transfer', 'hp-pdf-invoices' ),
			'manual_cash'          => __( 'Cash', 'hp-pdf-invoices' ),
			'manual_other'         => __( 'Other', 'hp-pdf-invoices' ),
		);
		$net_by_source = array();
		$settled_sources = array();
		foreach ( $snapshot['evidence'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$source = $row['source'] ?? null;
			$kind = $row['kind'] ?? null;
			$amount = $row['amount_minor'] ?? null;
			if ( ! is_string( $source ) || ! isset( $labels[ $source ] )
				|| ! is_string( $kind ) || ! is_int( $amount ) || $amount < 0 ) {
				continue;
			}
			if ( $kind === 'settlement' ) {
				$settled_sources[ $source ] = $labels[ $source ];
				$net_by_source[ $source ] = ( $net_by_source[ $source ] ?? 0 ) + $amount;
			} elseif ( $kind === 'reversal' ) {
				$net_by_source[ $source ] = ( $net_by_source[ $source ] ?? 0 ) - $amount;
			}
		}

		$active_labels = array();
		foreach ( $settled_sources as $source => $label ) {
			if ( $net_by_source[ $source ] > 0 ) {
				$active_labels[] = $label;
			}
		}
		return implode( ', ', array_unique( $active_labels ) );
	}

	public function get_payment_method_display(): string {
		return self::payment_method_display_for_order( $this->order );
	}

	/** Get the line item IDs classified by Core as positive special-order shipping charges. */
	public function get_special_shipping_line_ids(): array {
		if ( $this->special_shipping_line_ids !== null ) {
			return $this->special_shipping_line_ids;
		}

		$this->special_shipping_line_ids = array();
		if ( ! function_exists( 'hp_order_special_v1' ) ) {
			return $this->special_shipping_line_ids;
		}

		try {
			$classification = \hp_order_special_v1( $this->order );
		} catch ( \Throwable $e ) {
			return $this->special_shipping_line_ids;
		}

		if ( ! is_array( $classification )
			|| ( $classification['known'] ?? null ) !== true
			|| ( $classification['is_special'] ?? null ) !== true
			|| ! is_array( $classification['lines'] ?? null ) ) {
			return $this->special_shipping_line_ids;
		}

		$items = $this->order->get_items();
		foreach ( $classification['lines'] as $item_id => $line ) {
			if ( is_int( $item_id ) && isset( $items[ $item_id ] ) && is_array( $line )
				&& ( $line['role'] ?? null ) === 'shipping_charge' && (float) $items[ $item_id ]->get_total() > 0 ) {
				$this->special_shipping_line_ids[] = $item_id;
			}
		}

		return $this->special_shipping_line_ids;
	}

	/** Get the rounded sum of the saved, discounted shipping charge lines. */
	public function get_special_shipping_amount(): float {
		$ids = $this->get_special_shipping_line_ids();
		if ( empty( $ids ) ) {
			return 0.0;
		}

		$amount = 0.0;
		foreach ( $this->order->get_items() as $item_id => $item ) {
			if ( in_array( (int) $item_id, $ids, true ) ) {
				$amount += (float) $item->get_total();
			}
		}

		return round( $amount, wc_get_price_decimals() );
	}

	public function get_order_items() {
		$items = $this->order->get_items();
		$ids = $this->get_special_shipping_line_ids();
		$data = array();

		foreach ( $items as $item_id => $item ) {
			if ( in_array( (int) $item_id, $ids, true ) ) {
				continue;
			}

			$product = $item->get_product();
			$line_total = $item->get_total();        // Paid total (after discounts)
			$line_subtotal = $item->get_subtotal();  // Original total (before discounts)
			$quantity = $item->get_quantity();
			
			// Calculate unit prices
			$paid_unit_price = $quantity > 0 ? $line_total / $quantity : 0;
			$original_unit_price = $quantity > 0 ? $line_subtotal / $quantity : 0;
			$has_discount = $line_total < $line_subtotal;

			// Get per-item discount percent from EAO meta (set by HP-Funnels for Special Offers)
			$discount_percent = (float) $item->get_meta( '_eao_item_discount_percent', true );

			$data[] = array(
				'id'               => $item_id,
				'name'             => $item->get_name(),
				'sku'              => $product ? $product->get_sku() : '',
				'quantity'         => $quantity,
				// Unit prices
				'price'            => \wc_price( $paid_unit_price, array( 'currency' => $this->order->get_currency() ) ),
				'original_price'   => \wc_price( $original_unit_price, array( 'currency' => $this->order->get_currency() ) ),
				// Line totals
				'total'            => \wc_price( $line_total, array( 'currency' => $this->order->get_currency() ) ),
				'original_total'   => \wc_price( $line_subtotal, array( 'currency' => $this->order->get_currency() ) ),
				'has_discount'     => $has_discount,
				'discount_percent' => $discount_percent,
				'image'            => $this->show_images ? $this->get_product_image( $product ) : '',
			);
		}

		return $data;
	}

	/**
	 * Clean shipping method name by removing carrier template markers like {{USPS}}
	 *
	 * @param string $method_name
	 * @return string
	 */
	public function clean_shipping_method( $method_name ) {
		return trim( preg_replace( '/\{\{[^}]+\}\}\s*/', '', $method_name ) );
	}

	public function get_product_image( $product ) {
		if ( ! $product ) return '';
		$image_id = $product->get_image_id();
		if ( ! $image_id ) return '';
		
		$image_path = get_attached_file( $image_id );
		if ( ! $image_path || ! file_exists( $image_path ) ) return '';

		// DomPDF needs local path or base64
		$type = pathinfo( $image_path, PATHINFO_EXTENSION );
		$data = file_get_contents( $image_path );
		return 'data:image/' . $type . ';base64,' . base64_encode( $data );
	}

	/**
	 * Get the applied store-credit amount for the order.
	 *
	 * @return float
	 */
	public function get_store_credit_applied() {
		if ( class_exists( '\HP_Core\Services\OrderPaymentDisplay' ) ) {
			return \HP_Core\Services\OrderPaymentDisplay::get_store_credit_applied( $this->order );
		}

		$split = $this->order->get_meta( '_hp_wallet_payment_split', true );
		if ( is_array( $split ) && ! empty( $split['store_credit'] ) ) {
			return round( max( 0, (float) $split['store_credit'] ), wc_get_price_decimals() );
		}

		$credit = (float) ( $this->order->get_meta( '_hp_wallet_credit_applied' ) ?: $this->order->get_meta( '_hp_rw_store_credit_applied' ) );
		if ( $credit > 0 ) {
			return round( $credit, wc_get_price_decimals() );
		}

		$total = 0.0;
		foreach ( $this->order->get_fees() as $fee ) {
			if ( $this->is_store_credit_fee( $fee ) ) {
				$total += abs( (float) $fee->get_total() );
			}
		}

		return round( $total, wc_get_price_decimals() );
	}

	/**
	 * Get the redeemed points count stored on the order.
	 *
	 * @return int
	 */
	public function get_points_redeemed_count() {
		if ( class_exists( '\HP_Core\Services\OrderPaymentDisplay' ) ) {
			$points = \HP_Core\Services\OrderPaymentDisplay::get_points_redeemed( $this->order );
			if ( $points > 0 ) {
				return $points;
			}
			return 0;
		}

		$split = $this->order->get_meta( '_hp_wallet_payment_split', true );
		if ( is_array( $split ) && ! empty( $split['points_redeemed'] ) ) {
			return (int) $split['points_redeemed'];
		}

		$points = (int) ( $this->order->get_meta( '_hp_wallet_points_redeemed' ) ?: $this->order->get_meta( '_hp_rw_points_redeemed' ) );
		if ( $points > 0 ) {
			return $points;
		}

		$points = (int) $this->order->get_meta( '_ywpar_coupon_points' );
		if ( $points > 0 ) {
			return $points;
		}

		return 0;
	}

	/**
	 * Get the monetary points discount stored on the order.
	 *
	 * @return float
	 */
	public function get_points_discount_amount() {
		if ( class_exists( '\HP_Core\Services\OrderPaymentDisplay' ) ) {
			$amount = \HP_Core\Services\OrderPaymentDisplay::get_points_discount( $this->order );
			if ( $amount > 0 ) {
				return $amount;
			}
			return 0.0;
		}

		$split = $this->order->get_meta( '_hp_wallet_payment_split', true );
		if ( is_array( $split ) && ! empty( $split['points_discount'] ) ) {
			return round( max( 0, (float) $split['points_discount'] ), wc_get_price_decimals() );
		}

		$points_amount = (float) (
			$this->order->get_meta( '_hp_wallet_points_discount' )
			?: $this->order->get_meta( '_hp_rw_points_discount' )
			?: $this->order->get_meta( '_ywpar_coupon_amount' )
		);
		if ( $points_amount > 0 ) {
			return round( $points_amount, wc_get_price_decimals() );
		}

		foreach ( $this->order->get_fees() as $fee ) {
			if ( $this->is_points_fee( $fee ) ) {
				return round( abs( (float) $fee->get_total() ), wc_get_price_decimals() );
			}
		}

		return 0.0;
	}

	/**
	 * Get the gross amount from the saved WooCommerce lines.
	 *
	 * Use the saved line totals plus the points coupon discount when that
	 * amount exceeds the saved line subtotals.
	 *
	 * @return float
	 */
	public function get_items_total_gross_amount() {
		$amounts = $this->get_saved_line_amounts();
		$decimals = wc_get_price_decimals();
		$gross = round( max( $amounts['subtotal'], $amounts['total'] + $amounts['points_coupon_discount'] ), $decimals );
		$shipping_amount = $this->get_special_shipping_amount();

		// Round the original subtotal before moving the rounded shipping amount.
		return $shipping_amount > 0 ? round( $gross - $shipping_amount, $decimals ) : $gross;
	}

	/**
	 * Get the product discount from the saved WooCommerce line subtotals and totals.
	 *
	 * Legacy points coupons appear separately on the invoice.
	 *
	 * @return float
	 */
	public function get_total_product_discount_amount() {
		$amounts = $this->get_saved_line_amounts();

		return max( 0.0, round( $amounts['line_discount'] - $amounts['points_coupon_discount'], wc_get_price_decimals() ) );
	}

	/**
	 * Sum the saved WooCommerce line amounts and points coupon discounts before rounding.
	 *
	 * @return array{subtotal:float,total:float,line_discount:float,points_coupon_discount:float}
	 */
	private function get_saved_line_amounts(): array {
		$subtotal = 0.0;
		$total = 0.0;
		$line_discount = 0.0;
		foreach ( $this->order->get_items() as $item ) {
			$line_subtotal = (float) $item->get_subtotal();
			$line_total = (float) $item->get_total();
			$subtotal += $line_subtotal;
			$total += $line_total;
			$line_discount += $line_subtotal - $line_total;
		}

		return array(
			'subtotal'               => $subtotal,
			'total'                  => $total,
			'line_discount'          => $line_discount,
			'points_coupon_discount' => $this->get_points_coupon_discount_amount(),
		);
	}

	/**
	 * Sum the discounts stored on legacy YITH points coupon items.
	 */
	private function get_points_coupon_discount_amount(): float {
		$total = 0.0;
		foreach ( $this->order->get_items( 'coupon' ) as $coupon ) {
			if ( method_exists( $coupon, 'get_code' ) && method_exists( $coupon, 'get_discount' )
				&& strncasecmp( (string) $coupon->get_code(), 'ywpar_', 6 ) === 0 ) {
				$total += (float) $coupon->get_discount();
			}
		}

		return $total;
	}

	/**
	 * Get additional non-wallet admin discounts stored as fee lines.
	 *
	 * @return float
	 */
	public function get_admin_discount_amount() {
		$discount_total = 0.0;
		foreach ( $this->order->get_fees() as $fee ) {
			$fee_total = (float) $fee->get_total();
			if ( $fee_total < 0 && ! $this->is_store_credit_fee( $fee ) && ! $this->is_points_fee( $fee ) ) {
				$discount_total += abs( $fee_total );
			}
		}

		return round( max( 0, $discount_total ), wc_get_price_decimals() );
	}

	/**
	 * Get additional non-wallet positive fee charges.
	 *
	 * @return float
	 */
	public function get_additional_charge_amount() {
		$charge_total = 0.0;

		foreach ( $this->order->get_fees() as $fee ) {
			$fee_total = (float) $fee->get_total();
			if ( $fee_total > 0 && ! $this->is_store_credit_fee( $fee ) && ! $this->is_points_fee( $fee ) ) {
				$charge_total += $fee_total;
			}
		}

		return round( max( 0, $charge_total ), wc_get_price_decimals() );
	}

	/**
	 * Get the saved WooCommerce line amounts net of the product discount.
	 *
	 * @return float
	 */
	public function get_products_total_net_amount() {
		return round(
			max( 0, $this->get_items_total_gross_amount() - $this->get_total_product_discount_amount() ),
			wc_get_price_decimals()
		);
	}

	/**
	 * Get discount breakdown for the order.
	 *
	 * @return array
	 */
	public function get_discount_summary() {
		$summary = array();
		$currency = $this->order->get_currency();

		$product_discount = $this->get_total_product_discount_amount();
		$admin_discount = $this->get_admin_discount_amount();
		$points_row = $this->get_points_discount_row( $this->get_points_discount_amount(), $this->get_saved_points_selection() );

		if ( $product_discount > 0.01 ) {
			$summary[] = array(
				'label' => __( 'Total Product Discount:', 'hp-pdf-invoices' ),
				'value' => '-' . \wc_price( $product_discount, array( 'currency' => $currency ) ),
				'raw'   => $product_discount,
			);
		}

		if ( $admin_discount > 0.01 ) {
			$summary[] = array(
				'label' => __( 'Admin Discount:', 'hp-pdf-invoices' ),
				'value' => '-' . \wc_price( $admin_discount, array( 'currency' => $currency ) ),
				'raw'   => $admin_discount,
			);
		}

		if ( $points_row !== null ) {
			$points_amount = abs( $points_row['raw_value'] ?? 0.0 );
			$summary[] = array(
				'label' => $points_row['label'],
				'value' => $points_row['text_value'] ?? '-' . \wc_price( $points_amount, array( 'currency' => $currency ) ),
				'raw'   => $points_amount,
			);
		}

		return $summary;
	}

	private function get_shipping_total_amount(): float {
		$decimals = wc_get_price_decimals();
		$native_shipping = round( (float) $this->order->get_shipping_total(), $decimals );
		$shipping_amount = $this->get_special_shipping_amount();

		return $shipping_amount > 0 ? round( $native_shipping + $shipping_amount, $decimals ) : $native_shipping;
	}

	/**
	 * Get the invoice charges total before payments and credits are applied.
	 *
	 * @return float
	 */
	public function get_order_total_amount() {
		$total = $this->get_items_total_gross_amount();
		$total -= $this->get_total_product_discount_amount();
		$total -= $this->get_admin_discount_amount();
		$total += $this->get_additional_charge_amount();
		$total += $this->get_shipping_total_amount();
		$total += round( (float) $this->order->get_total_tax(), wc_get_price_decimals() );

		return round( max( 0, $total ), wc_get_price_decimals() );
	}

	/**
	 * Get non-wallet payments received through the payment gateway/manual capture.
	 *
	 * @return float
	 */
	public function get_other_payments_received_amount() {
		$snapshot = $this->get_collection_snapshot();
		if ( $snapshot !== null ) {
			return $snapshot['cash_settled'] / pow( 10, $snapshot['minor_unit'] );
		}
		$marked_paid_cash = $this->get_marked_paid_cash_amount();
		if ( $marked_paid_cash !== null ) {
			return $marked_paid_cash;
		}
		$paid_total = 0.0;
		if ( method_exists( $this->order, 'get_total_paid' ) ) {
			$paid_total = (float) $this->order->get_total_paid();
		}

		return round( max( 0, $paid_total ), wc_get_price_decimals() );
	}

	/**
	 * Get the outstanding balance after payments and credits.
	 *
	 * @return float
	 */
	public function get_balance_due_amount() {
		$saved_points = $this->get_saved_points_selection();
		$saved_store_credit = $this->get_saved_store_credit();
		$order_total = $this->get_displayed_order_total( $this->get_points_discount_amount() + $saved_points['amount'] );
		$store_credit = $this->get_store_credit_applied() + $saved_store_credit;

		return $this->calculate_balance_due(
			$order_total,
			$store_credit,
			$this->get_marked_paid_cash_amount( $order_total, $store_credit ) ?? $this->get_other_payments_received_amount(),
			$saved_points['amount'],
			$saved_store_credit
		);
	}

	public function is_paid_in_full(): bool {
		return $this->get_order_total_amount() > 0 && $this->get_balance_due_amount() <= 0.005;
	}

	private function is_marked_paid(): bool {
		if ( ! method_exists( $this->order, 'get_meta' ) ) {
			return false;
		}
		$status = $this->order->get_meta( '_hp_payment_collection_status', true, 'edit' );
		return is_string( $status ) && strtolower( $status ) === 'paid';
	}

	/** Get the cash shown for a manually paid legacy invoice, if the fallback applies. */
	private function get_marked_paid_cash_amount( ?float $order_total = null, ?float $store_credit = null ): ?float {
		if ( $this->get_collection_snapshot() !== null || ! $this->is_marked_paid() ) {
			return null;
		}
		if ( $order_total === null ) {
			$saved_points = $this->get_saved_points_selection();
			$order_total = $this->get_displayed_order_total( $this->get_points_discount_amount() + $saved_points['amount'] );
		}
		$store_credit = $store_credit ?? ( $this->get_store_credit_applied() + $this->get_saved_store_credit() );

		return round( max( 0, $order_total - $store_credit ), wc_get_price_decimals() );
	}

	private function get_displayed_order_total( float $points_discount ): float {
		return round( max( 0, $this->get_order_total_amount() - $points_discount ), wc_get_price_decimals() );
	}

	private function calculate_balance_due( float $order_total, float $store_credit, float $other_payments, float $saved_points_amount, float $saved_store_credit ): float {
		$snapshot = $this->get_collection_snapshot();
		if ( $snapshot !== null ) {
			$outstanding = $snapshot['outstanding'] / pow( 10, $snapshot['minor_unit'] );
			return round( max( 0, $outstanding - $saved_points_amount - $saved_store_credit ), max( (int) $snapshot['minor_unit'], wc_get_price_decimals() ) );
		}
		if ( $this->is_marked_paid() ) {
			return 0.0;
		}

		return round( max( 0, $order_total - $store_credit - $other_payments ), wc_get_price_decimals() );
	}

	/** Optional, read-only Core Collection V2; never infer payment from status. */
	private function get_collection_snapshot() {
		if ( $this->collection_snapshot_loaded ) { return $this->collection_snapshot; }
		$this->collection_snapshot_loaded = true;
		if ( ! function_exists( 'hp_core_order_collection_snapshot_v1' ) ) { return null; }
		try {
			$snapshot = hp_core_order_collection_snapshot_v1( $this->order );
		} catch ( \Throwable $error ) {
			error_log( wp_json_encode( array( 'event' => 'hp_pdfi.collection.read_failed', 'order_id' => $this->order->get_id(), 'error_class' => get_class( $error ) ) ) );
			return null;
		}
		if ( ! is_array( $snapshot ) || ( $snapshot['contract_version'] ?? '' ) !== '2.0'
			|| ( $snapshot['available'] ?? false ) !== true
			|| ( $snapshot['order_id'] ?? 0 ) !== (int) $this->order->get_id()
			|| ! is_string( $snapshot['currency'] ?? null ) || strtolower( $snapshot['currency'] ) !== strtolower( $this->order->get_currency() )
			|| ! in_array( $snapshot['balance_state'] ?? '', array( 'unpaid', 'partially_paid', 'paid', 'overpaid', 'not_required' ), true )
			|| ( $snapshot['exception_codes'] ?? null ) !== array()
			|| ! is_int( $snapshot['minor_unit'] ?? null ) || $snapshot['minor_unit'] < 0 || $snapshot['minor_unit'] > 4
			|| ! is_int( $snapshot['cash_settled'] ?? null ) || $snapshot['cash_settled'] < 0
			|| ! is_int( $snapshot['outstanding'] ?? null ) || $snapshot['outstanding'] < 0 ) {
			return null;
		}
		$this->collection_snapshot = $snapshot;
		return $snapshot;
	}

	/**
	 * @param array{points:int,amount:float} $saved_points
	 */
	private function get_points_discount_row( float $redeemed_discount, array $saved_points ): ?array {
		$points_discount = $redeemed_discount + $saved_points['amount'];
		$points_count = $redeemed_discount > 0 ? $this->get_points_redeemed_count() : $saved_points['points'];
		$has_unvalued_points = $points_discount === 0.0 && $saved_points['points'] > 0;
		if ( $points_discount <= 0.01 && ! $has_unvalued_points ) {
			return null;
		}

		$row = array(
			'key'   => 'points_discount',
			'label' => $points_count > 0
				? sprintf( __( 'Points (%d points):', 'hp-pdf-invoices' ), $points_count )
				: __( 'Points:', 'hp-pdf-invoices' ),
			'class' => 'discount-line',
		);
		if ( $points_discount > 0.01 ) {
			$row['raw_value'] = -$points_discount;
		} else {
			$row['text_value'] = __( 'To be applied', 'hp-pdf-invoices' );
		}

		return $row;
	}

	/**
	 * Build the invoice statement rows used across invoice formats.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function get_invoice_statement_rows() {
		$rows = array();
		$product_discount = $this->get_total_product_discount_amount();
		$admin_discount = $this->get_admin_discount_amount();
		$additional_charge = $this->get_additional_charge_amount();
		$redeemed_discount = $this->get_points_discount_amount();
		$saved_points = $this->get_saved_points_selection();
		$saved_store_credit = $this->get_saved_store_credit();
		$store_credit = $this->get_store_credit_applied() + $saved_store_credit;
		$shipping_total = $this->get_shipping_total_amount();
		$tax_total = round( (float) $this->order->get_total_tax(), wc_get_price_decimals() );
		$order_total = $this->get_displayed_order_total( $redeemed_discount + $saved_points['amount'] );
		$marked_paid_cash = $this->get_marked_paid_cash_amount( $order_total, $store_credit );
		$other_payments = $marked_paid_cash ?? $this->get_other_payments_received_amount();
		$balance_due = $this->calculate_balance_due( $order_total, $store_credit, $other_payments, $saved_points['amount'], $saved_store_credit );

		$rows[] = array(
			'key'       => 'items_subtotal',
			'label'     => __( 'Items Subtotal:', 'hp-pdf-invoices' ),
			'raw_value' => $this->get_items_total_gross_amount(),
		);

		if ( $product_discount > 0.01 ) {
			$rows[] = array(
				'key'       => 'total_product_discount',
				'label'     => __( 'Product Discount:', 'hp-pdf-invoices' ),
				'raw_value' => -$product_discount,
				'class'     => 'discount-line',
			);
		}

		if ( $admin_discount > 0.01 ) {
			$rows[] = array(
				'key'       => 'admin_discount',
				'label'     => __( 'Discount:', 'hp-pdf-invoices' ),
				'raw_value' => -$admin_discount,
				'class'     => 'discount-line',
			);
		}

		$points_row = $this->get_points_discount_row( $redeemed_discount, $saved_points );
		if ( $points_row !== null ) {
			$rows[] = $points_row;
		}

		if ( $additional_charge > 0.01 ) {
			$rows[] = array(
				'key'       => 'additional_charge',
				'label'     => __( 'Additional Charge:', 'hp-pdf-invoices' ),
				'raw_value' => $additional_charge,
			);
		}

		$rows[] = array(
			'key'       => 'shipping',
			'label'     => __( 'Shipping:', 'hp-pdf-invoices' ),
			'raw_value' => $shipping_total,
		);

		if ( $tax_total > 0.01 ) {
			$rows[] = array(
				'key'       => 'tax',
				'label'     => __( 'Tax:', 'hp-pdf-invoices' ),
				'raw_value' => $tax_total,
			);
		}

		$rows[] = array(
			'key'       => 'order_total',
			'label'     => __( 'Order Total:', 'hp-pdf-invoices' ),
			'raw_value' => $order_total,
			'bold'      => true,
		);

		if ( $store_credit > 0.01 ) {
			$rows[] = array(
				'key'       => 'store_credit_applied',
				'label'     => __( 'Store Credit:', 'hp-pdf-invoices' ),
				'raw_value' => -$store_credit,
				'class'     => 'discount-line',
			);
		}

		$minimum_payment = $marked_paid_cash !== null ? 0.0 : 0.01;
		if ( $other_payments > $minimum_payment ) {
			$rows[] = array(
				'key'       => 'payments_received',
				'label'     => __( 'Paid:', 'hp-pdf-invoices' ),
				'raw_value' => -$other_payments,
				'class'     => 'discount-line',
			);
		}

		$balance_row = array(
			'key'   => 'balance_due',
			'label' => __( 'Balance Due:', 'hp-pdf-invoices' ),
			'bold'  => true,
		);
		if ( $balance_due <= 0.005 ) {
			$balance_row['text_value'] = __( 'Paid in Full', 'hp-pdf-invoices' );
		} else {
			$balance_row['raw_value'] = $balance_due;
		}
		$rows[] = $balance_row;

		return $rows;
	}

	public function get_totals() {
		$totals = array();
		$currency = $this->order->get_currency();

		foreach ( $this->get_invoice_statement_rows() as $row ) {
			if ( isset( $row['text_value'] ) ) {
				$formatted_value = $row['text_value'];
			} else {
				$raw_value = (float) $row['raw_value'];
				$formatted_value = \wc_price( abs( $raw_value ), array( 'currency' => $currency ) );
				if ( $raw_value < 0 ) {
					$formatted_value = '-' . $formatted_value;
				}
			}

			$totals[ $row['key'] ] = array(
				'label' => $row['label'],
				'value' => $formatted_value,
			);

			if ( ! empty( $row['bold'] ) ) {
				$totals[ $row['key'] ]['bold'] = true;
			}

			if ( ! empty( $row['class'] ) ) {
				$totals[ $row['key'] ]['class'] = $row['class'];
			}
		}

		return $totals;
	}

	/**
	 * Get raw order items data for Excel export
	 * Returns unformatted numeric values suitable for spreadsheet calculations
	 *
	 * @return array
	 */
	public function get_raw_order_items() {
		$items = $this->order->get_items();
		$ids = $this->get_special_shipping_line_ids();
		$data = array();

		foreach ( $items as $item_id => $item ) {
			if ( in_array( (int) $item_id, $ids, true ) ) {
				continue;
			}

			$product = $item->get_product();
			$line_total = (float) $item->get_total();
			$line_subtotal = (float) $item->get_subtotal();
			$quantity = (int) $item->get_quantity();
			
			// Actual paid price per unit
			$unit_price = $quantity > 0 ? $line_total / $quantity : 0;
			$original_unit_price = $quantity > 0 ? $line_subtotal / $quantity : 0;

			// Get per-item discount percent from EAO meta
			$discount_percent = (float) $item->get_meta( '_eao_item_discount_percent', true );

			$data[] = array(
				'id'                  => $item_id,
				'name'                => $item->get_name(),
				'sku'                 => $product ? $product->get_sku() : '',
				'quantity'            => $quantity,
				'unit_price'          => round( $unit_price, 2 ),
				'original_unit_price' => round( $original_unit_price, 2 ),
				'line_total'          => round( $line_total, 2 ),
				'line_subtotal'       => round( $line_subtotal, 2 ),
				'has_discount'        => $line_total < $line_subtotal,
				'discount_percent'    => $discount_percent,
			);
		}

		return $data;
	}

	/**
	 * Get raw totals data for Excel export
	 * Returns unformatted numeric values suitable for spreadsheet calculations
	 *
	 * @return array
	 */
	public function get_raw_totals() {
		$totals = array();

		foreach ( $this->get_invoice_statement_rows() as $row ) {
			if ( isset( $row['text_value'] ) ) {
				$totals[] = array( 'key' => $row['key'], 'label' => rtrim( $row['label'], ':' ), 'text_value' => wp_strip_all_tags( $row['text_value'] ) );
				continue;
			}

			$totals[] = array(
				'key'       => $row['key'],
				'label'     => rtrim( $row['label'], ':' ),
				'raw_value' => (float) $row['raw_value'],
			);
		}

		return $totals;
	}

	/**
	 * Check whether a fee item represents store credit.
	 *
	 * @param mixed $fee Fee item.
	 * @return bool
	 */
	private function is_store_credit_fee( $fee ) {
		if ( class_exists( '\HP_Core\Services\OrderPaymentDisplay' ) ) {
			return \HP_Core\Services\OrderPaymentDisplay::is_store_credit_fee( $fee );
		}

		return $fee instanceof \WC_Order_Item_Fee
			&& (
				(string) $fee->get_meta( '_hp_wallet_fee_type' ) === 'store_credit'
				|| strpos( strtolower( (string) $fee->get_name() ), 'store credit' ) !== false
			);
	}

	/**
	 * Check whether a fee item represents redeemed points.
	 *
	 * @param mixed $fee Fee item.
	 * @return bool
	 */
	private function is_points_fee( $fee ) {
		if ( class_exists( '\HP_Core\Services\OrderPaymentDisplay' ) ) {
			return \HP_Core\Services\OrderPaymentDisplay::is_points_fee( $fee );
		}

		return $fee instanceof \WC_Order_Item_Fee
			&& (
				(string) $fee->get_meta( '_hp_wallet_fee_type' ) === 'points'
				|| strpos( strtolower( (string) $fee->get_name() ), 'points' ) !== false
			);
	}

	/**
	 * Get the saved points count and its value before redemption.
	 *
	 * @return array{points:int,amount:float}
	 */
	private function get_saved_points_selection(): array {
		if ( ! $this->should_use_eao_pending_points_intent() || $this->get_points_discount_amount() > 0 ) {
			return array( 'points' => 0, 'amount' => 0.0 );
		}

		$raw_points = $this->order->get_meta( '_eao_pending_points_to_redeem', true );
		$points = $this->is_valid_selection_number( $raw_points, true ) ? (int) $raw_points : 0;
		$this->load_eao_points_calculator();
		if ( function_exists( 'eao_points_pending_redemption_discount' ) ) {
			try {
				$amount = (float) eao_points_pending_redemption_discount( $this->order );
			} catch ( \Throwable $error ) {
				$amount = 0.0;
			}
			if ( $amount > 0 ) {
				return array( 'points' => $points, 'amount' => round( $amount, wc_get_price_decimals() ) );
			}
		}

		$snapshot = $this->order->get_meta( '_eao_current_points_discount', true );
		if ( is_array( $snapshot )
			&& $this->is_valid_selection_number( $snapshot['points'] ?? null, true )
			&& $this->is_valid_selection_number( $snapshot['amount'] ?? null )
			&& (float) $snapshot['amount'] > 0 ) {
			return array( 'points' => $points ?: (int) $snapshot['points'], 'amount' => round( (float) $snapshot['amount'], wc_get_price_decimals() ) );
		}

		return array( 'points' => $points, 'amount' => 0.0 );
	}

	/**
	 * Load the EAO calculator when its admin page bootstrap has not run.
	 */
	private function load_eao_points_calculator(): void {
		if ( ! function_exists( 'eao_points_pending_redemption_discount' ) && defined( 'EAO_PLUGIN_DIR' ) ) {
			$eao_utility_file = EAO_PLUGIN_DIR . 'eao-utility-functions.php';
			if ( is_readable( $eao_utility_file ) ) {
				try {
					require_once $eao_utility_file;
				} catch ( \Throwable $error ) {
				}
			}
		}
	}

	private function get_saved_store_credit(): float {
		if ( ! $this->should_use_eao_pending_points_intent() || $this->get_store_credit_applied() > 0 ) {
			return 0.0;
		}

		$credit = $this->order->get_meta( '_eao_pending_store_credit_to_apply', true );
		return $this->is_valid_selection_number( $credit ) ? round( (float) $credit, wc_get_price_decimals() ) : 0.0;
	}

	private function is_valid_selection_number( $value, $whole = false ) {
		return is_numeric( $value ) && is_finite( (float) $value ) && (float) $value >= 0
			&& ( ! $whole || ( (float) $value < PHP_INT_MAX && floor( (float) $value ) === (float) $value ) );
	}

	/**
	 * Pending EAO points are only authoritative before the order is finalized.
	 *
	 * @return bool
	 */
	private function should_use_eao_pending_points_intent() {
		return in_array( $this->order->get_status(), array( 'pending', 'on-hold', 'auto-draft', 'draft' ), true );
	}
}

endif;
