<?php
/**
 * Error whose message can be shown to the user.
 *
 * @package Repostock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Repostock exception.
 */
class Repostock_Exception extends Exception {

	/**
	 * Product whose current values must be sent back, if any.
	 *
	 * @var WC_Product|null
	 */
	private $product;

	/**
	 * Constructor.
	 *
	 * @param string          $message Message.
	 * @param WC_Product|null $product Product.
	 */
	public function __construct( $message, $product = null ) {
		parent::__construct( $message );
		$this->product = $product;
	}

	/**
	 * Product to refresh on screen.
	 *
	 * @return WC_Product|null
	 */
	public function get_product() {
		return $this->product;
	}
}
