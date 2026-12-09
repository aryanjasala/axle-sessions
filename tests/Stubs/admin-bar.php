<?php
/**
 * Enough of WP_Admin_Bar for tests of the nodes a plugin adds: add_node() keeps
 * what an earlier call set and merges meta, as core does; nodes keep the order
 * they were added in.
 *
 * Generated from _dev/repo-template. Do not edit it in a plugin.
 *
 * @package AryanX\Axle\Sessions
 */

// phpcs:ignoreFile

if ( ! class_exists( 'WP_Admin_Bar' ) ) {
	class WP_Admin_Bar {
		/** @var array<string, object> */
		private $nodes = array();

		public function add_node( $args ) {
			$defaults = array(
				'id'     => false,
				'title'  => false,
				'parent' => false,
				'href'   => false,
				'group'  => false,
				'meta'   => array(),
			);
			if ( isset( $this->nodes[ $args['id'] ] ) ) {
				$defaults = get_object_vars( $this->nodes[ $args['id'] ] );
				if ( ! empty( $defaults['meta'] ) && ! empty( $args['meta'] ) ) {
					$args['meta'] = array_merge( $defaults['meta'], $args['meta'] );
				}
			}
			$this->nodes[ $args['id'] ] = (object) array_merge( $defaults, $args );
		}

		public function add_menu( $args ) {
			$this->add_node( $args );
		}

		public function get_node( $id ) {
			return isset( $this->nodes[ $id ] ) ? clone $this->nodes[ $id ] : null;
		}

		public function get_nodes() {
			$nodes = array();
			foreach ( $this->nodes as $id => $node ) {
				$nodes[ $id ] = clone $node;
			}
			return $nodes;
		}

		public function remove_node( $id ) {
			unset( $this->nodes[ $id ] );
		}
	}
}
