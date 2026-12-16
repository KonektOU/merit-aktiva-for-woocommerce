<?php
/**
 * Orders
 *
 * @package Merit Aktiva for WooCommerce
 * @author Konekt
 */

namespace Konekt\WooCommerce\Merit_Aktiva;

defined( 'ABSPATH' ) or exit;

class Orders {


	/**
	 * Integration instance
	 *
	 * @var \Konekt\WooCommerce\Merit_Aktiva\Integration
	 */
	public $integration;


	public function __construct( $integration ) {
		$this->integration = $integration;

		if ( $this->integration->have_api_credentials() ) {
			// Add "Submit again to Merit Aktiva".
			add_filter( 'woocommerce_order_actions', array( $this, 'add_order_view_action' ), 90, 1 );
			add_action( 'woocommerce_order_action_wc_' . $this->get_plugin()->get_id() . '_submit_order_action', array( $this, 'process_order_submit_action' ), 90, 1 );

			// Maybe create or delete invoice when order status is okay
			add_action( 'woocommerce_order_status_changed', array( $this, 'schedule_order_actions' ), 20, 3 );
			add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_delete_invoice' ), 21, 3 );
			add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_create_payment' ), 22, 3 );

			// Hook into scheduled order actions
			add_action( $this->get_plugin()->get_id() . '_scheduled_order_action', array( $this, 'maybe_create_invoice' ), 20, 3 );

			// Refund orders when needed
			add_action( 'woocommerce_order_refunded', array( $this, 'refund_order' ), 20, 2 );

			// Show order item warehouse location
			add_action( 'woocommerce_after_order_itemmeta', array( $this, 'show_warehouse_name' ), 10, 2 );

			// Add order ID column. Both order screens: the one built on posts,
			// and the one HPOS replaced it with - a shop can be on either, and
			// switching between them is a WooCommerce setting.
			add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_order_listing_columns' ) );
			add_filter( 'manage_shop_order_posts_custom_column', array( $this, 'show_order_listing_column' ), 10, 1 );

			add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_order_listing_columns' ) );
			add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'show_order_listing_column' ), 10, 2 );

			// Allow filtering orders with/without order ID
			add_action( 'restrict_manage_posts', array( $this, 'filter_orders_by_external_order_id' ), 20 );
			add_filter( 'request', array( $this, 'filter_orders_by_external_order_id_query' ) );
			add_filter( 'request', array( $this, 'filter_orders_by_warehouse_id_query' ) );

			add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( $this, 'filter_orders_by_external_order_id' ), 20, 2 );
			add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( $this, 'filter_orders_query_args' ) );

			// Validate products in cart, on both checkouts. The block checkout
			// never fires the classic validation hook - it validates through
			// the Store API - so a shop on the newer checkout was placing
			// orders for stock Merit no longer had.
			add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_cart_products_quantity' ), 10, 3 );
			add_action( 'woocommerce_store_api_cart_errors', array( $this, 'validate_store_api_cart' ), 10, 2 );

			// Add custom order var. Translated before the query reaches a data
			// store, so it works whichever store is holding the orders; the
			// filter below it is the one the posts store used to answer, kept
			// for anything asking that store directly.
			add_filter( 'woocommerce_order_query_args', array( $this, 'translate_custom_order_query_vars' ) );
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', array( $this, 'add_custom_order_query_var' ), 10, 2 );
		}
	}


	public function schedule_order_actions( $order_id, $order_old_status, $order_new_status ) {
		as_enqueue_async_action( $this->get_plugin()->get_id() . '_scheduled_order_action', compact( 'order_id', 'order_old_status', 'order_new_status' ), $this->get_plugin()->get_id() );
	}


	/**
	 * Undocumented function
	 *
	 * @param integer $item_id
	 * @param \WC_Order_Item_Product $item
	 *
	 * @return void
	 */
	public function show_warehouse_name( $item_id, $item ) {
		if ( ! is_callable( array( $item, 'get_product' ) ) ) {
			return;
		}

		$api_order = $this->get_api_order( $item->get_order() );

		if ( $api_order ) {
			foreach ( $api_order->Lines as $order_line ) {
				if ( ! empty( $order_line->ArticleCode ) ) {
					if ( $order_line->ArticleCode == $item->get_product()->get_sku() ) {
						printf( '<div class="wc-order-item-sku"><strong>%s:</strong> %s</div>', __( 'Warehouse', 'konekt-merit-aktiva' ), $this->get_plugin()->attach_warehouse_title( '', $order_line->LocationCode ) );

						break;
					}
				}
			}
		}
	}


	public function get_api_order( $order ) {
		$order_invoice_id = $this->get_plugin()->get_order_meta( $order, 'invoice_id' );

		if ( $order_invoice_id ) {
			if ( false === ( $api_order = $this->get_plugin()->get_cache( 'order_' . $order->get_id() ) ) ) {
				$api_order = $this->get_api()->get_order( $order->get_id() );

				if ( ! empty( $api_order->Lines ) ) {
					$this->get_plugin()->set_cache( 'order_' . $order->get_id(), $api_order, HOUR_IN_SECONDS );
				} else {
					$api_order = null;
				}
			}

			return $api_order;
		}

		return false;
	}


	public function add_order_view_action( $actions ) {
		// Add custom action
		$actions['wc_' . $this->get_plugin()->get_id() . '_submit_order_action'] = __( 'Submit order to Merit Aktiva', 'konekt-merit-aktiva' );

		return $actions;
	}


	/**
	 * Create invoice (if order status is okay)
	 *
	 * @param itneger $order_id
	 * @param string $order_old_status
	 * @param string $order_new_status
	 *
	 * @return void
	 */
	public function maybe_create_invoice( $order_id, $order_old_status, $order_new_status, $force = false ) {

		if ( 'yes' !== $this->integration->get_option( 'invoice_sync_allowed', 'no' ) ) {
			return;
		}

		$order      = wc_get_order( $order_id );
		$invoice_id = $this->get_plugin()->get_order_meta( $order, 'invoice_id' );

		$create_invoice = false;

		if ( $order_new_status === $this->integration->get_option( 'invoice_sync_status', 'processing' ) && 'yes' !== $this->integration->get_option( 'invoice_sync_onhold', 'no' ) ) {
			$create_invoice = true;
		}

		if ( 'on-hold' !== $order_old_status && $order_new_status === $this->integration->get_option( 'invoice_sync_status', 'processing' ) && 'yes' === $this->integration->get_option( 'invoice_sync_onhold', 'no' ) ) {
			$create_invoice = true;
		}

		if ( 'on-hold' === $order_new_status && 'yes' === $this->integration->get_option( 'invoice_sync_onhold', 'no' ) ) {
			$create_invoice = true;
		}

		if ( 'processing' !== $order_old_status && 'completed' === $order_new_status && ! $invoice_id ) {
			$create_invoice = true;
		}

		// An order that already has an invoice in Merit must not quietly get a
		// second one. Only the first of the conditions above asks whether there
		// is one, so an order moved back and forth between the sync status and
		// anything else - processing, on-hold, processing - invoiced itself
		// again each time, and the new invoice ID overwrote the old one, so
		// even deleting the duplicate was no longer possible from here.
		//
		// Sending it again on purpose still works: the order action passes
		// $force, and deleting the invoice clears the ID.
		if ( $invoice_id && ! $force ) {
			$create_invoice = false;
		}

		$create_invoice = apply_filters( 'wc_' . $this->get_plugin()->get_id() . '_create_invoice', $create_invoice, $order, $invoice_id );

		if ( true === $create_invoice ) {
			$this->get_api()->create_invoice( $order );
			$this->resync_order_products_stock( $order );
		}
	}


	/**
	 * Delete invoice (if order status is okay)
	 *
	 * @param integer $order_id
	 * @param string $order_old_status
	 * @param string $order_new_status
	 *
	 * @return void
	 */
	public function maybe_delete_invoice( $order_id, $order_old_status, $order_new_status ) {

		if ( 'yes' !== $this->integration->get_option( 'invoice_delete_cancelled', 'no' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( $order_new_status === 'cancelled' ) {
			$external_id = $this->get_plugin()->get_order_meta( $order, 'invoice_id' );

			if ( $external_id ) {
				$this->get_api()->delete_invoice( $order_id, $external_id );

				$this->get_plugin()->add_order_note(
					$order,
					sprintf(
						/* translators: %s: Merit Aktiva invoice ID */
						__( 'Order cancelled. Deleted invoice with ID %s.', 'konekt-merit-aktiva' ),
						$external_id
					)
				);

				$this->get_plugin()->remove_order_meta( $order, [ 'invoice_id', 'customer_id' ] );
				$this->resync_order_products_stock( $order );
			}
		}
	}


	/**
	 * Create payment for COD
	 *
	 * @param integer $order_id
	 * @param string $order_old_status
	 * @param string $order_new_status
	 *
	 * @return void
	 */
	public function maybe_create_payment( $order_id, $order_old_status, $order_new_status ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || ! in_array( $order->get_payment_method(), [ 'cod', 'bacs', 'cheque' ] ) ) {
			return;
		}

		if ( ( 'cod' === $order->get_payment_method() && $order_new_status === 'completed' ) ||
			( in_array( $order->get_payment_method(), [ 'bacs', 'cheque' ] ) && 'processing' === $order_new_status ) ) {

			$external_id    = $this->get_plugin()->get_order_meta( $order, 'invoice_id' );
			$create_payment = apply_filters( 'wc_' . $this->get_plugin()->get_id() . '_create_payment', true, $order_id, $external_id );

			if ( $create_payment && $external_id ) {
				$api_order = $this->get_api_order( $order );

				if ( $api_order && empty( $api_order->Payments ) ) {
					$bank_name = null;

					if ( ! empty( $replaced_bank_name = $this->integration->get_matching_bank_account( $order->get_payment_method() ) ) ) {
						$bank_name = $replaced_bank_name;
					}

					$payment = $this->get_api()->create_payment( $api_order->Header->InvoiceNo, $api_order->Header->ReferenceNo, $api_order->Header->TotalSum, $api_order->Header->CustomerName, $bank_name );

					if ( ! empty( $payment->InvoiceId ) ) {
						$this->get_plugin()->add_order_note(
							$order,
							__( 'Created payment.', 'konekt-merit-aktiva' )
						);
					}
				}
			}
		}
	}


	public function resync_order_products_stock( $order ) {
		foreach ( $order->get_items( [ 'line_item' ] ) as $order_item ) {
			if ( is_callable( array( $order_item, 'get_product' ) ) ) {

				$product = $order_item->get_product();

				if ( ! $product ) {
					continue;
				}

				$this->integration->manually_update_product_stock_data( $product->get_id() );
			}
		}
	}


	public function refund_order( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = new \WC_Order_Refund( $refund_id );

		$this->get_api()->create_invoice( $order, false, $refund );
		$this->resync_order_products_stock( $order );
	}


	public function process_order_submit_action( $order ) {
		if ( ! is_object( $order ) ) {
			$order = wc_get_order( $order );
		}

		// Submit manually. Forced, because this is somebody asking for it by
		// hand on an order that may well have been invoiced already.
		$this->maybe_create_invoice(
			$order->get_id(),
			$this->integration->get_option( 'invoice_sync_status', 'processing' ),
			$this->integration->get_option( 'invoice_sync_status', 'processing' ),
			true
		);
	}


	public function add_order_listing_columns( $columns ) {
		$new_columns = [];

		foreach ( $columns as $column_name => $column_info ) {

			if ( 'order_total' === $column_name ) {
				$new_columns[ $this->integration->id ]                = __( 'Merit Aktiva', 'konekt-merit-aktiva' );
				$new_columns[ $this->integration->id . '_warehouse' ] = __( 'Warehouse', 'konekt-merit-aktiva' );
			}

			$new_columns [ $column_name ] = $column_info;

		}

		return $new_columns;
	}


	/**
	 * @param string             $column Column being rendered.
	 * @param \WC_Order|null     $order  The order, on the HPOS screen. The posts
	 *                                   screen passes nothing and leaves it in
	 *                                   the global $post.
	 *
	 * @return void
	 */
	public function show_order_listing_column( $column, $order = null ) {
		global $post;

		if ( ! $order instanceof \WC_Order ) {
			$order = ( $post instanceof \WP_Post ) ? \wc_get_order( $post->ID ) : null;
		}

		if ( ! $order ) {
			return;
		}

		if ( $this->integration->id == $column ) {
			echo esc_html( (string) $this->get_plugin()->get_order_meta( $order, 'invoice_id' ) );
		}
		elseif ( $this->integration->id . '_warehouse' == $column ) {
			$wc_order  = $order;
			$api_order = $this->get_api_order( $wc_order );

			if ( $api_order ) {
				$warehouses = [];

				foreach ( $api_order->Lines as $location ) {
					$warehouses[] = $this->get_plugin()->attach_warehouse_title( '', $location->LocationCode );
				}

				$warehouses = array_filter( $warehouses );
				$warehouses = array_unique( $warehouses );

				echo esc_html( implode( ', ', $warehouses ) );
			}
		}
	}


	/**
	 * The classic checkout's validation.
	 *
	 * WooCommerce fires this with do_action( ..., $data, $errors ), so asking
	 * for them by reference warned twice on every checkout submission under
	 * PHP 8. Nothing is lost by taking them by value: $errors is a WP_Error
	 * object, and adding to it is what this does.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Errors so far.
	 *
	 * @return void
	 */
	public function validate_cart_products_quantity( $data, $errors ) {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}

		foreach ( $this->cart_stock_errors( WC()->cart ) as $message ) {
			$errors->add( 'out-of-stock', $message );
		}
	}


	/**
	 * The same validation, for the block checkout.
	 *
	 * The Store API validates the cart itself and hands round a WP_Error to
	 * fill in; anything added here stops the order being placed, the same way
	 * the classic checkout's errors do.
	 *
	 * @param \WP_Error $errors Errors so far.
	 * @param \WC_Cart  $cart   The cart being checked out.
	 *
	 * @return void
	 */
	public function validate_store_api_cart( $errors, $cart ) {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}

		foreach ( $this->cart_stock_errors( $cart ) as $message ) {
			$errors->add( 'out-of-stock', $message );
		}
	}


	/**
	 * Ask Merit what is actually in stock for everything in this cart.
	 *
	 * Shared by both checkouts so they cannot drift apart: whatever one of them
	 * refuses to sell, the other refuses too.
	 *
	 * @param \WC_Cart $cart Cart to check.
	 *
	 * @return array Messages, one per product that cannot be sold.
	 */
	private function cart_stock_errors( $cart ) {
		$messages = [];

		if ( 'yes' !== $this->integration->get_option( 'stock_sync_allowed', 'no' )
			|| 'yes' !== $this->integration->get_option( 'validate_checkout_stock', 'no' ) ) {
			return $messages;
		}

		if ( ! $cart instanceof \WC_Cart ) {
			return $messages;
		}

		foreach ( $cart->get_cart() as $cart_item ) {
			if ( empty( $cart_item['data'] ) || ! is_a( $cart_item['data'], 'WC_Product' ) ) {
				continue;
			}

			$product_id = $this->integration->get_wpml_original_post_id( $cart_item['data']->get_id() );
			$product    = wc_get_product( $product_id );

			if ( ! $product ) {
				continue;
			}

			// Update quantities
			$update_stock = $this->integration->manually_update_product_stock_data( $product );

			if ( ! $update_stock ) {
				continue;
			}

			$product_quantities = $this->integration->get_product_from_lookup_table( $product->get_sku() );
			$total_quantity     = ! empty( $product_quantities ) ? array_sum( wp_list_pluck( $product_quantities, 'stock_quantity' ) ) : 0;

			$product->set_stock_quantity( $total_quantity );
			$product->save();

			if ( $total_quantity <= 0 && ! $product->is_on_backorder() ) {
				$messages[] = sprintf(
					/* translators: %s: product name. */
					__( 'Sorry, "%s" is not in stock. Please edit your cart and try again. We apologize for any inconvenience caused.', 'woocommerce' ),
					$product->get_name()
				);
			}
		}

		return $messages;
	}


	/**
	 * @param string $order_type Order type, on the HPOS screen. The posts screen
	 *                           passes the post type it is filtering instead.
	 * @param string $which      Which end of the table the controls are being
	 *                           rendered at, on the HPOS screen.
	 *
	 * @return void
	 */
	public function filter_orders_by_external_order_id( $order_type = '', $which = 'top' ) {
		global $typenow;

		// The posts screen calls this with the post type it is showing and
		// leaves the same value in $typenow; the HPOS screen has no $typenow
		// and calls it once for each end of the table.
		$is_order_screen = 'shop_order' === $typenow || 'shop_order' === $order_type;

		if ( $is_order_screen && 'top' === $which ) {
			$action_name = $this->integration->id . '_order_id_filter';
			?>
			<select name="<?php echo esc_attr( $action_name ); ?>" id="dropdown_<?php echo esc_attr( $action_name ); ?>">
				<option value=""><?php esc_html_e( 'Show all orders', 'konekt-merit-aktiva' ); ?></option>

				<option value="1" <?php echo esc_attr( isset( $_GET[$action_name] ) ? selected( '1', $_GET[$action_name], false ) : '' ); ?>><?php esc_html_e( 'Merit Aktiva: Submitted', 'konekt-merit-aktiva' ) ?></option>
				<option value="0" <?php echo esc_attr( isset( $_GET[$action_name] ) ? selected( '0', $_GET[$action_name], false ) : '' ); ?>><?php esc_html_e( 'Merit Aktiva: Not submitted', 'konekt-merit-aktiva' ) ?></option>
			</select>

			<?php
			$warehouses  = $this->get_orders_warehouses();
			$action_name = $this->integration->id . '_warehouse_filter';
			?>

			<select name="<?php echo esc_attr( $action_name ); ?>" id="dropdown_<?php echo esc_attr( $action_name ); ?>">
				<option value=""><?php esc_html_e( 'Show all warehouses', 'konekt-merit-aktiva' ); ?></option>

				<?php foreach ( $warehouses as $warehouse_id ) : ?>
					<option value="<?php echo esc_attr( $warehouse_id ); ?>" <?php echo esc_attr( isset( $_GET[$action_name] ) ? selected( $warehouse_id, $_GET[$action_name], false ) : '' ); ?>><?php echo esc_html( $this->get_plugin()->attach_warehouse_title( '', $warehouse_id ) ) ?></option>
				<?php endforeach; ?>
			</select>
			<?php
		}
	}


	public function get_orders_warehouses() {
		global $wpdb;

		// Order meta is in wp_postmeta or in wp_wc_orders_meta depending on
		// which store the shop is on; WooCommerce will say which. Both tables
		// name the columns the same way.
		$table = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			? \Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_order_meta()
			: $wpdb->postmeta;

		$warehouses_ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from WooCommerce.
				"SELECT DISTINCT meta_value FROM {$table} WHERE meta_key = %s",
				$this->get_plugin()->get_meta_key( 'warehouse_id' )
			)
		);

		return array_unique( array_filter( (array) $warehouses_ids ) );
	}


	public function filter_orders_by_external_order_id_query( $vars ) {

		global $typenow;

		$action_name = $this->integration->id . '_order_id_filter';

		if ( 'shop_order' == $typenow && isset( $_GET[$action_name] ) && is_numeric( $_GET[$action_name] ) ) {

			$vars['meta_key'] = $this->get_plugin()->get_meta_key( 'invoice_id' );

			if ( 1 === (int) $_GET[$action_name] ) {
				$vars['meta_compare'] = '!=';
				$vars['meta_value']   = '';
			} elseif ( 0 === (int) $_GET[$action_name] ) {
				$vars['meta_compare'] = 'NOT EXISTS';
			}
		}

		return $vars;
	}


	public function filter_orders_by_warehouse_id_query( $vars ) {

		global $typenow;

		$action_name = $this->integration->id . '_warehouse_filter';

		if ( 'shop_order' == $typenow && isset( $_GET[$action_name] ) && is_numeric( $_GET[$action_name] ) ) {

			$vars['meta_key'] = $this->get_plugin()->get_meta_key( 'warehouse_id' );

			if ( ! empty( $_GET[ $action_name ] ) ) {
				$vars['meta_compare'] = '=';
				$vars['meta_value']   = $_GET[ $action_name ];
			}
		}

		return $vars;
	}


	/**
	 * Apply the two dropdowns to the HPOS orders list.
	 *
	 * The posts screen does this by adding meta_key/meta_value to the request;
	 * the HPOS list table builds its own query args and hands them here.
	 *
	 * @param array $args Query args the list table is about to run.
	 *
	 * @return array
	 */
	public function filter_orders_query_args( $args ) {

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading a filter the admin chose.
		$invoice_filter   = $this->integration->id . '_order_id_filter';
		$warehouse_filter = $this->integration->id . '_warehouse_filter';

		if ( isset( $_GET[ $invoice_filter ] ) && is_numeric( $_GET[ $invoice_filter ] ) ) {
			$args['meta_query'] = $args['meta_query'] ?? [];

			$args['meta_query'][] = 1 === (int) $_GET[ $invoice_filter ]
				? [
					'key'     => $this->get_plugin()->get_meta_key( 'invoice_id' ),
					'value'   => '',
					'compare' => '!=',
				]
				: [
					'key'     => $this->get_plugin()->get_meta_key( 'invoice_id' ),
					'compare' => 'NOT EXISTS',
				];
		}

		if ( ! empty( $_GET[ $warehouse_filter ] ) && is_numeric( $_GET[ $warehouse_filter ] ) ) {
			$args['meta_query'] = $args['meta_query'] ?? [];

			$args['meta_query'][] = [
				'key'     => $this->get_plugin()->get_meta_key( 'warehouse_id' ),
				'value'   => sanitize_text_field( wp_unslash( $_GET[ $warehouse_filter ] ) ),
				'compare' => '=',
			];
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $args;
	}


	/**
	 * Turn this plugin's own order query vars into meta queries.
	 *
	 * wc_get_orders( [ 'merit_aktiva_invoice_id' => 'any' ] ) used to be
	 * answered by a filter on the posts data store, so under HPOS the var was
	 * ignored and the query came back with every order in the shop. Doing it
	 * here, before the query reaches a store, works on both.
	 *
	 * @param array $args Query args.
	 *
	 * @return array
	 */
	public function translate_custom_order_query_vars( $args ) {

		foreach ( [ 'invoice_id', 'warehouse_id' ] as $key ) {
			$var = 'merit_aktiva_' . $key;

			if ( ! isset( $args[ $var ] ) ) {
				continue;
			}

			$value    = $args[ $var ];
			$meta_key = $this->get_plugin()->get_meta_key( $key );

			unset( $args[ $var ] );

			$args['meta_query'] = $args['meta_query'] ?? [];

			if ( '' === $value ) {
				$args['meta_query'][] = [
					'key'     => $meta_key,
					'compare' => 'NOT EXISTS',
				];
			} elseif ( 'any' === $value ) {
				$args['meta_query'][] = [
					'key'     => $meta_key,
					'value'   => '',
					'compare' => '!=',
				];
			} else {
				$args['meta_query'][] = [
					'key'     => $meta_key,
					'value'   => $value,
					'compare' => '=',
				];
			}
		}

		return $args;
	}


	public function add_custom_order_query_var( $query, $query_vars ) {
		if ( isset( $query_vars['merit_aktiva_invoice_id'] ) ) {
			if ( '' === $query_vars['merit_aktiva_invoice_id'] ) {
				$query['meta_query'][] = [
					[
						'key'     => $this->get_plugin()->get_meta_key( 'invoice_id' ),
						'compare' => 'NOT EXISTS',
					],
				];
			} elseif ( 'any' === $query_vars['merit_aktiva_invoice_id'] ) {
				$query['meta_query'][] = [
					[
						'key'     => $this->get_plugin()->get_meta_key( 'invoice_id' ),
						'value'   => '',
						'compare' => '!=',
					],
				];
			} else {
				$query['meta_query'][] = [
					'key'     => $this->get_plugin()->get_meta_key( 'invoice_id' ),
					'value'   => $query_vars['merit_aktiva_invoice_id'],
					'compare' => '=',
				];
			}
		}

		if ( isset( $query_vars['merit_aktiva_warehouse_id'] ) ) {
			if ( '' === $query_vars['merit_aktiva_warehouse_id'] ) {
				$query['meta_query'][] = [
					[
						'key'     => $this->get_plugin()->get_meta_key( 'warehouse_id' ),
						'compare' => 'NOT EXISTS',
					],
				];
			} elseif ( 'any' === $query_vars['merit_aktiva_warehouse_id'] ) {
				$query['meta_query'][] = [
					[
						'key'     => $this->get_plugin()->get_meta_key( 'warehouse_id' ),
						'value'   => '',
						'compare' => '!=',
					],
				];
			} else {
				$query['meta_query'][] = [
					'key'     => $this->get_plugin()->get_meta_key( 'warehouse_id' ),
					'value'   => $query_vars['merit_aktiva_warehouse_id'],
					'compare' => '=',
				];
			}
		}

		return $query;
	}


	/**
	 * Get plugin
	 *
	 * @return \Konekt\WooCommerce\Merit_Aktiva\Plugin
	 */
	protected function get_plugin() {
		return wc_konekt_woocommerce_merit_aktiva();
	}


	/**
	 * Get API connector
	 *
	 * @return \Konekt\WooCommerce\Merit_Aktiva\API
	 */
	protected function get_api() {
		return $this->integration->get_api();
	}


}