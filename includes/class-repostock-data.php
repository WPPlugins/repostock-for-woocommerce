<?php
/**
 * Reads stock data. This class never writes.
 *
 * @package Repostock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches and classifies products and variations.
 */
class Repostock_Data {

	const OUT       = 0;
	const BACKORDER = 1;
	const LOW       = 2;
	const IN        = 3;

	const LEVELS = array(
		'out'       => self::OUT,
		'backorder' => self::BACKORDER,
		'low'       => self::LOW,
		'in'        => self::IN,
	);

	/**
	 * Rows already built in this request.
	 *
	 * @var array|null
	 */
	private static $rows = null;

	/**
	 * All rows that can be restocked: simple products, variations, and variable
	 * products that manage stock at product level.
	 *
	 * @return array
	 */
	public static function get_rows() {
		if ( null !== self::$rows ) {
			return self::$rows;
		}

		global $wpdb;

		// Live stock is needed, so these reads are not cached. No user input is used.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$posts = $wpdb->get_results(
			"SELECT p.ID, p.post_type, p.post_parent, p.post_title, p.post_excerpt, p.menu_order
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent
			WHERE ( p.post_type = 'product' AND p.post_status IN ('publish','private') )
			OR ( p.post_type = 'product_variation' AND p.post_status IN ('publish','private')
				AND parent.post_type = 'product' AND parent.post_status IN ('publish','private') )",
			OBJECT_K
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$metas = $wpdb->get_results(
			"SELECT m.post_id, m.meta_key, m.meta_value
			FROM {$wpdb->postmeta} m
			INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE p.post_type IN ('product','product_variation') AND p.post_status IN ('publish','private')
			AND m.meta_key IN ('_manage_stock','_stock','_stock_status','_backorders','_low_stock_amount','_sku')"
		);
		foreach ( $metas as $meta ) {
			if ( isset( $posts[ $meta->post_id ] ) ) {
				$posts[ $meta->post_id ]->{$meta->meta_key} = $meta->meta_value;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$types = $wpdb->get_results(
			"SELECT tr.object_id, t.slug
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			WHERE tt.taxonomy = 'product_type'",
			OBJECT_K
		);

		$rows = array();
		foreach ( $posts as $id => $post ) {
			$parent = null;

			if ( 'product_variation' === $post->post_type ) {
				$parent = isset( $posts[ $post->post_parent ] ) ? $posts[ $post->post_parent ] : null;
				$type   = isset( $types[ $post->post_parent ] ) ? $types[ $post->post_parent ]->slug : 'simple';
				// Skips variations left behind by a product that is no longer variable.
				if ( ! $parent || 'variable' !== $type ) {
					continue;
				}
			} else {
				$type = isset( $types[ $id ] ) ? $types[ $id ]->slug : 'simple';
				if ( 'simple' !== $type && ! ( 'variable' === $type && 'yes' === self::meta( $post, '_manage_stock' ) ) ) {
					continue;
				}
			}

			// A variation without its own quantity inherits the one of its product, if any.
			$source = $post;
			if ( $parent && 'yes' !== self::meta( $post, '_manage_stock' ) && 'yes' === self::meta( $parent, '_manage_stock' ) ) {
				$source = $parent;
			}
			$managed = 'yes' === self::meta( $source, '_manage_stock' );

			$rows[] = array(
				'id'         => (int) $id,
				'product_id' => $parent ? (int) $post->post_parent : (int) $id,
				'title'      => $parent ? $parent->post_title : $post->post_title,
				'detail'     => $parent ? ( '' !== $post->post_excerpt ? $post->post_excerpt : $post->post_title ) : '',
				'is_child'   => (bool) $parent,
				'type'       => $parent ? 'variation' : $type,
				'sku'        => self::meta( $post, '_sku' ),
				'quantity'   => $managed ? (float) self::meta( $source, '_stock' ) : null,
				'level'      => self::level( $source, $managed ),
				'status'     => '' !== self::meta( $source, '_stock_status' ) ? self::meta( $source, '_stock_status' ) : 'instock',
				'order'      => (int) $post->menu_order,
				'parent'     => $parent ? array(
					'sku'    => self::meta( $parent, '_sku' ),
					'status' => '' !== self::meta( $parent, '_stock_status' ) ? self::meta( $parent, '_stock_status' ) : 'instock',
				) : null,
			);
		}

		self::$rows = $rows;
		return $rows;
	}

	/**
	 * Filters, sorts and groups rows, as the list shows them.
	 *
	 * @param array $rows Rows.
	 * @param array $args level, category, s, orderby and order.
	 * @return array
	 */
	public static function filter( array $rows, array $args ) {
		$args += array_fill_keys( array( 'level', 'category', 's', 'orderby', 'order' ), '' );

		$level    = isset( self::LEVELS[ $args['level'] ] ) ? self::LEVELS[ $args['level'] ] : null;
		$category = absint( $args['category'] );
		$search   = self::normalize( $args['s'] );
		$allowed  = null;

		if ( $category ) {
			$children = get_term_children( $category, 'product_cat' );
			$terms    = array_merge( array( $category ), is_wp_error( $children ) ? array() : $children );
			$objects  = get_objects_in_term( $terms, 'product_cat' );
			$allowed  = is_wp_error( $objects ) ? array() : array_flip( $objects );
		}

		$rows = array_filter(
			$rows,
			static function ( $row ) use ( $level, $allowed, $search ) {
				if ( null !== $level && $level !== $row['level'] ) {
					return false;
				}
				if ( null !== $allowed && ! isset( $allowed[ $row['product_id'] ] ) ) {
					return false;
				}
				if ( '' === $search ) {
					return true;
				}
				// Every word has to be found.
				$text = self::normalize( $row['title'] . ' ' . $row['detail'] . ' ' . $row['sku'] );
				foreach ( preg_split( '/\s+/', $search ) as $word ) {
					if ( false === strpos( $text, $word ) ) {
						return false;
					}
				}
				return true;
			}
		);

		$field = in_array( $args['orderby'], array( 'title', 'sku', 'quantity', 'level' ), true ) ? $args['orderby'] : 'level';
		return self::group( self::sort( $rows, $field, 'desc' === $args['order'] ? 'desc' : 'asc' ) );
	}

	/**
	 * Lowercase text without accents, for searching.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize( $text ) {
		return trim( strtolower( remove_accents( $text ) ) );
	}

	/**
	 * Number of rows per level.
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	public static function count_levels( array $rows ) {
		$count = array(
			self::OUT       => 0,
			self::BACKORDER => 0,
			self::LOW       => 0,
			self::IN        => 0,
		);
		foreach ( $rows as $row ) {
			++$count[ $row['level'] ];
		}
		return $count;
	}

	/**
	 * Sorts rows. By default, what needs restocking comes first.
	 *
	 * @param array  $rows  Rows.
	 * @param string $field level, title, sku or quantity.
	 * @param string $order asc or desc.
	 * @return array
	 */
	public static function sort( array $rows, $field = 'level', $order = 'asc' ) {
		$sign = 'desc' === $order ? -1 : 1;
		usort(
			$rows,
			static function ( $a, $b ) use ( $field, $sign ) {
				if ( 'quantity' === $field ) {
					// Rows without a quantity always go last.
					if ( ( null === $a['quantity'] ) !== ( null === $b['quantity'] ) ) {
						return null === $a['quantity'] ? 1 : -1;
					}
					$result = $sign * ( $a['quantity'] <=> $b['quantity'] );
				} elseif ( 'level' === $field ) {
					$result = $sign * ( $a['level'] <=> $b['level'] );
				} else {
					$result = $sign * strnatcasecmp( remove_accents( $a[ $field ] ), remove_accents( $b[ $field ] ) );
				}
				if ( 0 === $result ) {
					$result = strnatcasecmp( remove_accents( $a['title'] ), remove_accents( $b['title'] ) );
				}
				if ( 0 === $result ) {
					$result = array( $a['product_id'], $a['order'], $a['id'] ) <=> array( $b['product_id'], $b['order'], $b['id'] );
				}
				return $result;
			}
		);
		return $rows;
	}

	/**
	 * Puts the variations of each product together, keeping the order of the list:
	 * each group takes the place of its first row.
	 *
	 * @param array $rows Sorted rows.
	 * @return array
	 */
	public static function group( array $rows ) {
		$groups = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $groups[ $row['product_id'] ] ) ) {
				$groups[ $row['product_id'] ] = array();
			}
			if ( $row['is_child'] ) {
				$groups[ $row['product_id'] ][] = $row;
			} else {
				array_unshift( $groups[ $row['product_id'] ], $row ); // The product goes before its variations.
			}
		}
		return $groups ? array_merge( ...array_values( $groups ) ) : array();
	}

	/**
	 * Number of variations, and how many are out of stock, per product.
	 *
	 * @param array $rows Rows.
	 * @return array
	 */
	public static function count_variations( array $rows ) {
		$count = array();
		foreach ( $rows as $row ) {
			if ( ! $row['is_child'] ) {
				continue;
			}
			if ( ! isset( $count[ $row['product_id'] ] ) ) {
				$count[ $row['product_id'] ] = array(
					'total' => 0,
					'out'   => 0,
				);
			}
			++$count[ $row['product_id'] ]['total'];
			if ( self::OUT === $row['level'] ) {
				++$count[ $row['product_id'] ]['out'];
			}
		}
		return $count;
	}

	/**
	 * Classifies a row.
	 *
	 * @param object $source  Product the stock comes from.
	 * @param bool   $managed Whether it has a quantity.
	 * @return int
	 */
	private static function level( $source, $managed ) {
		$status = self::meta( $source, '_stock_status' );

		if ( 'onbackorder' === $status ) {
			return self::BACKORDER;
		}
		if ( 'outofstock' === $status ) {
			return self::OUT;
		}
		if ( $managed ) {
			$quantity = (float) self::meta( $source, '_stock' );
			if ( $quantity <= (float) get_option( 'woocommerce_notify_no_stock_amount', 0 ) && in_array( self::meta( $source, '_backorders' ), array( '', 'no' ), true ) ) {
				return self::OUT;
			}
			$minimum = self::meta( $source, '_low_stock_amount' );
			$minimum = '' === $minimum ? get_option( 'woocommerce_notify_low_stock_amount', 2 ) : $minimum;
			if ( $quantity <= (float) $minimum ) {
				return self::LOW;
			}
		}
		return self::IN;
	}

	/**
	 * Reads an already loaded meta value.
	 *
	 * @param object $post Row.
	 * @param string $key  Meta key.
	 * @return string
	 */
	private static function meta( $post, $key ) {
		return isset( $post->$key ) ? (string) $post->$key : '';
	}
}
