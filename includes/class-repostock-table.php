<?php
/**
 * Native WordPress list table with the stock.
 *
 * @package Repostock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Products and variations.
 */
class Repostock_Table extends WP_List_Table {

	/**
	 * Rows per level.
	 *
	 * @var array
	 */
	private $count = array();

	/**
	 * Variations per product.
	 *
	 * @var array
	 */
	private $variations = array();

	/**
	 * Product of the last row printed.
	 *
	 * @var int
	 */
	private $current = 0;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'repostock-row',
				'plural'   => 'repostock-rows',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Sanitized query argument. It only filters the list, nothing is saved.
	 *
	 * @param string $key Argument.
	 * @return string
	 */
	private function get_arg( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private function get_level() {
		$level = $this->get_arg( 'level' );
		return isset( Repostock_Data::LEVELS[ $level ] ) ? $level : '';
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox">',
			'product'  => __( 'Product', 'repostock-for-woocommerce' ),
			'sku'      => __( 'SKU', 'repostock-for-woocommerce' ),
			'status'   => __( 'Status', 'repostock-for-woocommerce' ),
			'quantity' => __( 'Quantity', 'repostock-for-woocommerce' ),
			'result'   => '<span class="screen-reader-text">' . esc_html__( 'Result', 'repostock-for-woocommerce' ) . '</span>',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'product'  => array( 'title', false ),
			'sku'      => array( 'sku', false ),
			'status'   => array( 'level', false ),
			'quantity' => array( 'quantity', false ),
		);
	}

	/**
	 * Table classes. Without stripes, so that the groups stand out.
	 *
	 * @return array
	 */
	protected function get_table_classes() {
		return array_diff( parent::get_table_classes(), array( 'striped' ) );
	}

	/**
	 * Primary column.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'product';
	}

	/**
	 * Bulk actions. The script applies them as unsaved changes.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return array(
			'instock'    => __( 'Mark as in stock', 'repostock-for-woocommerce' ),
			'outofstock' => __( 'Mark as out of stock', 'repostock-for-woocommerce' ),
		);
	}

	/**
	 * Tabs.
	 *
	 * @return array
	 */
	protected function get_views() {
		$labels = array(
			''          => __( 'All', 'repostock-for-woocommerce' ),
			'out'       => __( 'Out of stock', 'repostock-for-woocommerce' ),
			'low'       => __( 'Low stock', 'repostock-for-woocommerce' ),
			'backorder' => __( 'On backorder', 'repostock-for-woocommerce' ),
			'in'        => __( 'In stock', 'repostock-for-woocommerce' ),
		);
		$views  = array();
		foreach ( $labels as $key => $label ) {
			$total = '' === $key ? array_sum( $this->count ) : $this->count[ Repostock_Data::LEVELS[ $key ] ];
			if ( 'backorder' === $key && ! $total ) {
				continue;
			}
			$views[ $key ? $key : 'all' ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( Repostock_Admin::get_url( $key ? array( 'level' => $key ) : array() ) ),
				$this->get_level() === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $total ) )
			);
		}
		return $views;
	}

	/**
	 * Keeps the tab when searching or filtering.
	 */
	public function hidden_fields() {
		if ( $this->get_level() ) {
			echo '<input type="hidden" name="level" value="' . esc_attr( $this->get_level() ) . '">';
		}
	}

	/**
	 * Prepares the rows.
	 */
	public function prepare_items() {
		$rows        = Repostock_Data::get_rows();
		$this->count = Repostock_Data::count_levels( $rows );

		$this->variations = Repostock_Data::count_variations( $rows );

		$rows = Repostock_Data::filter(
			$rows,
			array(
				'level'    => $this->get_level(),
				'category' => $this->get_arg( 'category' ),
				's'        => $this->get_arg( 's' ),
				'orderby'  => $this->get_arg( 'orderby' ),
				'order'    => $this->get_arg( 'order' ),
			)
		);

		$per_page = min( 200, max( 10, $this->get_items_per_page( 'repostock_per_page', 50 ) ) );
		$total    = count( $rows );
		$pages    = (int) ceil( $total / $per_page );
		$page     = max( 1, min( $this->get_pagenum(), max( 1, $pages ) ) );
		$rows     = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );

		if ( $rows ) {
			_prime_post_caches( array_unique( array_merge( wp_list_pluck( $rows, 'id' ), wp_list_pluck( $rows, 'product_id' ) ) ) );
		}

		$this->items = array();
		foreach ( $rows as $row ) {
			$row['product'] = wc_get_product( $row['id'] );
			if ( $row['product'] ) {
				$row['state']  = Repostock_Ajax::get_state( $row['product'] );
				$this->items[] = $row;
			}
		}

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => $pages,
			)
		);
	}

	/**
	 * Same as the native one, but without a nonce in the URL: this form only filters.
	 *
	 * @param string $which top or bottom.
	 */
	protected function display_tablenav( $which ) {
		echo '<div class="tablenav ' . esc_attr( $which ) . '">';
		if ( $this->has_items() ) {
			echo '<div class="alignleft actions bulkactions">';
			$this->bulk_actions( $which );
			echo '</div>';
		}
		$this->extra_tablenav( $which );
		$this->pagination( $which );
		echo '<br class="clear"></div>';
	}

	/**
	 * Category filter.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';
		wp_dropdown_categories(
			array(
				'taxonomy'        => 'product_cat',
				'name'            => 'category',
				'id'              => 'repostock-category',
				'show_option_all' => __( 'All categories', 'repostock-for-woocommerce' ),
				'selected'        => absint( $this->get_arg( 'category' ) ),
				'hierarchical'    => true,
				'orderby'         => 'name',
				'hide_empty'      => true,
			)
		);
		submit_button( __( 'Filter', 'repostock-for-woocommerce' ), '', '', false );
		echo '</div>';
	}

	/**
	 * Message when there is nothing to show.
	 */
	public function no_items() {
		esc_html_e( 'No products match this filter.', 'repostock-for-woocommerce' );
	}

	/**
	 * Prints a row, with its original values to detect changes.
	 *
	 * @param array $item Row.
	 */
	public function single_row( $item ) {
		if ( $item['is_child'] && $this->current !== $item['product_id'] ) {
			$this->parent_row( $item );
		}
		$this->current = $item['product_id'];
		printf(
			'<tr class="repostock-row repostock-%1$s%4$s" data-id="%2$d" data-original="%3$s">',
			esc_attr( array_search( $item['level'], Repostock_Data::LEVELS, true ) ),
			(int) $item['id'],
			esc_attr( wp_json_encode( $item['state'] ) ),
			$item['is_child'] ? ' repostock-child' : ''
		);
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * Checkbox.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return '<input type="checkbox" class="repostock-select" aria-label="' . esc_attr( $this->get_name( $item ) ) . '">';
	}

	/**
	 * Full name.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	private function get_name( $item ) {
		return $item['title'] . ( '' !== $item['detail'] ? ' — ' . $item['detail'] : '' );
	}

	/**
	 * Product.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_product( $item ) {
		$product = $item['product'];
		$notes   = array();

		if ( $product->is_type( 'variable' ) ) {
			$notes[] = $this->get_summary( $item['product_id'] );
			$notes[] = __( 'Quantity shared by its variations', 'repostock-for-woocommerce' );
		} elseif ( ! $item['is_child'] ) {
			$notes[] = __( 'Simple product', 'repostock-for-woocommerce' );
		}
		if ( 'private' === $product->get_status() ) {
			$notes[] = $item['is_child'] ? __( 'Disabled variation', 'repostock-for-woocommerce' ) : __( 'Private', 'repostock-for-woocommerce' );
		}

		if ( $item['is_child'] ) {
			$name = '<span class="screen-reader-text">' . esc_html( $item['title'] ) . ' — </span><span class="repostock-variation">' . esc_html( $item['detail'] ) . '</span>';
		} else {
			$name = $this->get_title_link( $item['product_id'], $item['title'] );
		}
		return $this->get_product_html( $product, $name, $notes );
	}

	/**
	 * Product name, linked to its edit screen.
	 *
	 * @param int    $product_id Product.
	 * @param string $title      Name.
	 * @return string
	 */
	private function get_title_link( $product_id, $title ) {
		$edit = get_edit_post_link( $product_id );
		return $edit ? '<a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : '<strong>' . esc_html( $title ) . '</strong>';
	}

	/**
	 * Image, name and notes.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $name    Name, already escaped.
	 * @param array      $notes   Notes.
	 * @return string
	 */
	private function get_product_html( $product, $name, array $notes ) {
		$html = '<div class="repostock-product">' . $product->get_image( array( 48, 48 ) ) . '<div>' . $name;
		foreach ( $notes as $note ) {
			$html .= '<span class="repostock-note">' . esc_html( $note ) . '</span>';
		}
		return $html . '</div></div>';
	}

	/**
	 * Summary of a variable product, such as "Variable product · 3 variations · 2 out of stock".
	 *
	 * @param int $product_id Product.
	 * @return string
	 */
	private function get_summary( $product_id ) {
		$count = isset( $this->variations[ $product_id ] ) ? $this->variations[ $product_id ] : array(
			'total' => 0,
			'out'   => 0,
		);
		$parts = array(
			__( 'Variable product', 'repostock-for-woocommerce' ),
			/* translators: %d: number of variations. */
			sprintf( _n( '%d variation', '%d variations', $count['total'], 'repostock-for-woocommerce' ), $count['total'] ),
		);
		if ( $count['out'] ) {
			/* translators: %d: number of variations out of stock. */
			$parts[] = sprintf( __( '%d out of stock', 'repostock-for-woocommerce' ), $count['out'] );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Prints the heading of a variable product.
	 *
	 * @param array $item First of its variations on this page.
	 */
	private function parent_row( $item ) {
		$product = wc_get_product( $item['product_id'] );
		if ( ! $product ) {
			return;
		}
		printf(
			'<tr class="repostock-parent"><th class="check-column"></th><td class="column-product column-primary" colspan="%d">',
			(int) max( 1, $this->get_column_count() - 1 )
		);
		echo wp_kses_post( $this->get_product_html( $product, $this->get_title_link( $item['product_id'], $item['title'] ), array( $this->get_summary( $item['product_id'] ) ) ) );
		echo '</td></tr>';
	}

	/**
	 * SKU.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_sku( $item ) {
		return '' !== $item['sku'] ? esc_html( $item['sku'] ) : '—';
	}

	/**
	 * Status.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		/* translators: %s: product name. */
		$label = sprintf( __( 'Status of %s', 'repostock-for-woocommerce' ), $this->get_name( $item ) );
		$html  = '<select class="repostock-status" autocomplete="off" aria-label="' . esc_attr( $label ) . '"' . disabled( 'no' !== $item['state']['managed'], true, false ) . '>';
		foreach ( wc_get_product_stock_status_options() as $key => $name ) {
			$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $item['state']['status'], $key, false ) . '>' . esc_html( $name ) . '</option>';
		}
		return $html . '</select>';
	}

	/**
	 * Quantity.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_quantity( $item ) {
		$managed = $item['state']['managed'];
		/* translators: %s: product name. */
		$label = sprintf( __( 'Units of %s', 'repostock-for-woocommerce' ), $this->get_name( $item ) );

		$html  = '<label class="repostock-track"><input type="checkbox" class="repostock-managed" autocomplete="off"' . checked( $managed, 'yes', false ) . disabled( $item['product']->is_type( 'variable' ), true, false ) . '> ' . esc_html__( 'Stock management', 'repostock-for-woocommerce' ) . '</label>';
		$html .= '<input type="number" class="repostock-quantity small-text" min="0" max="999999" step="1" inputmode="numeric" autocomplete="off" value="' . esc_attr( $item['state']['quantity'] ) . '" aria-label="' . esc_attr( $label ) . '"' . disabled( $managed, 'parent', false ) . '>';
		if ( 'parent' === $managed ) {
			$html .= '<span class="repostock-note">' . esc_html__( 'Uses the quantity of the product', 'repostock-for-woocommerce' ) . '</span>';
		}
		return $html;
	}

	/**
	 * Placeholder for the result of saving.
	 *
	 * @return string
	 */
	protected function column_result() {
		return '<span class="repostock-result" role="status"></span>';
	}
}
