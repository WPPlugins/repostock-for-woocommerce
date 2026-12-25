<?php
/**
 * Stock screen, dashboard widget and assets.
 *
 * @package Repostock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin side.
 */
class Repostock_Admin {

	const PAGE = 'repostock';

	/**
	 * List table.
	 *
	 * @var Repostock_Table|null
	 */
	private static $table = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add_dashboard_widget' ) );
		add_filter( 'set_screen_option_repostock_per_page', array( __CLASS__, 'save_per_page' ), 10, 3 );
		add_filter( 'plugin_action_links_' . plugin_basename( REPOSTOCK_FILE ), array( __CLASS__, 'add_link' ) );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function get_url( array $args = array() ) {
		return add_query_arg(
			array(
				'post_type' => 'product',
				'page'      => self::PAGE,
			) + $args,
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Adds "Stock" under Products.
	 */
	public static function add_menu() {
		$hook = add_submenu_page(
			'edit.php?post_type=product',
			__( 'Stock', 'repostock-for-woocommerce' ),
			__( 'Stock', 'repostock-for-woocommerce' ),
			Repostock_Ajax::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' ),
			1
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'load' ) );
		}
	}

	/**
	 * Creates the table early, so the screen options show up.
	 */
	public static function load() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once REPOSTOCK_DIR . 'includes/class-repostock-table.php';
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Rows per page', 'repostock-for-woocommerce' ),
				'default' => 50,
				'option'  => 'repostock_per_page',
			)
		);
		self::$table = new Repostock_Table();
	}

	/**
	 * Validates the rows per page.
	 *
	 * @param mixed  $status Previous value.
	 * @param string $option Option.
	 * @param int    $value  Value sent.
	 * @return int
	 */
	public static function save_per_page( $status, $option, $value ) {
		return min( 200, max( 10, absint( $value ) ) );
	}

	/**
	 * Link in the plugins list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function add_link( $links ) {
		if ( current_user_can( Repostock_Ajax::CAPABILITY ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::get_url() ) . '">' . esc_html__( 'View stock', 'repostock-for-woocommerce' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * CSS and JS, only on this screen.
	 *
	 * @param string $hook Screen.
	 */
	public static function enqueue( $hook ) {
		if ( 'product_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'repostock', plugins_url( 'assets/repostock.css', REPOSTOCK_FILE ), array(), REPOSTOCK_VERSION );
		wp_enqueue_script( 'repostock', plugins_url( 'assets/repostock.js', REPOSTOCK_FILE ), array(), REPOSTOCK_VERSION, true );
		wp_add_inline_script(
			'repostock',
			'var repostock = ' . wp_json_encode(
				array(
					'url'     => admin_url( 'admin-ajax.php', 'relative' ),
					'refresh' => Repostock_Ajax::REFRESH,
					'action'  => Repostock_Ajax::ACTION,
					'nonce'   => wp_create_nonce( Repostock_Ajax::ACTION ),
					'batch'   => Repostock_Ajax::BATCH,
					'export'  => Repostock_Ajax::EXPORT,
					'preview' => Repostock_Ajax::PREVIEW,
					'lines'   => Repostock_Ajax::LINES,
					'csv'     => array(
						// Spreadsheets expect a semicolon where the comma is the decimal separator.
						'delimiter' => ',' === $GLOBALS['wp_locale']->number_format['decimal_point'] ? ';' : ',',
						'file'      => 'stock-' . wp_date( 'Y-m-d' ) . '.csv',
						'columns'   => array(
							'id'       => __( 'ID', 'repostock-for-woocommerce' ),
							'sku'      => __( 'SKU', 'repostock-for-woocommerce' ),
							'type'     => __( 'Type', 'repostock-for-woocommerce' ),
							'parent'   => __( 'Parent product', 'repostock-for-woocommerce' ),
							'product'  => __( 'Product', 'repostock-for-woocommerce' ),
							'status'   => __( 'Status', 'repostock-for-woocommerce' ),
							'quantity' => __( 'Quantity', 'repostock-for-woocommerce' ),
						),
						'statuses'  => wc_get_product_stock_status_options(),
					),
					'text'    => array(
						'change'   => __( '1 unsaved change', 'repostock-for-woocommerce' ),
						/* translators: %d: number of changes. */
						'changes'  => __( '%d unsaved changes', 'repostock-for-woocommerce' ),
						'saving'   => __( 'Saving…', 'repostock-for-woocommerce' ),
						'saved'    => __( 'Saved', 'repostock-for-woocommerce' ),
						'session'  => __( 'Your session has expired. Log in again in another tab and save again: your changes are still here.', 'repostock-for-woocommerce' ),
						'network'  => __( 'The server could not be reached. Check your connection and save again.', 'repostock-for-woocommerce' ),
						/* translators: %d: HTTP error code. */
						'error'    => __( 'It could not be saved: the server returned an error (%d). Reload the page and try again.', 'repostock-for-woocommerce' ),
						'quantity' => __( 'Enter a whole number, 0 or higher.', 'repostock-for-woocommerce' ),
						'managed'  => __( 'This product uses a quantity: change the units.', 'repostock-for-woocommerce' ),
						'pending'  => __( 'Save or discard your changes first.', 'repostock-for-woocommerce' ),
						'file'     => __( 'This file cannot be read. Use a CSV file with a heading row, of up to 2 MB.', 'repostock-for-woocommerce' ),
						'columns'  => __( 'The file needs an "ID" or "SKU" column, and a "Quantity" or "Status" column.', 'repostock-for-woocommerce' ),
						'reading'  => __( 'Checking the file…', 'repostock-for-woocommerce' ),
						'repeated' => __( 'This product is more than once in the file.', 'repostock-for-woocommerce' ),
						/* translators: 1: products that will change, 2: unchanged lines, 3: lines with errors. */
						'summary'  => __( 'Will change: %1$s. Unchanged: %2$s. With errors: %3$s.', 'repostock-for-woocommerce' ),
						/* translators: 1: products saved, 2: products not saved. */
						'done'     => __( 'Saved: %1$s. Not saved: %2$s.', 'repostock-for-woocommerce' ),
						/* translators: 1: products processed, 2: total. */
						'progress' => __( 'Saving %1$s of %2$s…', 'repostock-for-woocommerce' ),
						/* translators: %s: line number in the file. */
						'line'     => __( 'Line %s', 'repostock-for-woocommerce' ),
						/* translators: %s: number of rows. */
						'more'     => __( 'And %s more.', 'repostock-for-woocommerce' ),
						'close'    => __( 'Close', 'repostock-for-woocommerce' ),
						'cancel'   => __( 'Cancel', 'repostock-for-woocommerce' ),
						'select'   => __( 'Select at least one product first.', 'repostock-for-woocommerce' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Renders the screen.
	 */
	public static function render() {
		if ( ! current_user_can( Repostock_Ajax::CAPABILITY ) || ! self::$table ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'repostock-for-woocommerce' ) );
		}
		self::$table->prepare_items();
		?>
		<div class="wrap repostock">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Stock', 'repostock-for-woocommerce' ); ?></h1>
			<button type="button" class="page-title-action repostock-export"><?php esc_html_e( 'Export CSV', 'repostock-for-woocommerce' ); ?></button>
			<button type="button" class="page-title-action repostock-import"><?php esc_html_e( 'Import CSV', 'repostock-for-woocommerce' ); ?></button>
			<input type="file" class="repostock-file" accept=".csv,text/csv" aria-label="<?php esc_attr_e( 'Import CSV', 'repostock-for-woocommerce' ); ?>" hidden>
			<hr class="wp-header-end">
			<p><?php esc_html_e( 'Out of stock products come first. Type the units you actually have (that will be the stock) and click "Save changes".', 'repostock-for-woocommerce' ); ?></p>
			<?php if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Stock management is turned off in WooCommerce. Turn it on in WooCommerce → Settings → Products → Inventory to use quantities.', 'repostock-for-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<noscript><div class="notice notice-error inline"><p><?php esc_html_e( 'Turn on JavaScript to save the stock.', 'repostock-for-woocommerce' ); ?></p></div></noscript>
			<?php self::$table->views(); ?>
			<form method="get" id="repostock-form">
				<input type="hidden" name="post_type" value="product">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<?php
				self::$table->hidden_fields();
				self::$table->search_box( __( 'Search name or SKU', 'repostock-for-woocommerce' ), 'repostock' );
				self::$table->display();
				?>
			</form>
			<div class="repostock-bar" hidden>
				<span class="repostock-bar-text" role="status" aria-live="polite"></span>
				<button type="button" class="button repostock-discard"><?php esc_html_e( 'Discard', 'repostock-for-woocommerce' ); ?></button>
				<button type="button" class="button button-primary repostock-save"><?php esc_html_e( 'Save changes', 'repostock-for-woocommerce' ); ?></button>
			</div>
			<dialog class="repostock-dialog" aria-labelledby="repostock-dialog-title">
				<h2 id="repostock-dialog-title"><?php esc_html_e( 'Import CSV', 'repostock-for-woocommerce' ); ?></h2>
				<p class="repostock-dialog-text" role="status" aria-live="polite"></p>
				<div class="repostock-dialog-scroll">
					<ul class="repostock-dialog-errors"></ul>
					<table class="widefat striped" hidden>
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Product', 'repostock-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Now', 'repostock-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'New', 'repostock-for-woocommerce' ); ?></th>
						</tr></thead>
						<tbody></tbody>
					</table>
				</div>
				<p class="repostock-dialog-buttons">
					<button type="button" class="button repostock-dialog-close"></button>
					<button type="button" class="button button-primary repostock-dialog-save"><?php esc_html_e( 'Save changes', 'repostock-for-woocommerce' ); ?></button>
				</p>
			</dialog>
		</div>
		<?php
	}

	/**
	 * Adds the dashboard widget.
	 */
	public static function add_dashboard_widget() {
		if ( current_user_can( Repostock_Ajax::CAPABILITY ) ) {
			wp_add_dashboard_widget( 'repostock_out_of_stock', __( 'Out of stock products', 'repostock-for-woocommerce' ), array( __CLASS__, 'render_dashboard_widget' ), null, null, 'normal', 'high' );
		}
	}

	/**
	 * Renders the dashboard widget.
	 */
	public static function render_dashboard_widget() {
		$data = get_transient( 'repostock_dashboard' );
		if ( ! is_array( $data ) ) {
			$out = array();
			foreach ( Repostock_Data::get_rows() as $row ) {
				if ( Repostock_Data::OUT === $row['level'] ) {
					$out[] = $row;
				}
			}
			$data = array(
				'total' => count( $out ),
				'rows'  => array_slice( Repostock_Data::sort( $out ), 0, 10 ),
			);
			set_transient( 'repostock_dashboard', $data, 5 * MINUTE_IN_SECONDS );
		}

		if ( ! $data['total'] ) {
			echo '<p>' . esc_html__( 'Everything is in stock.', 'repostock-for-woocommerce' ) . '</p>';
			return;
		}
		echo '<p><strong>' . esc_html(
			sprintf(
				/* translators: %d: number of products. */
				_n( '%d product to restock', '%d products to restock', $data['total'], 'repostock-for-woocommerce' ),
				$data['total']
			)
		) . '</strong></p><ul>';
		foreach ( $data['rows'] as $row ) {
			echo '<li>' . esc_html( $row['title'] . ( '' !== $row['detail'] ? ' — ' . $row['detail'] : '' ) ) . '</li>';
		}
		echo '</ul><p><a class="button button-primary" href="' . esc_url( self::get_url( array( 'level' => 'out' ) ) ) . '">' . esc_html__( 'View and restock', 'repostock-for-woocommerce' ) . '</a></p>';
	}
}
