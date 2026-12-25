<?php
/**
 * Saves stock. The only place that writes, always through the WooCommerce API.
 *
 * @package Repostock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX handler.
 */
class Repostock_Ajax {

	const ACTION     = 'repostock_save';
	const REFRESH    = 'repostock_nonce';
	const CAPABILITY = 'manage_woocommerce';
	const BATCH      = 25;
	const EXPORT     = 'repostock_export';
	const PREVIEW    = 'repostock_preview';
	const LINES      = 100;

	/**
	 * Hooks the actions. There is no "nopriv" version: visitors cannot call them.
	 */
	public static function init() {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'save' ) );
		add_action( 'wp_ajax_' . self::EXPORT, array( __CLASS__, 'export' ) );
		add_action( 'wp_ajax_' . self::PREVIEW, array( __CLASS__, 'preview' ) );
		add_action( 'wp_ajax_' . self::REFRESH, array( __CLASS__, 'refresh_nonce' ) );
	}

	/**
	 * Sends a new nonce when the one on the page is no longer valid, for example after logging in again.
	 * It changes nothing and, as any same-origin response, other sites cannot read it.
	 */
	public static function refresh_nonce() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change the stock.', 'repostock-for-woocommerce' ) ), 403 );
		}
		nocache_headers();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( self::ACTION ) ) );
	}

	/**
	 * Handles the request.
	 */
	public static function save() {
		self::authorize();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in authorize().
		$items = isset( $_POST['items'] ) && is_array( $_POST['items'] ) ? map_deep( wp_unslash( $_POST['items'] ), 'sanitize_text_field' ) : array();
		if ( ! $items || count( $items ) > self::BATCH ) {
			wp_send_json_error( array( 'message' => __( 'Invalid data.', 'repostock-for-woocommerce' ) ), 400 );
		}

		$results = array();
		$changed = array();
		foreach ( $items as $item ) {
			$item = is_array( $item ) ? $item : array();
			$id   = absint( self::field( $item, 'id' ) );
			try {
				$product   = self::save_item( $id, $item );
				$changed[] = $product->get_parent_id() ? $product->get_parent_id() : $id;
				$results[] = array(
					'id' => $id,
					'ok' => true,
				) + self::get_state( wc_get_product( $id ) );
			} catch ( Repostock_Exception $e ) {
				$result = array(
					'id'      => $id,
					'ok'      => false,
					'message' => $e->getMessage(),
				);
				if ( $e->get_product() ) {
					$result += self::get_state( $e->get_product() );
				}
				$results[] = $result;
			} catch ( Throwable $e ) {
				wc_get_logger()->error( sprintf( 'Product #%d: %s', $id, $e->getMessage() ), array( 'source' => 'repostock' ) );
				$results[] = array(
					'id'      => $id,
					'ok'      => false,
					'message' => __( 'It could not be saved.', 'repostock-for-woocommerce' ),
				);
			}
		}

		$changed = array_unique( $changed );
		foreach ( $changed as $product_id ) {
			// Updates the parent product now, so its page shows the new stock.
			WC_Product_Variable::sync( $product_id );
			if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
				wpfc_clear_post_cache_by_id( $product_id ); // WP Fastest Cache.
			}
		}
		delete_transient( 'repostock_dashboard' );

		/**
		 * Fires after stock has been saved, for example to purge a page cache.
		 *
		 * @param int[] $changed IDs of the products saved (the parent product for variations).
		 */
		do_action( 'repostock_stock_saved', $changed );

		wp_send_json_success( array( 'results' => $results ) );
	}

	/**
	 * Stops the request unless it comes from the plugin's screen and from a user who can change the stock.
	 */
	private static function authorize() {
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'nonce' ), 403 );
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change the stock.', 'repostock-for-woocommerce' ) ), 403 );
		}
	}

	/**
	 * Sends the rows of the list, with its filters. The browser turns them into a CSV file.
	 */
	public static function export() {
		self::authorize();

		$args = array();
		foreach ( array( 'level', 'category', 's', 'orderby', 'order' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in authorize().
			$args[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}

		$statuses = wc_get_product_stock_status_options();
		$types    = array(
			'simple'    => __( 'Simple product', 'repostock-for-woocommerce' ),
			'variable'  => __( 'Variable product', 'repostock-for-woocommerce' ),
			'variation' => __( 'Variation', 'repostock-for-woocommerce' ),
		);
		$lines    = array();
		$last     = 0;
		foreach ( Repostock_Data::filter( Repostock_Data::get_rows(), $args ) as $row ) {
			// As in the WooCommerce export, a variable product has its own line before its variations.
			if ( $row['is_child'] && $row['product_id'] !== $last ) {
				$lines[] = array(
					$row['product_id'],
					$row['parent']['sku'],
					$types['variable'],
					'',
					$row['title'],
					isset( $statuses[ $row['parent']['status'] ] ) ? $statuses[ $row['parent']['status'] ] : $row['parent']['status'],
					null,
				);
			}
			$last    = $row['product_id'];
			$lines[] = array(
				$row['id'],
				$row['sku'],
				$types[ $row['type'] ],
				$row['is_child'] ? $row['title'] : '',
				$row['title'] . ( '' !== $row['detail'] ? ' - ' . $row['detail'] : '' ),
				isset( $statuses[ $row['status'] ] ) ? $statuses[ $row['status'] ] : $row['status'],
				$row['quantity'],
			);
		}
		wp_send_json_success( array( 'results' => $lines ) );
	}

	/**
	 * Checks the lines of a CSV file and says what would change. It saves nothing.
	 */
	public static function preview() {
		self::authorize();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in authorize().
		$lines = isset( $_POST['items'] ) && is_array( $_POST['items'] ) ? map_deep( wp_unslash( $_POST['items'] ), 'sanitize_text_field' ) : array();
		if ( ! $lines || count( $lines ) > self::LINES ) {
			wp_send_json_error( array( 'message' => __( 'Invalid data.', 'repostock-for-woocommerce' ) ), 400 );
		}

		// Loads all the products at once.
		$ids = array();
		foreach ( $lines as $line ) {
			$ids[] = is_array( $line ) ? absint( self::field( $line, 'id' ) ) : 0;
		}
		_prime_post_caches( array_unique( array_filter( $ids ) ) );

		$results = array();
		foreach ( $lines as $line ) {
			try {
				$results[] = self::preview_line( is_array( $line ) ? $line : array() );
			} catch ( Repostock_Exception $e ) {
				$results[] = array(
					'ok'      => false,
					'message' => $e->getMessage(),
				);
			}
		}
		wp_send_json_success( array( 'results' => $results ) );
	}

	/**
	 * Checks one line of a CSV file.
	 *
	 * @param array $line id, sku, quantity and status.
	 * @return array
	 * @throws Repostock_Exception If the line cannot be used.
	 */
	private static function preview_line( array $line ) {
		$id  = absint( self::field( $line, 'id' ) );
		$sku = self::field( $line, 'sku' );
		if ( ! $id && '' !== $sku ) {
			$id = wc_get_product_id_by_sku( $sku );
		}
		$product = self::get_editable_product( $id );

		// Spreadsheets drop leading zeros.
		$own = (string) $product->get_sku( 'edit' );
		if ( '' !== $sku && '' !== $own && ltrim( $sku, '0' ) !== ltrim( $own, '0' ) ) {
			throw new Repostock_Exception( esc_html__( 'The ID and the SKU are from different products.', 'repostock-for-woocommerce' ) );
		}

		$state    = self::get_state( $product );
		$change   = $state;
		$quantity = self::field( $line, 'quantity' );
		$status   = self::field( $line, 'status' );
		if ( $product->is_type( 'variable' ) && 'yes' !== $state['managed'] ) {
			// Its line is there to tell its variations apart.
			if ( '' !== $quantity || ( '' !== $status && self::get_status( $status ) !== $state['status'] ) ) {
				throw new Repostock_Exception( esc_html__( 'This product has variations: use one line for each.', 'repostock-for-woocommerce' ) );
			}
		} elseif ( '' !== $quantity && $quantity !== $state['quantity'] ) {
			if ( ! preg_match( '/^\d{1,6}$/', $quantity ) ) {
				throw new Repostock_Exception( esc_html__( 'Enter a whole number, 0 or higher.', 'repostock-for-woocommerce' ) );
			}
			if ( 'parent' === $state['managed'] ) {
				throw new Repostock_Exception( esc_html__( 'Uses the quantity of the product', 'repostock-for-woocommerce' ) );
			}
			$change['managed']  = 'yes';
			$change['quantity'] = (string) (int) $quantity;
		} elseif ( '' !== $status ) {
			$change['status'] = self::get_status( $status );
			if ( 'no' !== $state['managed'] && $change['status'] !== $state['status'] ) {
				throw new Repostock_Exception( esc_html__( 'This product uses a quantity: change the units.', 'repostock-for-woocommerce' ) );
			}
		}

		return array(
			'ok'       => true,
			'id'       => $product->get_id(),
			'name'     => wp_strip_all_tags( $product->get_name() ),
			'changed'  => $change !== $state,
			'original' => $state,
			'change'   => $change,
		);
	}

	/**
	 * Finds a stock status by its key or its name.
	 *
	 * @param string $text Text.
	 * @return string
	 * @throws Repostock_Exception If there is no such status.
	 */
	private static function get_status( $text ) {
		foreach ( wc_get_product_stock_status_options() as $key => $name ) {
			if ( 0 === strcasecmp( $text, $key ) || 0 === strcasecmp( $text, $name ) ) {
				return $key;
			}
		}
		throw new Repostock_Exception(
			esc_html(
				sprintf(
					/* translators: %s: list of stock statuses. */
					__( 'The status is not valid. Use one of these: %s.', 'repostock-for-woocommerce' ),
					implode( ', ', wc_get_product_stock_status_options() )
				)
			)
		);
	}

	/**
	 * Gets a product whose stock the user can change.
	 *
	 * @param int $id Product or variation.
	 * @return WC_Product
	 * @throws Repostock_Exception If there is none.
	 */
	private static function get_editable_product( $id ) {
		$product = $id ? wc_get_product( $id ) : false;
		if ( ! $product || ! $product->is_type( array( 'simple', 'variation', 'variable' ) ) || ! in_array( $product->get_status(), array( 'publish', 'private' ), true ) ) {
			throw new Repostock_Exception( esc_html__( 'The product does not exist.', 'repostock-for-woocommerce' ) );
		}
		if ( ! current_user_can( 'edit_post', $product->is_type( 'variation' ) ? $product->get_parent_id() : $id ) ) {
			throw new Repostock_Exception( esc_html__( 'You are not allowed to edit this product.', 'repostock-for-woocommerce' ) );
		}
		return $product;
	}

	/**
	 * Reads a text field of the request.
	 *
	 * @param array  $data Data.
	 * @param string $key  Key.
	 * @return string
	 */
	private static function field( array $data, $key ) {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : '';
	}

	/**
	 * Validates and saves one row.
	 *
	 * @param int   $id   Product or variation.
	 * @param array $item Data received.
	 * @return WC_Product
	 * @throws Repostock_Exception If it cannot be saved.
	 */
	private static function save_item( $id, array $item ) {
		$product = self::get_editable_product( $id );

		// Never overwrites an order or someone else's change made in the meantime.
		$before = self::get_state( $product );
		$seen   = isset( $item['original'] ) && is_array( $item['original'] ) ? $item['original'] : array();
		foreach ( $before as $key => $value ) {
			if ( self::field( $seen, $key ) !== $value ) {
				throw new Repostock_Exception(
					esc_html__( 'The stock changed while you were editing. This is the current value: check it and save again.', 'repostock-for-woocommerce' ),
					$product // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output.
				);
			}
		}

		if ( '1' === self::field( $item, 'managed' ) ) {
			$quantity = self::field( $item, 'quantity' );
			if ( ! preg_match( '/^\d{1,6}$/', $quantity ) ) {
				throw new Repostock_Exception( esc_html__( 'Enter a whole number, 0 or higher.', 'repostock-for-woocommerce' ) );
			}
			$product->set_manage_stock( true );
			$product->set_stock_quantity( (int) $quantity ); // WooCommerce works out the status on save.
		} else {
			if ( $product->is_type( 'variable' ) ) {
				throw new Repostock_Exception( esc_html__( 'A shared quantity can only be removed from the product page.', 'repostock-for-woocommerce' ) );
			}
			$status = self::field( $item, 'status' );
			if ( ! array_key_exists( $status, wc_get_product_stock_status_options() ) ) {
				throw new Repostock_Exception( esc_html__( 'The status is not valid.', 'repostock-for-woocommerce' ) );
			}
			$product->set_manage_stock( false );
			$product->set_stock_status( $status );
		}

		$product->save();

		$after = self::get_state( wc_get_product( $id ) );
		wc_get_logger()->info(
			sprintf(
				'User #%1$d, product #%2$d: quantity "%3$s" -> "%4$s", status %5$s -> %6$s',
				get_current_user_id(),
				$id,
				$before['quantity'],
				$after['quantity'],
				$before['status'],
				$after['status']
			),
			array( 'source' => 'repostock' )
		);

		return $product;
	}

	/**
	 * State of a row as shown on screen.
	 *
	 * @param WC_Product $product Product.
	 * @return array managed (yes|no|parent), quantity and status.
	 */
	public static function get_state( $product ) {
		$managed = $product->get_manage_stock();
		$managed = 'parent' === $managed ? 'parent' : ( $managed ? 'yes' : 'no' );
		return array(
			'managed'  => $managed,
			'quantity' => 'no' === $managed ? '' : (string) wc_stock_amount( $product->get_stock_quantity() ),
			'status'   => $product->get_stock_status(),
		);
	}
}
