<?php
/**
 * Integration
 *
 * @package Merit Aktiva for WooCommerce
 * @author Konekt
 */

namespace Konekt\WooCommerce\Merit_Aktiva;

use WC_Admin_Notices;

defined( 'ABSPATH' ) or exit;

class Integration extends \WC_Integration {


	/** @var Konekt\WooCommerce\Merit_Aktiva\API API handler instance */
	protected $api = null;

	protected $orders = null;


	/**
	 * Integration constructor
	 */
	public function __construct() {

		$this->id                 = 'merit_aktiva';
		$this->method_title       = __( 'Merit Aktiva', 'konekt-merit-aktiva' );
		$this->method_description = __( 'Supercharge your WooCommerce with Merit Aktiva integration for seamless orders data exchange.', 'konekt-merit-aktiva' );

		$this->init_form_fields();
		$this->init_settings();

		// Bind to the save action for the settings.
		add_action( 'woocommerce_update_options_integration_' . $this->id, [ $this, 'process_admin_options' ] );
		add_action( 'init', array( $this, 'init' ) );
		add_action( 'admin_init', array( $this, 'admin_init' ) );
		add_action( 'admin_notices', array( $this, 'api_failure_notice' ) );
		add_action( 'current_screen', array( $this, 'check_api_on_settings_screen' ) );

		if ( $this->have_api_credentials() ) {
			if ( 'yes' === $this->get_option( 'stock_product_tab', 'no' ) ) {
				add_filter( 'woocommerce_product_tabs', array( $this, 'add_product_stock_tab' ) );
			}
		}

		// Custom WC query
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( $this, 'add_custom_product_query_var' ), 10, 2 );

		// Add custom coupon data
		add_action( 'woocommerce_coupon_options', array( $this, 'add_coupon_giftcard_option' ) );
		add_action( 'woocommerce_coupon_options_save', array( $this, 'save_coupon_giftcard_option' ), 10, 2 );

		// Remove item_id from being duplicated
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( $this, 'remove_product_duplication_meta' ), 10, 1 );

		//
		add_action( 'wc_' . $this->get_plugin()->get_id() . '_updated', array( $this, 'clear_schedules_on_update' ) );
	}


	/**
	 * Set integration settings fields
	 *
	 * @return void
	 */
	/**
	 * The settings screen, in tabs.
	 *
	 * Six sections on one scroll is a lot to read past to reach the one being
	 * changed, and the sections were already marked out - every "title" field
	 * starts one. They are tabs now, with the section's own title as the label.
	 *
	 * Deliberately one form with everything in it, only one panel visible at a
	 * time. WooCommerce saves an integration by walking every field it knows
	 * and reading what was posted, and an unticked checkbox posts nothing at
	 * all - so a form carrying only the open tab would quietly switch off
	 * everything on the others.
	 *
	 * @return void
	 */
	public function admin_options() {
		$groups = $this->get_settings_groups();

		if ( count( $groups ) < 2 ) {
			parent::admin_options();

			return;
		}

		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );
		echo '<div><input type="hidden" name="section" value="' . esc_attr( $this->id ) . '" /></div>';

		$this->render_settings_tabs_assets();

		$first = key( $groups );

		echo '<h2 class="nav-tab-wrapper merit-aktiva-tabs">';

		foreach ( $groups as $key => $group ) {
			printf(
				'<a href="#%1$s" class="nav-tab%2$s" data-merit-tab="%1$s">%3$s</a>',
				esc_attr( $key ),
				$key === $first ? ' nav-tab-active' : '',
				esc_html( $group['title'] )
			);
		}

		echo '</h2>';

		foreach ( $groups as $key => $group ) {
			printf(
				'<div class="merit-aktiva-panel" id="%s"%s>',
				esc_attr( $key ),
				$key === $first ? '' : ' style="display:none"'
			);

			if ( ! empty( $group['description'] ) ) {
				echo wp_kses_post( wpautop( $group['description'] ) );
			}

			echo '<table class="form-table">' . $this->generate_settings_html( $group['fields'], false ) . '</table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce builds this.

			echo '</div>';
		}
	}


	/**
	 * The settings, split at every section heading.
	 *
	 * @return array group key => [ title, description, fields ].
	 */
	private function get_settings_groups() {
		$groups  = [];
		$current = null;

		foreach ( $this->get_form_fields() as $key => $field ) {

			// A heading starts a section, and becomes its tab. It is not
			// rendered again inside the panel it names.
			if ( isset( $field['type'] ) && 'title' === $field['type'] ) {
				$current = $key;

				$groups[ $current ] = [
					'title'       => $field['title'] ?? $key,
					'description' => $field['description'] ?? '',
					'fields'      => [],
				];

				continue;
			}

			// Anything before the first heading belongs with what follows it.
			if ( null === $current ) {
				$current = 'general';

				$groups[ $current ] = [
					'title'       => __( 'General', 'konekt-merit-aktiva' ),
					'description' => '',
					'fields'      => [],
				];
			}

			$groups[ $current ]['fields'][ $key ] = $field;
		}

		// A heading with nothing under it is not a tab.
		return array_filter( $groups, function ( $group ) {
			return ! empty( $group['fields'] );
		} );
	}


	/**
	 * What makes the tabs work. Small enough to keep here, and only printed on
	 * the one screen that has them.
	 *
	 * @return void
	 */
	private function render_settings_tabs_assets() {
		?>
		<style>
			/* WooCommerce indents .nav-tab-wrapper by 24px on its settings
			   screens - body.woocommerce_page_wc-settings .nav-tab-wrapper -
			   which leaves the first tab out of line with the heading and
			   everything under it. Matched selector, so it takes. */
			body.woocommerce_page_wc-settings .nav-tab-wrapper.merit-aktiva-tabs,
			.merit-aktiva-tabs { margin-bottom: 0; padding-left: 0; }
			.merit-aktiva-panel > .form-table:first-of-type { margin-top: .5em; }
			/* Settings read badly stretched across a wide monitor: a label on
			   the far left and its control on the far right, and the mapping
			   tables - which build a table of their own inside a field - worst
			   of all. */
			.merit-aktiva-panel { max-width: 1100px; }
			.merit-aktiva-panel .forminp table.form-table { max-width: 780px; }
			.merit-aktiva-panel .forminp table.form-table td { padding-right: 1em; }
			.merit-aktiva-panel h3.wc-settings-sub-title { margin-top: 1.5em; }
		</style>
		<script>
			( function () {
				var storageKey = 'meritAktivaSettingsTab';

				function show( id, remember ) {
					var tabs   = document.querySelectorAll( '.merit-aktiva-tabs .nav-tab' );
					var panels = document.querySelectorAll( '.merit-aktiva-panel' );
					var found  = false;

					panels.forEach( function ( panel ) {
						if ( panel.id === id ) { found = true; }
					} );

					if ( ! found ) { return; }

					tabs.forEach( function ( tab ) {
						tab.classList.toggle( 'nav-tab-active', tab.getAttribute( 'data-merit-tab' ) === id );
					} );

					panels.forEach( function ( panel ) {
						panel.style.display = panel.id === id ? '' : 'none';
					} );

					if ( remember ) {
						try { window.localStorage.setItem( storageKey, id ); } catch ( e ) {}
					}
				}

				document.addEventListener( 'DOMContentLoaded', function () {
					var tabs = document.querySelectorAll( '.merit-aktiva-tabs .nav-tab' );

					if ( ! tabs.length ) { return; }

					tabs.forEach( function ( tab ) {
						tab.addEventListener( 'click', function ( event ) {
							event.preventDefault();
							show( tab.getAttribute( 'data-merit-tab' ), true );
						} );
					} );

					// The tab asked for in the link, or the one last looked at -
					// saving sends the browser back here without either.
					var wanted = window.location.hash.replace( '#', '' );

					if ( ! wanted ) {
						try { wanted = window.localStorage.getItem( storageKey ) || ''; } catch ( e ) {}
					}

					if ( wanted ) { show( wanted, false ); }
				} );
			} )();
		</script>
		<?php
	}


	public function init_form_fields() {

		$this->form_fields = [

			// API configuration
			'api_section_title' => [
				'title' => __( 'API configuration', 'konekt-merit-aktiva' ),
				'type'  => 'title',
			],

			'api_localization' => [
				'title'   => __( 'Localization', 'konekt-merit-aktiva' ),
				'type'    => 'select',
				'options' => [
					'estonian' => __( 'Estonian', 'konekt-merit-aktiva' ),
					'finnish'  => __( 'Finnish', 'konekt-merit-aktiva' ),
					'polish'   => __( 'Polish', 'konekt-merit-aktiva' ),
				],
			],

			'api_id' => [
				'title'   => __( 'API ID', 'konekt-merit-aktiva' ),
				'type'    => 'text',
				'default' => '',
			],

			'api_key' => [
				'title'   => __( 'API key', 'konekt-merit-aktiva' ),
				'type'    => 'password',
				'default' => '',
			],

			// Invoices
			'invoices_section_title' => [
				'title' => __( 'Invoices configuration', 'konekt-merit-aktiva' ),
				'type'  => 'title',
			],

			'invoice_sync_allowed' => [
				'title'   => __( 'Invoices', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Allow sending invoices to Merit Aktiva', 'konekt-merit-aktiva' ),
			],

			'invoice_sync_status' => [
				'title'       => __( 'Order status', 'konekt-merit-aktiva' ),
				'type'        => 'select',
				'default'     => 'processing',
				'options'     => [
					'processing' => __( 'Processing', 'woocommerce' ),
					'completed'  => __( 'Completed', 'woocommerce' ),
				],
				'description' => __( 'This determines which order status is needed to be sent to Merit Aktiva', 'konekt-merit-aktiva' ),
			],

			'invoice_sync_onhold' => [
				'title'   => __( 'Sync on-hold', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Sync orders with on-hold status.', 'konekt-merit-aktiva' ),
			],

			'invoice_delete_cancelled' => [
				'title'   => __( 'Delete cancelled', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Delete invoices if order is marked as cancelled.', 'konekt-merit-aktiva' ),
			],

			'invoice_shipping_sku' => [
				'title'       => __( 'Shipping SKU', 'konekt-merit-aktiva' ),
				'type'        => 'text',
				'default'     => '',
			],

			'invoice_giftcard_sku' => [
				'title'       => __( 'Giftcard SKU', 'konekt-merit-aktiva' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'If order contains coupon with e-giftcard, then the coupon row will use this SKU.', 'konekt-merit-aktiva' ),
			],

			// Stock
			'stock_section_title' => [
				'title' => __( 'Stock management configuration', 'konekt-merit-aktiva' ),
				'type'  => 'title',
			],

			'stock_sync_allowed' => [
				'title'   => __( 'Stock management', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Allow syncing product stock with Merit Aktiva', 'konekt-merit-aktiva' ),
			],

			'primary_warehouse_id' => [
				'title'       => __( 'Primary warehouse ID', 'konekt-merit-aktiva' ),
				'type'        => 'text',
				'default'     => '',
			],

			'refund_warehouse_id' => [
				'title'       => __( 'Refund warehouse ID', 'konekt-merit-aktiva' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'All refunded products will be redirected there.', 'konekt-merit-aktiva' ),
			],

			'warehouses' => [
				'title'       => __( 'Warehouses', 'konekt-merit-aktiva' ),
				'type'        => 'textarea',
				'default'     => '',
				'description' => __( 'Warehouses IDs that will be used, each warehouse ID on new line. ID separated by colon, second half is title, for example 1:Main warehouse', 'konekt-merit-aktiva' ),
			],

			'stock_product_tab' => [
				'title'   => __( 'Stock location tab', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Adds custom product tab to show product availability by warehouse. Only with multiple warehouses.', 'konekt-merit-aktiva' ),
			],

			'validate_checkout_stock' => [
				'title'   => __( 'Check stock status on checkout', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Makes additional requests via API to check for latest stock status information.', 'konekt-merit-aktiva' ),
			],

			// Product
			'product_section_title' => [
				'title' => __( 'Product configuration', 'konekt-merit-aktiva' ),
				'type'  => 'title',
			],

			'product_sync_allowed' => [
				'title'   => __( 'Products', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Allow syncing product data with Merit Aktiva', 'konekt-merit-aktiva' ),
			],

			'product_create_allowed' => [
				'title'   => __( 'Create products', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Allow creating products to Merit Aktiva.', 'konekt-merit-aktiva' ),
			],

			// Advanced
			'advanced_section_title' => [
				'title' => __( 'Advanced configuration', 'konekt-merit-aktiva' ),
				'type'  => 'title',
			],

			'stock_refresh_rate' => [
				'title'       => __( 'Stock refresh rate', 'konekt-merit-aktiva' ),
				'type'        => 'number',
				'default'     => '15',
				'description' => __( 'How often (in minutes) product stock is fetched from API?', 'konekt-merit-aktiva' )
			],

			'product_refresh_rate' => [
				'title'       => __( 'Product refresh rate', 'konekt-merit-aktiva' ),
				'type'        => 'number',
				'default'     => '30',
				'description' => __( 'How often (in days) product data is fetched from API?', 'konekt-merit-aktiva' )
			],

			'sync_paused' => [
				'title'   => __( 'Pause sync', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Sync will be paused when this is checked.', 'konekt-merit-aktiva' ),
			],

			'sync_method' => [
				'title'   => __( 'Sync method', 'konekt-merit-aktiva' ),
				'type'    => 'select',
				'default' => 'cron',
				'options' => [
					'cron'       => __( 'Cron twice daily', 'konekt-merit-aktiva' ),
					'continuous' => __( 'Continuous', 'konekt-merit-aktiva' ),
					'relative'   => __( 'Relative', 'konekt-merit-aktiva' ),
					'on-demand'  => __( 'On demand', 'konekt-merit-aktiva' ),
				]
			],

			'save_api_messages_to_notes' => [
				'title'   => __( 'Messages', 'konekt-merit-aktiva' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'value'   => 'yes',
				'label'   => __( 'Save messages from API to order notes (privately).', 'konekt-merit-aktiva' ),
			],
		];

		if ( $this->have_api_credentials() ) {

			$this->form_fields['sync_product_stock'] = [
				'title'        => __( 'Sync stock', 'konekt-merit-aktiva' ),
				'type'         => 'manual_product_sync',
				'description'  => __( 'Manual sync for product stocks', 'konekt-merit-aktiva' ),
				'nonce'        => 'sync-product-stock',
				'button_title' => __( 'Sync now', 'konekt-merit-aktiva' ),
				'callback'     => [ $this, 'manual_product_stock_sync' ],
			];

			$this->form_fields['create_products'] = [
				'title'        => __( 'Create products', 'konekt-merit-aktiva' ),
				'type'         => 'manual_product_sync',
				'description'  => __( 'Create products to Merit Aktiva that are missing', 'konekt-merit-aktiva' ),
				'nonce'        => 'create-products',
				'button_title' => __( 'Create now', 'konekt-merit-aktiva' ),
				'callback'     => [ $this, 'manual_product_sync' ],
			];

			// Taxes
			$this->form_fields['taxes_section_title'] = [
				'title' => __( 'Taxes configuration', 'konekt-merit-aktiva' ),
				'type'  => 'title',
			];

			$this->form_fields['taxes'] = [
				'title'       => __( 'Taxes', 'konekt-merit-aktiva' ),
				'type'        => 'tax_mapping_table',
				'description' => __( 'Match all WooCommerce taxes with Merit Aktiva taxes. You can find TaxId from Merit Aktiva settings.', 'konekt-merit-aktiva' ),
			];

			$this->form_fields['zero_tax_account_code'] = [
				'title'       => __( 'Zero tax account code', 'konekt-merit-aktiva' ),
				'type'        => 'text',
				'description' => __( 'Invoice rows with zero tax rate will have this account code applied. If not set, then it is not used.', 'konekt-merit-aktiva' ),
			];

			$this->form_fields['payment_methods'] = [
				'title'       => __( 'Payment methods', 'konekt-merit-aktiva' ),
				'type'        => 'payment_methods_mapping_table',
				'description' => __( 'Map WooCommerce payment methods to Merit Aktiva banks.', 'konekt-merit-aktiva' ),
			];
		}
	}


	public function init() {
		$this->schedule_cron();

		$this->orders = $this->get_orders();

		// Add shipping method
		add_filter( 'woocommerce_shipping_methods', array( $this, 'load_shipping_method' ) );
	}


	/**
	 * Ask Merit something the moment this plugin's settings screen is opened.
	 *
	 * The screen makes API calls of its own while it renders, but notices are
	 * printed before that, so a shop opening the screen to find out what is
	 * wrong would have been told only on the next page load. One cheap read
	 * before the notices, and the screen says what is true right now.
	 *
	 * @return void
	 */
	public function check_api_on_settings_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen this is.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen this is.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if ( 'integration' !== $tab || $this->id !== $section || ! $this->have_api_credentials() ) {
			return;
		}

		$this->get_api()->get_banks();
	}


	/**
	 * Say plainly, in the admin, that Merit is not answering.
	 *
	 * Not dismissible on purpose: while this is showing, nothing at all is
	 * being exchanged with Merit. It goes away by itself the moment a request
	 * succeeds - and opening the settings screen is enough to try one.
	 *
	 * @return void
	 */
	public function api_failure_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$failure = $this->get_api_failure();

		if ( ! $failure ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
			esc_html( $this->get_plugin()->get_plugin_name() . ':' ),
			wp_kses_post( $this->api_failure_message( $failure ) )
		);
	}


	public function admin_init() {
		if ( isset( $_GET['update_source'] ) && $this->id === $_GET['update_source'] ) {
			do_action( 'konekt_merit_aktiva_update_product' );

			$product_id = sanitize_text_field( wp_unslash( $_GET['post'] ) );
			$update     = $this->manually_update_product_stock_data( $product_id );

			if ( true === $update ) {
				$this->get_plugin()->add_notice( 'product_update', __( 'Product updated.', 'konekt-merit-aktiva' ) );
			} else {
				$this->get_plugin()->add_notice( 'product_update', __( 'Product update failed.', 'konekt-merit-aktiva' ) );
			}
		}

		// Manual update handling
		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'add_product_update_data_field' ) );
	}


	public function manually_update_product_stock_data( $product_id ) {
		global $wpdb;

		$_product = wc_get_product( $product_id );

		if ( ! $_product ) {
			return false;
		}

		$products = [ $_product ];

		if ( $_product->is_type( 'variable' ) ) {
			foreach ( $_product->get_children() as $child ) {
				$variation = wc_get_product( $child );

				if ( $variation->get_sku() ) {
					$products[] = $variation;
				}
			}
		}

		if ( ! empty( $products ) ) {
			foreach ( $products as $product ) {
				foreach ( $this->get_warehouses( false ) as $warehouse ) {
					$item_stock           = $this->get_api()->get_item_stock( $product->get_sku(), $warehouse['id'] );
					$product_in_warehouse = $this->get_product_from_lookup_table( $product->get_sku(), $warehouse['id'] );

					if ( ! is_object( $item_stock ) || ! property_exists( $item_stock, 'InventoryQty' ) ) {
						$this->remove_product_from_lookup_table( $product->get_sku(), $warehouse['id'] );

						continue;
					}

					$product_data = [
						'product_type'   => $item_stock->Type,
						'stock_quantity' => $item_stock->InventoryQty,
						'item_id'        => $item_stock->ItemId,
						'uom_name'       => $item_stock->UnitofMeasureName,
						'sku'            => $product->get_sku(),
						'location_code'  => $warehouse['id'],
					];

					if ( $product_in_warehouse ) {
						$this->update_product_in_lookup_table( $product->get_sku(), $warehouse['id'], $product_data );

					} else {
						$this->add_product_to_lookup_table( $product_data );
					}

					$this->update_product_stock_data( $product );
				}
			}

			return true;
		}

		return false;
	}


	/**
	 * Fetch product from lookup table
	 *
	 * @param string $product_sku
	 * @param integer $warehouse_id
	 *
	 * @return array|null
	 */
	public function get_product_from_lookup_table( $product_sku, $warehouse_id = null ) {
		global $wpdb;

		if ( empty( $product_sku ) ) {
			return null;
		}

		if ( $warehouse_id ) {
			$product = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wc_merit_aktiva_product_lookup WHERE location_code = %d AND sku = %s", $warehouse_id, $product_sku ),
				ARRAY_A
			);
		} else {
			$product = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wc_merit_aktiva_product_lookup WHERE sku = %s", $product_sku ),
				ARRAY_A
			);
		}

		return $product;
	}


	public function get_product_uom_from_lookup_table( $product_sku ) {
		global $wpdb;

		if ( empty( $product_sku ) ) {
			return null;
		}

		// get_var()'s second argument is a column index, not an output format:
		// ARRAY_A was taken as one, matched no column, and this method answered
		// null for every product - so every invoice line went to Merit with the
		// default unit of measure instead of the product's own.
		$product_uom = $wpdb->get_var(
			$wpdb->prepare( "SELECT uom_name FROM {$wpdb->prefix}wc_merit_aktiva_product_lookup WHERE sku = %s LIMIT 1", $product_sku )
		);

		return $product_uom;
	}


	/**
	 * Update product in lookup table
	 *
	 * @param string $product_sku
	 * @param integer $warehouse_id
	 * @param array $data
	 *
	 * @return void
	 */
	public function update_product_in_lookup_table( $product_sku, $warehouse_id, $data ) {
		global $wpdb;

		$wpdb->update(
			"{$wpdb->prefix}wc_merit_aktiva_product_lookup",
			$data,
			[
				'location_code' => $warehouse_id,
				'sku'           => $product_sku,
			]
		);
	}


	/**
	 * Add product to lookup table
	 *
	 * @param string $product_sku
	 * @param array $data
	 *
	 * @return void
	 */
	public function add_product_to_lookup_table( $data ) {
		global $wpdb;

		$wpdb->insert(
			"{$wpdb->prefix}wc_merit_aktiva_product_lookup",
			$data,
		);
	}


	/**
	 * Removes product from lookup table
	 *
	 * @param string $product_sku
	 * @param integer $warehouse_id
	 *
	 * @return void
	 */
	public function remove_product_from_lookup_table( $product_sku, $warehouse_id ) {
		global $wpdb;

		$wpdb->delete(
			"{$wpdb->prefix}wc_merit_aktiva_product_lookup",
			[
				'location_code' => $warehouse_id,
				'sku'           => $product_sku,
			]
		);
	}


	public function update_product_stock_data( $product ) {
		$warehouses     = $this->get_warehouses( false );
		$total_quantity = 0;

		foreach ( $warehouses as $warehouse ) {

			$item_stock = $this->get_product_from_lookup_table( $product->get_sku(), $warehouse['id'] );

			if ( empty( $item_stock ) ) {
				$api_stock = $this->get_api()->get_item_stock( $product->get_sku(), $warehouse['id'] );

				if ( ! $api_stock ) {
					$this->get_plugin()->remove_product_meta( $product, [ 'item_id' ] );

					if ( $product->is_type( 'variable' ) ) {
						if ( ! $product->managing_stock() && $product->get_stock_status() == 'outofstock' ) {
							$product->set_stock_status( 'instock' );
						}
					}

					continue;
				} else {
					$item_stock = [
						'product_type'   => $api_stock->Type,
						'stock_quantity' => $api_stock->InventoryQty,
						'item_id'        => $api_stock->ItemId,
						'uom_name'       => $api_stock->UnitofMeasureName,
						'sku'            => $product->get_sku(),
						'location_code'  => $warehouse['id'],
					];

					$this->add_product_to_lookup_table( $item_stock );
				}
			}

			if ( $item_stock ) {
				if ( 'Laokaup' != $item_stock['product_type'] ) {
					$product->set_manage_stock( false );
					$product->set_stock_status( 'instock' );

					break;
				}

				// Manage stock
				if ( $product->is_type( 'variable' ) ) {
					$product->set_manage_stock( false );
					$product->set_stock_status( 'instock' );
				} else {
					$product->set_manage_stock( true );
				}

				// Save item ID
				$this->get_plugin()->add_product_meta( $product, 'item_id', $item_stock['item_id'] );

				if ( $item_stock['stock_quantity'] ) {
					$total_quantity += (int) $item_stock['stock_quantity'];
				}
			}
		}

		if ( $product->managing_stock() ) {

			if ( $total_quantity != $product->get_stock_quantity() ) {
				$product->set_stock_quantity( $total_quantity );
			}

			if ( $total_quantity > 0 && 'instock' !== $product->get_stock_status() ) {
				$product->set_stock_status( 'instock' );
			}

		}

		if ( ! empty( $product->get_changes() ) ) {
			$product->save();
		}
	}


	/**
	 * Load shipping method
	 *
	 * @param array $methods
	 *
	 * @since 1.0.2
	 *
	 * @return array
	 */
	public function load_shipping_method( $methods = [] ) {

		if ( empty( $this->get_warehouses() ) ) {
			return $methods;
		}

		if ( ! class_exists( $this->get_plugin()::SHIPPING_CLASS ) ) {
			require_once( $this->get_plugin()->get_plugin_path() . '/includes/Shipping_Method.php' );
		}

		$methods[ $this->get_plugin()::SHIPPING_METHOD_ID ] = $this->get_plugin()::SHIPPING_CLASS;

		return $methods;
	}

	public function is_continuous_sync_method() {

		return 'continuous' === $this->get_option( 'sync_method', 'on-demand' );
	}


	public function schedule_cron() {

		if ( 'no' === $this->get_option( 'sync_paused', 'no' ) ) {
			if ( 'cron' === $this->get_option( 'sync_method', 'on-demand' ) ) {
				foreach ( $this->get_warehouses( false ) as $key => $warehouse ) {
					$this->get_plugin()->schedule_action( 'cron_job', [ $warehouse, false ], DAY_IN_SECONDS / 2, time() + ( DAY_IN_SECONDS / 2 ) + ( ( HOUR_IN_SECONDS * $key ) + 1 ) );

					if ( wp_next_scheduled( 'konekt_merit_aktiva_cron_job', [ $warehouse ] ) ) {
						wp_clear_scheduled_hook( 'konekt_merit_aktiva_cron_job', [ $warehouse ] );
					}
				}
			}
			elseif ( $this->is_continuous_sync_method() ) {
				foreach ( $this->get_warehouses( false ) as $key => $warehouse ) {
					$this->get_plugin()->schedule_action( 'warehouse_update_job', [ $warehouse, false ], HOUR_IN_SECONDS, time() );
				}

				if ( ! $this->get_plugin()->has_scheduled_action( 'continuous_job', [] ) ) {
					$this->get_plugin()->schedule_action( 'continuous_job' , [], 1 * MINUTE_IN_SECONDS );
				}
			}
		} else {
			$this->unschedule_all_crons();
		}

		// Action Scheduler
		$this->get_plugin()->hook_action( 'warehouse_update_job', array( $this, 'update_warehouses_job_hook' ) );
		$this->get_plugin()->hook_action( 'continuous_job', array( $this, 'continuous_job_hook' ) );
		$this->get_plugin()->hook_action( 'cron_job', array( $this, 'cron_hook' ) );
		$this->get_plugin()->hook_action( 'manual_product_update', array( $this, 'cron_hook' ) );
		$this->get_plugin()->hook_action( 'product_update', array( $this, 'cron_products_hook' ) );
		$this->get_plugin()->hook_action( 'create_chunk_of_products', array( $this, 'as_action_create_chunk_of_products' ), 10, 3 );
		$this->get_plugin()->hook_action( 'end_of_product_creation_message', array( $this, 'as_action_end_of_product_creation_message' ) );
	}


	public function unschedule_all_crons() {
		$this->get_plugin()->unschedule_all_actions( 'warehouse_update_job' );
		$this->get_plugin()->unschedule_all_actions( 'continuous_job' );
		$this->get_plugin()->unschedule_all_actions( 'cron_job' );
	}


	public function clear_schedules_on_update() {
		$this->unschedule_all_crons();

		$this->get_plugin()->unschedule_all_actions( 'product_update' );

		$this->update_option( 'continuous_warehouse', null );
		$this->update_option( 'continuous_page_num', 1 );
	}


	public function cron_hook( $warehouse, $manual_update = false, $update_products = true ) {

		$this->get_plugin()->log( 'Starting cron' );

		if ( true === $manual_update ) {
			$this->get_plugin()->unschedule_all_actions( 'product_update' );
			$this->get_plugin()->add_notice( 'manual_stock_sync', sprintf( __( 'Updating warehouse "%s" data.', 'konekt-merit-aktiva' ), $warehouse['title'] ) );
		}

		$time_start       = microtime( true );
		$update_warehouse = $this->update_warehouse_products( true, [ $warehouse ] );

		if ( $update_warehouse && $update_products ) {
			$this->get_plugin()->unschedule_all_actions( 'product_update' );
			$this->get_plugin()->schedule_action( 'product_update', [ 1, $manual_update ] );
		}

		$time_end = microtime( true );

		$this->get_plugin()->log( sprintf( 'Ending cron: %s sec duration', ( $time_end - $time_start ) ) );

	}


	public function update_warehouses_job_hook( $warehouse ) {
		$this->update_warehouse_products( true, [ $warehouse ] );
	}


	public function continuous_job_hook() {
		$warehouses        = $this->get_warehouses( false );
		$current_warehouse = (int) $this->get_plugin()->get_option( 'continuous_warehouse' );
		$page              = (int) $this->get_plugin()->get_option( 'continuous_page_num' ) ?: 1;

		if ( ( empty( $current_warehouse ) && -1 != $current_warehouse ) && ! empty( $warehouses ) ) {
			$current_warehouse = reset( $warehouses )['id'];
		}

		if ( -1 === $current_warehouse ) {
			// Update products
			$update = $this->cron_products_hook( $page, false );

			if ( true === $update ) {
				// Finished updates.
				// The id, as everywhere else this option is written and as the
				// (int) cast that reads it expects - not the whole warehouse.
				$this->get_plugin()->update_option( 'continuous_warehouse', ! empty( $warehouses ) ? reset( $warehouses )['id'] : -1 );
				$this->get_plugin()->update_option( 'continuous_page_num', 1 );
			} elseif ( false === $update ) {
				// Not finished yet.
				$this->get_plugin()->update_option( 'continuous_warehouse', -1 );
				$this->get_plugin()->update_option( 'continuous_page_num', $page + 1 );
			} else {
				// We are stuck somehow
			}
		} elseif ( $current_warehouse ) {
			$next_warehouse = false;
			$found_current  = false;

			foreach ( $warehouses as $warehouse ) {
				if ( $warehouse['id'] == $current_warehouse ) {
					$found_current = true;

					$this->get_plugin()->log_action( sprintf( __( 'Updating %s warehouse products.', 'konekt-merit-aktiva' ), $warehouse['title'] ), 'update-products' );

					$this->update_warehouse_products( true, [ $warehouse ] );
				} elseif ( true === $found_current && false === $next_warehouse ) {
					$next_warehouse = $warehouse;

					break;
				}
			}

			if ( false === $next_warehouse ) {
				$this->get_plugin()->update_option( 'continuous_warehouse', -1 );
			} else {
				$this->get_plugin()->update_option( 'continuous_warehouse', $next_warehouse['id'] );
			}
		}
	}


	public function cron_products_hook( $page = 1, $manual_update = false ) {
		$this->get_plugin()->log_action( sprintf( 'Fetching products for an update, page %d.', $page ), 'update-products' );

		// Remove existing product updates
		$this->get_plugin()->unschedule_all_actions( 'product_update' );

		$args = [
			'type'     => array_merge( [ 'variation' ], array_keys( wc_get_product_types() ) ),
			'return'   => 'ids',
			'limit'    => 100,
			'order'    => 'ASC',
			'orderby'  => 'ID',
			'status'   => 'publish',
			'paginate' => true,
			'page'     => $page,
		];

		if ( function_exists( 'pll_default_language' ) ) {
			$args['lang'] = pll_default_language();
		}

		$results = wc_get_products( $args );

		foreach ( $results->products as $product_id ) {
			$product_id = $this->get_wpml_original_post_id( $product_id );
			$product    = wc_get_product( $product_id );

			if ( $product ) {
				if ( ! $product->is_type( 'external' ) ) {
					$this->update_product_stock_data( $product );
				}
			}
		}

		// Show informational notice
		if ( true === $manual_update ) {
			$this->get_plugin()->add_notice( 'manual_stock_sync', sprintf( 'Updated %d products, page %d of %d. Total products %d.', count( $results->products ), $page, $results->max_num_pages, $results->total ) );
		}

		$this->get_plugin()->log_action( sprintf( __( 'Updated %d products, page %d of %d. Total products %d.', 'konekt-merit-aktiva' ), count( $results->products ), $page, $results->max_num_pages, $results->total ), 'update-products' );

		if ( $results->max_num_pages > $page ) {

			if ( ! $this->is_continuous_sync_method() ) {
				$this->get_plugin()->schedule_action( 'product_update', [ $page + 1 ] );
			}

			return false;
		}
		elseif ( $results->max_num_pages == $page ) {
			$this->get_plugin()->log_action( sprintf( 'End of product updates. Updated total of %d.', $results->total ), 'update-products' );

			if ( true === $manual_update ) {
				$this->get_plugin()->add_notice( 'manual_stock_sync', __( 'Finished product stock syncing.', 'konekt-merit-aktiva' ) );
			}

			return true;
		}

		return false;
	}


	public function get_product_id_by_sku( $product_sku ) {
		$product  = null;
		$products = wc_get_products( [
			'sku'     => $product_sku,
			'limit'   => 1,
			'type'    => array_merge( [ 'variation' ], array_keys( wc_get_product_types() ) ),   // also search for variations
			'return'  => 'ids',
		] );

		if ( $products && 1 === count( $products ) ) {
			$product = reset( $products );
			$product = $this->get_wpml_original_post_id( $product );
		}

		return $product;
	}


	public function get_wpml_original_post_id( $post_id, $type = 'post_product' ) {
		global $sitepress;

		if ( $sitepress && defined( 'ICL_LANGUAGE_CODE' ) ) {
			$trid         = $sitepress->get_element_trid( $post_id, $type );
			$translations = $sitepress->get_element_translations( $trid, $type );

			if ( ! empty( $translations ) ) {
				foreach ( $translations as $translation ) {
					if ( $translation->original ) {
						$post_id = $translation->element_id;

						break;
					}
				}
			}
		} elseif ( function_exists( 'pll_get_post' ) ) {
			return pll_get_post( $post_id, pll_default_language() );
		}

		return $post_id;
	}


	public function get_warehouse_products( $warehouse_id ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wc_merit_aktiva_product_lookup WHERE location_code = %d", $warehouse_id ),
			ARRAY_A
		);
	}


	public function update_warehouse_products( $clear_cache = false, $warehouses = [] ) {
		global $wpdb;

		if ( empty( $warehouses ) ) {
			$warehouses = $this->get_warehouses( false );
		}

		$updated = false;

		foreach ( $warehouses as $warehouse ) {

			if ( true === $clear_cache ) {
				$products_in_warehouse = false;
			} else {
				$products_in_warehouse = $this->get_warehouse_products( $warehouse['id'] );
			}

			if ( empty( $products_in_warehouse ) ) {

				$this->get_plugin()->log( sprintf( 'Updating products source data in warehouse %s (%s)', $warehouse['title'], $warehouse['id'] ) );

				// Ask before clearing. The old order emptied the table first,
				// so an API call that failed - a timeout, an expired key, Merit
				// being down - left the warehouse with no stock data at all,
				// and every product then asked the same failing API one at a
				// time. Stale numbers are worth more than none.
				$api_products = $this->get_api()->get_products_in_warehouse( $warehouse['id'] );

				if ( empty( $api_products ) ) {
					$this->get_plugin()->log( sprintf( 'Merit returned no products for warehouse %s (%s); keeping what is already stored.', $warehouse['title'], $warehouse['id'] ) );

					continue;
				}

				$cleaned_data = [];

				$this->get_plugin()->log( sprintf( 'Cleaning up products data in %s (%s)', $warehouse['title'], $warehouse['id'] ) );

				if ( $api_products ) {
					foreach ( $api_products as $product ) {
						if ( empty( $product->Code ) ) {
							continue;
						}

						$product_sku = trim( $product->Code );

						if ( ! $product_sku ) {
							continue;
						}

						$cleaned_data[ $product_sku ] = [
							'sku'            => $product_sku,
							'location_code'  => $warehouse['id'],
							'product_type'   => $product->Type,
							'stock_quantity' => $product->InventoryQty,
							'item_id'        => $product->ItemId,
							'uom_name'       => $product->UnitofMeasureName,
						];
					}
				}

				if ( ! empty( $cleaned_data ) ) {
					$updated = true;

					$wpdb->query( 'START TRANSACTION' );

					// Clear data
					$wpdb->query(
						$wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_merit_aktiva_product_lookup WHERE location_code = %d", $warehouse['id'] )
					);

					foreach ( $cleaned_data as $product_sku => $data ) {
						$this->add_product_to_lookup_table( $data );
					}

					$wpdb->query( 'COMMIT' );
				}

				$this->get_plugin()->log( sprintf( 'Settings products cache for warehouse %s (%s). Total of products %d.', $warehouse['title'], $warehouse['id'], count( $cleaned_data ) ) );
			}
		}

		return $updated;
	}


	/**
	 * Get taxes
	 *
	 * @return array
	 */
	public function get_taxes() {
		if ( false === ( $taxes = $this->get_plugin()->get_cache( 'taxes' ) ) ) {
			$taxes = (array) $this->get_api()->get_taxes();

			// A month is the right life for an answer and the wrong one for a
			// failure: a key that had expired, or an account without an API
			// licence, left the tax mapping screen with nothing to choose from
			// for a month and no way to ask again. Short enough to retry soon,
			// long enough that one render of that screen - which asks once per
			// WooCommerce tax rate - does not ask Merit a dozen times.
			$this->get_plugin()->set_cache(
				'taxes',
				$taxes,
				empty( $taxes ) ? 5 * MINUTE_IN_SECONDS : MONTH_IN_SECONDS
			);
		}

		return (array) $taxes;
	}


	public function get_warehouses( $translate = true ) {

		// One warehouse per line, as typed into the settings. The default has
		// to be a string: with nothing saved yet it is what explode() is
		// handed, and PHP 8 stopped accepting an array there - which is why
		// activating the plugin on a fresh site fataled.
		$warehouses = explode( "\n", (string) $this->get_option( 'warehouses', '' ) );

		if ( ! empty( $warehouses ) ) {
			$warehouses = array_map( 'trim', $warehouses );
			$formatted  = [];

			foreach ( $warehouses as $warehouse_raw ) {
				$warehouse = explode( ':', $warehouse_raw );

				if ( count( $warehouse ) < 2 ) {
					continue;
				}

				$formatted[] = [
					'id'    => $warehouse[0],
					'title' => $translate ? $this->translate_warehouse_title( $warehouse[1] ) : $warehouse[1],
				];
			}

			return $formatted;
		}

		return [
			'id'    => 0,
			'title' => '',
		];
	}

	public function translate_warehouse_title( $title ) {
		if ( function_exists( 'pll_register_string' ) ) {
			pll_register_string( 'Warehouse title', $title, $this->get_plugin()->get_plugin_name() );

			return pll__( $title );
		}

		do_action( 'wpml_register_single_string', $this->get_plugin()->get_plugin_name(), 'Warehouse title', $title );

		return apply_filters( 'wpml_translate_single_string', $title, 'konekt-merit-aktiva', 'Warehouse title' );
	}


	/**
	 * Gets the API handler instance.
	 *
	 * @since 1.0.0
	 *
	 * @return \Konekt\WooCommerce\Merit_Aktiva\API
	 */
	/**
	 * Where the last failed conversation with Merit is kept.
	 */
	const API_FAILURE_OPTION = 'api_failure';

	/**
	 * Remember that Merit refused, or never answered, and say so in the admin.
	 *
	 * @param integer $code    HTTP status, or 0 when there was no answer at all.
	 * @param string  $message What Merit said, verbatim where it said anything.
	 * @param string  $path    Endpoint that was asked.
	 *
	 * @return void
	 */
	public function record_api_failure( $code, $message, $path = '' ) {
		$message = trim( wp_strip_all_tags( (string) $message ) );

		// Merit answers a refusal with a line of prose, but an endpoint that is
		// merely unhappy can answer with a page; keep it to something readable.
		if ( mb_strlen( $message ) > 300 ) {
			$message = mb_substr( $message, 0, 300 ) . '…';
		}

		$failure = [
			'code'    => (int) $code,
			'message' => $message,
			'path'    => (string) $path,
			'time'    => time(),
		];

		$known = $this->get_api_failure();

		// A cron run can fail the same way a hundred times over; the option is
		// only rewritten when there is something new to say.
		if ( $known && $known['code'] === $failure['code'] && $known['message'] === $failure['message'] ) {
			return;
		}

		$this->get_plugin()->update_option( self::API_FAILURE_OPTION, $failure );

		$this->get_plugin()->log( sprintf( 'API request to %s failed (%d): %s', $path, $code, $message ) );
	}


	/**
	 * Merit answered, so whatever was wrong is no longer wrong.
	 *
	 * @return void
	 */
	public function clear_api_failure() {
		if ( ! $this->get_api_failure() ) {
			return;
		}

		$this->get_plugin()->update_option( self::API_FAILURE_OPTION, '' );
	}


	/**
	 * What to tell the shop about a failed conversation with Merit.
	 *
	 * Merit's own words come first and unedited - they are the authoritative
	 * answer, and often the whole explanation - followed by what can be done
	 * about the kind of failure it is.
	 *
	 * @param array $failure As stored by record_api_failure().
	 *
	 * @return string
	 */
	public function api_failure_message( $failure ) {
		$code    = (int) ( $failure['code'] ?? 0 );
		$message = (string) ( $failure['message'] ?? '' );

		if ( 0 === $code ) {
			/* translators: %s: error message from the HTTP request. */
			$lines = [ sprintf( __( 'Merit Aktiva could not be reached: %s', 'konekt-merit-aktiva' ), $message ) ];
		} else {
			$lines = [
				sprintf(
					/* translators: 1: HTTP status code, 2: message from Merit Aktiva. */
					__( 'Merit Aktiva refused the request (HTTP %1$d): %2$s', 'konekt-merit-aktiva' ),
					$code,
					$message
				),
			];
		}

		// Merit says this in the shop's own language, so match on both.
		if ( preg_match( '/litsents|licen[cs]/iu', $message ) ) {
			$lines[] = __( 'The Merit Aktiva account needs a PRO or Premium licence before the API can be used at all. Until it has one, no stock or invoice will be exchanged, however correct the keys are.', 'konekt-merit-aktiva' );
		} elseif ( in_array( $code, [ 401, 403 ], true ) ) {
			$lines[] = __( 'Check the API ID and API key on the settings screen, and that they belong to this Merit Aktiva account.', 'konekt-merit-aktiva' );
		} elseif ( 0 === $code ) {
			$lines[] = __( 'This is usually a network problem or Merit Aktiva being down; it is worth trying again shortly.', 'konekt-merit-aktiva' );
		}

		$lines[] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $this->get_plugin()->get_settings_url() ),
			esc_html__( 'Open the Merit Aktiva settings', 'konekt-merit-aktiva' )
		);

		return implode( ' ', $lines );
	}


	/**
	 * The last failure, for a screen that wants to show it itself.
	 *
	 * @return array|null
	 */
	public function get_api_failure() {
		$failure = $this->get_plugin()->get_option( self::API_FAILURE_OPTION );

		return is_array( $failure ) && ! empty( $failure['time'] ) ? $failure : null;
	}


	public function get_api() {

		if ( null === $this->api ) {
			$this->api = new API( $this );
		}

		return $this->api;
	}


	/**
	 * Forget the API object, so the next one is built with current settings.
	 *
	 * It reads the keys once, in its constructor. Anything that changes them -
	 * the setup wizard does - has to say so.
	 *
	 * @return void
	 */
	public function reload_api() {

		$this->api = null;
	}


	/**
	 * Checks if API ID and key have been set
	 *
	 * @return bool
	 */
	public function have_api_credentials() {

		return $this->get_option( 'api_id' ) && $this->get_option( 'api_key' );
	}


	public function add_product_stock_tab( $tabs ) {
		global $product;

		$tabs['quantities_by_warehouse'] = [
			'title'    => __( 'Stock status', 'konekt-merit-aktiva' ),
			'priority' => 60,
			'callback' => function () use ( $product ) {
				if ( $product->is_type( 'variable' ) ) {
					$quantities = [];

					foreach ( $product->get_available_variations() as $variation ) {
						$variation_product    = wc_get_product( $variation['variation_id'] );
						$variation_quantities = $this->get_plugin()->attach_product_quantities_by_warehouse( [], $variation_product );

						if ( ! empty( $variation_quantities ) ) {
							$variation_name = [];

							foreach ($variation['attributes'] as $attribute) {
								$variation_name[] = $attribute;
							}

							foreach ( $variation_quantities as $variation_quantity ) {
								if ( ! array_key_exists( $variation_quantity['location'], $quantities ) ) {
									$quantities[$variation_quantity['location']] = [
										'location_title' => $variation_quantity['location_title'],
										'products'     => [],
									];
								}

								$quantities[$variation_quantity['location']]['products'][] = [
									'sku'       => $variation_product->get_sku(),
									'variation' => implode( ' ', $variation_name ),
									'product'   => $variation_product,
									'quantity'  => $variation_quantity['quantity'],
								];
							}
						}
					}

					wc_get_template( 'single-product/tabs/stock-status-variable.php', compact( 'quantities' ), '', $this->get_plugin()->get_plugin_path() . '/templates/' );
				} else {
					$quantities = $this->get_plugin()->attach_product_quantities_by_warehouse( [], $product );

					wc_get_template( 'single-product/tabs/stock-status.php', compact( 'quantities' ), '', $this->get_plugin()->get_plugin_path() . '/templates/' );
				}
			}
		];

		return $tabs;
	}


	public function generate_manual_product_sync_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$defaults  = array(
			'title'             => '',
			'disabled'          => false,
			'class'             => '',
			'css'               => '',
			'placeholder'       => '',
			'type'              => 'text',
			'desc_tip'          => false,
			'description'       => '',
			'custom_attributes' => array(),
			'nonce'             => '',
			'button_title'      => '',
		);

		$data = wp_parse_args( $data, $defaults );

		if ( ! empty( $_GET['action'] ) && $data['nonce'] === $_GET['action'] ) {
			if ( ! empty( $_GET['nonce'] ) && wp_verify_nonce( $_GET['nonce'], $data['nonce'] ) ) {
				call_user_func( $data['callback'] );
			}
		}

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo $this->get_tooltip_html( $data ); // WPCS: XSS ok. ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<a href="<?php echo esc_url( add_query_arg( [ 'nonce' => wp_create_nonce( $data['nonce'] ), 'action' => $data['nonce'] ] ) ) ?>" class="button"><?php echo esc_html( $data['button_title'] ); ?></a>
					<?php echo $this->get_description_html( $data ); // WPCS: XSS ok. ?>
				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}


	public function manual_product_stock_sync() {
		if ( did_action( $this->get_plugin()->get_id() . '_sync-product-stock' ) ) {
			return;
		}

		do_action( $this->get_plugin()->get_id() . '_sync-product-stock' );

		$this->get_plugin()->log( 'Starting manual sync' );
		$this->get_plugin()->add_notice( 'manual_stock_sync', __( 'Running product stock sync.', 'konekt-merit-aktiva' ) );

		foreach ( $this->get_warehouses( false ) as $key => $warehouse ) {
			$this->get_plugin()->schedule_action( 'manual_product_update', [ $warehouse, true ] );
		}
	}


	public function manual_product_sync() {
		if ( did_action( $this->get_plugin()->get_id() . '_create-products' ) ) {
			return;
		}

		do_action( $this->get_plugin()->get_id() . '_create-products' );

		$this->get_plugin()->log_action( 'Starting manual product creation', 'create-products' );

		$products_per_page = 10;
		$products_args     = [
			'limit'                => -1,
			'paginate'             => false,
			'type'                 => [ 'simple', 'variation' ],
			'return'               => 'ids',
			'status'               => 'publish',
			'merit_aktiva_item_id' => '',
		];

		if ( function_exists( 'pll_default_language' ) ) {
			$products_args['lang'] = pll_default_language();
		}

		$products_ids = wc_get_products( $products_args );


		$this->get_plugin()->delete_cache( 'create_products' );

		if ( WC_Admin_Notices::has_notice( $this->get_plugin()->get_id() . '_create-products' ) ) {
			WC_Admin_Notices::remove_notice( $this->get_plugin()->get_id() . '_create-products' );
		}

		if ( ! empty( $products_ids ) ) {
			if ( count( $products_ids ) > $products_per_page ) {
				$products_chunk = array_chunk( $products_ids, $products_per_page );
			} else {
				$products_chunk = [ $products_ids ];
			}

			$notice_text = sprintf( __( 'Found total of %d products, total of %d chunks', 'konekt-merit-aktiva' ), count( $products_ids ), count( $products_chunk ) );

			$this->get_plugin()->add_notice( 'create-products', $notice_text );

			$this->get_plugin()->log_action( $notice_text, 'create-products' );

			foreach ( $products_chunk as $chunk_key => $chunk ) {
				$this->get_plugin()->schedule_action( 'create_chunk_of_products', [ 'ids' => $chunk, 'chunk' => $chunk_key + 1, 'total_chunks' => count( $products_chunk ) ] );
			}

			$this->get_plugin()->schedule_action( 'end_of_product_creation_message', [ 'total_products' => count( $products_ids ) ] );
		} else {
			$this->get_plugin()->log_action( __( 'Did not find any products.', 'konekt-merit-aktiva' ), 'create-products' );
			$this->get_plugin()->add_notice( 'create-products', __( 'Did not find any products.', 'konekt-merit-aktiva' ) );
		}
	}


	public function as_action_create_chunk_of_products( $ids = [], $chunk = 0, $total_chunks = 0 ) {
		if ( ! empty( $ids ) ) {
			$products = array_map( 'wc_get_product', $ids );

			// Create products
			$create_products = $this->get_api()->create_products( $products );

			$this->get_plugin()->add_notice(
				'create-products',
				sprintf(
					__( 'Creating %d products, chunk %d of total %d.', 'konekt-merit-aktiva' ),
					count( $ids ),
					$chunk,
					$total_chunks
				)
			);

			if ( true === $create_products ) {
				do_action( 'konekt_merit_aktiva_created_products', $products );

				// Sync stock
				foreach ( $products as $product ) {

					if ( $product->is_type( 'external' ) ) {
						continue;
					}

					$external_item = $this->get_api()->get_item( $product->get_sku() );

					if ( $external_item ) {
						$this->get_plugin()->add_product_meta( $product, 'item_id', $external_item->ItemId );
					} else {
						$this->get_plugin()->remove_product_meta( $product, [ 'item_id' ] );
					}
				}

				$this->get_plugin()->log_action( __( 'End of this chunk.', 'konekt-merit-aktiva' ), 'create-products' );
			} else {
				$this->get_plugin()->log_action( sprintf( 'Could not create products: %s', print_r( $create_products->Message, true ) ), 'create-products' );

				$creation_errors  = $this->get_plugin()->get_cache( 'create_products' );
				$creation_errors .= print_r( $create_products->Message ?? $create_products, true );

				$this->get_plugin()->set_cache( 'create_products', $creation_errors, 0 );
			}
		}
	}


	public function as_action_end_of_product_creation_message( $total_products = 0 ) {

		$this->get_plugin()->log_action( 'Finished manual product sync', 'create-products' );

		$creation_errors = $this->get_plugin()->get_cache( 'create_products' );

		if ( ! empty( $creation_errors ) ) {
			$this->get_plugin()->log_action( sprintf( 'Could not create products: %s', print_r( $creation_errors, true ) ), 'create-products' );
			$this->get_plugin()->add_notice( 'create-products', $creation_errors );
		} else {
			/* translators: %d: number of products created in Merit Aktiva */
			$this->get_plugin()->add_notice( 'create-products', sprintf( __( 'Created total of %d products.', 'konekt-merit-aktiva' ), $total_products ) );
		}
	}

	public function generate_payment_methods_mapping_table_html( $key, $data ) {
		$field_key      = $this->get_field_key( $key );
		$default_args   = [
			'title'             => '',
			'disabled'          => false,
			'class'             => '',
			'css'               => '',
			'placeholder'       => '',
			'desc_tip'          => false,
			'description'       => '',
			'custom_attributes' => [],
		];
		$data          = wp_parse_args( $data, $default_args );
		$row_counter   = 0;
		$values        = (array) $this->get_option( $key, array() );
		// Merit answers with nothing when the key is wrong, expired, or the
		// account has no API licence - and this screen is exactly where
		// somebody goes to fix that, so it must render rather than warn.
		$payment_types = (array) $this->get_api()->get_payment_types();

		ob_start();
		?>

		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo $this->get_tooltip_html( $data ); // WPCS: XSS ok. ?></label>
			</th>
			<td class="forminp">

				<?php echo $this->get_description_html( $data ); // WPCS: XSS ok. ?>

				<table class="form-table">

					<thead>
						<tr>
							<td style="width: 35px;"><strong>#</strong></td>
							<td><strong><?php esc_html_e( 'Payment Method', 'konekt-merit-aktiva' ); ?></strong></td>
							<td><strong><?php esc_html_e( 'Bank', 'konekt-merit-aktiva' ); ?></strong></td>
						</tr>
					</thead>
					<tbody>

						<input type="hidden" name="<?php echo esc_attr( $field_key ); ?>_had_options" value="<?php echo empty( $payment_types ) ? '0' : '1'; ?>" />

						<?php foreach ( WC()->payment_gateways()->payment_gateways() as $gateway_id => $gateway ) : ?>

							<?php
							$row_counter++;

							$value = $values[ $gateway_id ] ?? false;
							?>

							<tr>
								<td><?php echo $row_counter; ?>.</td>
								<td><?php echo esc_html( $gateway->get_title() ); ?></td>
								<td>
									<select name="<?php echo esc_attr( $field_key ); ?>[<?php echo esc_attr( $gateway_id ); ?>]">
										<option value="">- <?php esc_html_e( 'Do not overwrite', 'konekt-merit-aktiva' ) ?> -</option>

										<?php foreach ( $payment_types as $bank ) : ?>
											<option value="<?php echo esc_attr( $bank->Name ); ?>" <?php selected( $value, $bank->Name, true ) ?>><?php echo esc_html( $bank->Name ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>

						<?php endforeach; ?>


						<?php
						$row_counter++;

						$value = $values['none'] ?? false;
						?>

						<tr>
							<td><?php echo $row_counter; ?>.</td>
							<td><?php echo esc_html( __( 'No payment', 'konekt-merit-aktiva' ) ); ?></td>
							<td>
								<select name="<?php echo esc_attr( $field_key ); ?>[none]">
									<option value="">- <?php esc_html_e( 'Do not overwrite', 'konekt-merit-aktiva' ) ?> -</option>

									<?php foreach ( $payment_types as $bank ) : ?>
										<option value="<?php echo esc_attr( $bank->Name ); ?>" <?php selected( $value, $bank->Name, true ) ?>><?php echo esc_html( $bank->Name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>

					</tbody>

				</table>
			</td>
		</tr>

		<?php
		return ob_get_clean();
	}


	/**
	 * Validate payment_methods mapping table field.
	 *
	 * @param  string $key Field key.
	 * @param  string $value Posted Value.
	 * @return string|array
	 */
	public function validate_payment_methods_mapping_table_field( $key, $value ) {

		return $this->keep_mapping_if_unrenderable( $key, $value );
	}


	public function generate_tax_mapping_table_html( $key, $data ) {
		$field_key      = $this->get_field_key( $key );
		$default_args   = [
			'title'             => '',
			'disabled'          => false,
			'class'             => '',
			'css'               => '',
			'placeholder'       => '',
			'desc_tip'          => false,
			'description'       => '',
			'custom_attributes' => [],
		];
		$data        = wp_parse_args( $data, $default_args );
		$row_counter = 0;
		$values      = (array) $this->get_option( $key, array() );

		ob_start();
		?>

		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo $this->get_tooltip_html( $data ); // WPCS: XSS ok. ?></label>
			</th>
			<td class="forminp">

				<?php echo $this->get_description_html( $data ); // WPCS: XSS ok. ?>

				<table class="form-table" style="table-layout: auto;">

					<thead>
						<tr>
							<td style="width: 35px"><strong>#</strong></td>
							<td><strong><?php esc_html_e( 'WooCommerce Tax', 'konekt-merit-aktiva' ); ?></strong></td>
							<td><strong><?php esc_html_e( 'Tax rate slug', 'konekt-merit-aktiva' ); ?></strong></td>
							<td><strong><?php esc_html_e( 'Rate', 'konekt-merit-aktiva' ); ?></strong></td>
							<td><strong><?php esc_html_e( 'Tax ID', 'konekt-merit-aktiva' ); ?></strong></td>
						</tr>
					</thead>
					<tbody>

						<?php
						// Whether this table could show the mapping at all. With
						// Merit unreachable the selects have no options, a select
						// with no options posts nothing, and saving the screen
						// used to erase the mapping that was there.
						$merit_taxes = $this->get_taxes();
						?>
						<input type="hidden" name="<?php echo esc_attr( $field_key ); ?>_had_options" value="<?php echo empty( $merit_taxes ) ? '0' : '1'; ?>" />

						<?php foreach ( $this->get_all_tax_rates() as $wc_tax_id => $wc_tax ) : ?>

							<?php
							$row_counter++;

							// Not matched up yet: offer the Merit tax of the same rate, rather
							// than whichever Merit happens to list first.
							$value = $values[$wc_tax_id] ?? $this->get_merit_tax_id_for_rate( $wc_tax['rate'] );
							?>

							<tr>
								<td><?php echo $row_counter; ?>.</td>
								<td>
									<?php echo esc_html( $wc_tax['label'] ); ?>
									<?php if ( ! empty( $wc_tax['country'] ) ) : ?>
										&nbsp;(<?php echo esc_html( $wc_tax['country'] ); ?>)
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $wc_tax['slug'] ); ?></td>
								<td><?php echo esc_html( $wc_tax['rate'] ); ?>%</td>
								<td>
									<select name="<?php echo esc_attr( $field_key ); ?>[<?php echo esc_attr( $wc_tax_id ); ?>]">
										<?php foreach ( $this->get_taxes() as $tax_rate ) : ?>
											<option value="<?php echo esc_attr( $tax_rate->Id ); ?>" <?php selected( $value, $tax_rate->Id ); ?>><?php echo esc_html( $tax_rate->Name ); ?> (<?php echo esc_html( $tax_rate->Code ); ?>, <?php echo esc_html( $tax_rate->TaxPct ); ?>%, <?php echo esc_html( $tax_rate->Id ); ?>)</option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>

						<?php endforeach; ?>

						<tr>
							<td><?php echo $row_counter + 1; ?>.</td>
							<td><?php echo esc_html_e( '0% tax', 'konekt-merit-aktiva' ); ?></td>
							<td></td>
							<td>0%</td>
							<td>
								<select name="<?php echo esc_attr( $field_key ); ?>[none]">
									<?php foreach ( $this->get_taxes() as $tax_rate ) : ?>
										<option value="<?php echo esc_attr( $tax_rate->Id ); ?>" <?php selected( $values['none'] ?? $this->get_merit_tax_id_for_rate( 0 ), $tax_rate->Id ); ?>><?php echo esc_html( $tax_rate->Name ); ?> (<?php echo esc_html( $tax_rate->Code ); ?>, <?php echo esc_html( $tax_rate->TaxPct ); ?>%, <?php echo esc_html( $tax_rate->Id ); ?>)</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>

					</tbody>

				</table>
			</td>
		</tr>

		<?php
		return ob_get_clean();
	}


	/**
	 * Validate tax mapping table field.
	 *
	 * @param  string $key Field key.
	 * @param  string $value Posted Value.
	 * @return string|array
	 */
	public function validate_tax_mapping_table_field( $key, $value ) {

		return $this->keep_mapping_if_unrenderable( $key, $value );
	}


	/**
	 * Do not let a table that had nothing to show erase what it was showing.
	 *
	 * Both mapping tables are filled from Merit. When Merit cannot be reached
	 * their selects have no options - and a select with no options posts
	 * nothing - so saving the settings screen while the API was down wiped the
	 * mapping, silently, and every invoice after that went with the fallback
	 * tax code. Each table says whether it could be rendered; when it could
	 * not, what was saved stays saved.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 *
	 * @return array|string
	 */
	private function keep_mapping_if_unrenderable( $key, $value ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the nonce before saving.
		$had_options = isset( $_POST[ $this->get_field_key( $key ) . '_had_options' ] )
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
			? '1' === (string) $_POST[ $this->get_field_key( $key ) . '_had_options' ]
			: true;

		if ( ! $had_options ) {
			$saved = $this->get_option( $key, [] );

			return is_array( $saved ) ? $saved : [];
		}

		return $this->validate_multiselect_field( $key, $value );
	}


	public function get_all_tax_rates() {
		global $wpdb;

		$rates = \WC_Tax::get_rates();

		foreach ( $rates as $rate_key => $rate ) {
			if ( 'yes' === $rate['shipping'] && ! isset( $rate['slug'] ) ) {
				$rates[ $rate_key ]['slug'] = get_option( 'woocommerce_shipping_tax_class' );
			}
		}

		foreach ( $wpdb->get_results( "SELECT * FROM `{$wpdb->prefix}woocommerce_tax_rates` ORDER BY tax_rate_order" ) as $rate ) {
			$rates[ $rate->tax_rate_id ] = [
				'label'   => $rate->tax_rate_name,
				'rate'    => $rate->tax_rate,
				'slug'    => $rate->tax_rate_class,
				'country' => $rate->tax_rate_country,
			];
		}

		return $rates;
	}


	public function get_matching_bank_account( $payment_method ) {
		$payment_methods = (array) $this->get_option( 'payment_methods', [] );

		if ( array_key_exists( $payment_method, $payment_methods ) ) {
			return $payment_methods[ $payment_method ];
		}
		else {
			return null;
		}
	}


	public function get_matching_tax_code( $wc_tax_class = null, $tax_rate_id = null ) {
		if ( null === $tax_rate_id ) {
			$tax_rate_id = '';

			if ( 0 === $wc_tax_class ) {
				$tax_rate_id = 'none';
			}
			else {
				foreach ( $this->get_all_tax_rates() as $rate_id => $rate ) {
					if ( $wc_tax_class == $rate['slug'] ) {
						$tax_rate_id = $rate_id;

						break;
					}
				}
			}
		}

		if ( $tax_rate_id ) {
			$current_taxes = (array) $this->get_option( 'taxes', [] );

			if ( array_key_exists( $tax_rate_id, $current_taxes ) ) {
				return $current_taxes[ $tax_rate_id ];
			}
			elseif ( 'none' === $tax_rate_id ) {
				return $this->get_merit_tax_id_for_rate( 0 ) ?: false;
			}
		}

		// Not matched up on the settings screen. There used to be a fixed
		// Merit tax id here, of 20% VAT: Estonia's rate until 2024, and on any
		// account where that id meant something at all. The caller now finds
		// the Merit tax of the row's own rate instead.
		return false;
	}


	/**
	 * The Merit tax for a VAT rate, from the account's own list of taxes.
	 *
	 * Of the active taxes that are not another country's, with this rate:
	 * the one whose code is the rate itself ("24%", "25,5%"), and of those the
	 * one whose name starts with it - "24% käibemaks" rather than "xKäibemaks
	 * EL püsivas tegevuskohas", "0% käibemaks" rather than goods exported.
	 * Merit's ids differ from account to account, so none is assumed.
	 *
	 * @param float|string $rate Rate in percent, as WooCommerce stores it.
	 *
	 * @return string|null Merit tax id, or null when the account has none for it.
	 */
	public function get_merit_tax_id_for_rate( $rate ) {
		$rate       = (float) $rate;
		$best       = null;
		$best_score = -1;

		foreach ( $this->get_taxes() as $tax ) {

			if ( ! is_object( $tax ) || empty( $tax->Id ) || ! isset( $tax->TaxPct ) || ! empty( $tax->NonActive ) || ! empty( $tax->CountryCode ) ) {
				continue;
			}

			if ( abs( (float) $tax->TaxPct - $rate ) > 0.0001 ) {
				continue;
			}

			$code   = trim( (string) ( $tax->Code ?? '' ) );
			$number = str_replace( ',', '.', rtrim( $code, '%' ) );
			$score  = 0;

			if ( '%' === substr( $code, -1 ) && is_numeric( $number ) && abs( (float) $number - $rate ) <= 0.0001 ) {
				$score += 2;
			}

			if ( '' !== $code && 0 === strpos( trim( (string) ( $tax->Name ?? '' ) ), $code ) ) {
				$score += 1;
			}

			if ( $score > $best_score ) {
				$best       = (string) $tax->Id;
				$best_score = $score;
			}
		}

		return $best;
	}


	public function add_custom_product_query_var( $query, $query_vars ) {
		if ( isset( $query_vars['merit_aktiva_item_id'] ) ) {
			if ( '' === $query_vars['merit_aktiva_item_id'] ) {
				$query['meta_query'][] = [
					'relation' => 'AND',
					[
						'key'     => '_sku',
						'value'   => '',
						'compare' => '!=',
					],
					[
						'key'     => $this->get_plugin()->get_meta_key( 'item_id' ),
						'compare' => 'NOT EXISTS',
					],
				];
			}
			else {
				$query['meta_query'][] = [
					'key'     => $this->get_plugin()->get_meta_key( 'item_id' ),
					'value'   => $query_vars['merit_aktiva_item_id'],
					'compare' => '=',
				];
			}
		}

		return $query;
	}


	/**
	 * Do not duplicate item ID meta when duplicating product
	 *
	 * @param array $excluded_meta
	 *
	 * @return array
	 */
	function remove_product_duplication_meta( $excluded_meta ) {
		$excluded_meta[] = $this->get_plugin()->get_meta_key( 'item_id' );
		$excluded_meta[] = $this->get_plugin()->get_meta_key( 'quantities_by_warehouse' );
		$excluded_meta[] = $this->get_plugin()->get_meta_key( 'created' );
		$excluded_meta[] = $this->get_plugin()->get_meta_key( 'uom_name' );

		return $excluded_meta;
	}


	/**
	 * Add custom button for manual product data update
	 *
	 * @return void
	 */
	public function add_product_update_data_field() {
		?>
		<div class="options_group options-group__<?php echo esc_attr( $this->id ) ?>">
			<p class="form-field">
				<label><?php echo esc_html( $this->get_method_title() ); ?></label>
				<a href="<?php echo esc_url( add_query_arg( 'update_source', $this->id ) ); ?>" class="button"><?php esc_html_e( 'Update data', 'konekt-merit-aktiva' ); ?></a>
			</p>
		</div>
		<?php
	}


	/**
	 * Add giftcard checkbox to coupons
	 *
	 * @return void
	 */
	public function add_coupon_giftcard_option() {
		woocommerce_wp_checkbox( array(
			'id'          => 'is_coupon_giftcard',
			'cbvalue'     => 'yes',
			'label'       => __( 'Giftcard', 'konekt-merit-aktiva' ),
			'description' => __( 'Giftcards change the way discounts are calculated on the invoice.', 'konekt-merit-aktiva' ),
		) );
	}


	/**
	 * Save giftcard checkbox data
	 *
	 * @param integer $post_id
	 * @param \WC_Coupon $coupon
	 *
	 * @return void
	 */
	public function save_coupon_giftcard_option( $post_id, $coupon ) {
		if ( isset( $_POST['is_coupon_giftcard'] ) ) {
			$coupon->update_meta_data( 'is_coupon_giftcard', 'yes' );
		} else {
			$coupon->update_meta_data( 'is_coupon_giftcard', 'no' );
		}

		$coupon->save();
	}


	public function get_orders() {

		if ( null === $this->orders ) {
			$this->orders = new Orders( $this );
		}

		return $this->orders;
	}


	/**
	 * Get plugin
	 *
	 * @return \Konekt\WooCommerce\Merit_Aktiva\Plugin
	 */
	protected function get_plugin() {
		return wc_konekt_woocommerce_merit_aktiva();
	}


}
