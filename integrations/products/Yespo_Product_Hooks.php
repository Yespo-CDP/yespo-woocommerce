<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Site_State;

/**
 * Changes of products and variations of a site put their ids into the queue of the product sync (Yespo_Products_Queue).
 * Nothing is sent and nothing is decided here: the queue runner looks at the product as it is when it sends it, and a product
 * that is gone by then is deleted in Yespo.
 *
 * The ids are collected in memory per site and written at the end of the request, so that an import or a bulk edit does not
 * write once per hook. A site that has collected CHUNK_SIZE ids writes them at once (a long process keeps little in memory
 * and loses little when it is killed), and so does the end of every Action Scheduler action.
 *
 * A changed product brings its variations with it: they take their name, link, image, categories and visibility from it.
 * They are read with one query per write. A variation brings only itself.
 *
 * A change of a term (renamed category, brand or attribute value, renamed attribute) may concern thousands of products: only
 * an action is queued for it (Yespo_Products_Term_Expansion). A term that is added to or removed from a product, also while
 * the term is deleted, queues that product.
 *
 * While the product sync is off nothing is collected; only the brand source still follows a new slug of its attribute.
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Product_Hooks
{
	// Priority on "shutdown": after nearly all other callbacks have saved, before the async runner of Action Scheduler (10).
	const SHUTDOWN_PRIORITY = 9;

	// Priority on the actions of a scheduled sale: after WooCommerce has applied it (10).
	const SALE_PRIORITY = 20;

	const CATEGORY_TAXONOMY = 'product_cat';

	// Taxonomies of WooCommerce that hold the product type and the catalog visibility.
	const PRODUCT_TAXONOMIES = array( 'product_type', 'product_visibility' );

	/**
	 * Ids not written yet: blog id => product or variation id => take its variations too.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private static $ids = array();

	/**
	 * Changed terms not queued yet: blog id => "taxonomy:term id" => array( taxonomy, term id ).
	 *
	 * @var array
	 */
	private static $terms = array();

	/**
	 * Variations of products that are being deleted: blog id => product id => variation ids.
	 *
	 * @var array
	 */
	private static $variations = array();

	/**
	 * Terms as they were before the edit that runs: blog id => term id => what of the term is sent.
	 *
	 * @var array
	 */
	private static $old_terms = array();

	/**
	 * Child categories of categories that are being deleted: blog id => term id => child term ids.
	 *
	 * @var array
	 */
	private static $old_children = array();

	/**
	 * Hook the changes.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_new_product', array( __CLASS__, 'on_product' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product' ) );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'on_variation' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_variation' ) );

		// Stock can change without a save of the product object, for example by a sale.
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_product' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'on_variation' ) );

		// The start and the end of a scheduled sale of one product. The price of a variation follows the dates by itself, so
		// WooCommerce does not save it then and no hook above fires. The argument is the product or variation id.
		add_action( 'wc_product_start_scheduled_sale', array( __CLASS__, 'on_product' ), self::SALE_PRIORITY );
		add_action( 'wc_product_end_scheduled_sale', array( __CLASS__, 'on_product' ), self::SALE_PRIORITY );

		// Publication, trash and restore, also by code that uses WordPress only.
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete' ), 10, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'after_delete' ), 10, 2 );

		// Both fire only when a relation really changes.
		add_action( 'added_term_relationship', array( __CLASS__, 'on_relation' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'on_relation' ), 10, 3 );

		add_action( 'edit_terms', array( __CLASS__, 'before_term_edit' ), 10, 2 );
		add_action( 'edited_term', array( __CLASS__, 'after_term_edit' ), 10, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'before_term_delete' ), 10, 2 );
		add_action( 'delete_term', array( __CLASS__, 'after_term_delete' ), 10, 3 );
		add_action( 'woocommerce_attribute_updated', array( __CLASS__, 'on_attribute' ), 10, 3 );

		add_action( 'shutdown', array( __CLASS__, 'flush' ), self::SHUTDOWN_PRIORITY, 0 );
		// What other "shutdown" callbacks save later (deferred product sync of WooCommerce).
		add_action( 'shutdown', array( __CLASS__, 'flush' ), PHP_INT_MAX, 0 );
		add_action( 'action_scheduler_after_execute', array( __CLASS__, 'flush' ), 10, 0 );

		add_action( Yespo_Products_Term_Expansion::HOOK, array( Yespo_Products_Term_Expansion::class, 'run' ), 10, 3 );
	}

	/**
	 * @param int $product_id Product that was created or changed, or the product or variation a scheduled sale is about.
	 * @return void
	 */
	public static function on_product( $product_id ) {
		self::collect( $product_id, true );
	}

	/**
	 * @param int $variation_id Variation that was created or changed.
	 * @return void
	 */
	public static function on_variation( $variation_id ) {
		self::collect( $variation_id, false );
	}

	/**
	 * @param \WC_Product $product Product or variation whose stock quantity changed.
	 * @return void
	 */
	public static function on_stock( $product ) {
		if ( $product instanceof \WC_Product ) {
			self::collect( $product->get_id(), ! $product instanceof \WC_Product_Variation );
		}
	}

	/**
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public static function on_status( $new_status, $old_status, $post ) {
		// The empty draft of the "Add new" screen was never in the catalog.
		if ( 'auto-draft' === $new_status || ! self::is_product_post( $post ) ) {
			return;
		}

		self::collect( $post->ID, 'product' === $post->post_type );
	}

	/**
	 * The variations of a product are read while they are still its variations.
	 *
	 * @param int      $post_id Post that is going to be deleted for good.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function before_delete( $post_id, $post = null ) {
		if ( ! self::is_product_post( $post ) || 'product' !== $post->post_type || ! Yespo_Product_Sync_State::is_enabled() ) {
			return;
		}

		self::$variations[ get_current_blog_id() ][ (int) $post_id ] = self::get_variation_ids( array( (int) $post_id ) );
	}

	/**
	 * Ids are collected once the post is gone: a run of the queue must not find it any more and take it for unchanged.
	 *
	 * @param int      $post_id Deleted post.
	 * @param \WP_Post $post    Post as it was.
	 * @return void
	 */
	public static function after_delete( $post_id, $post = null ) {
		if ( ! self::is_product_post( $post ) ) {
			return;
		}

		$blog_id = get_current_blog_id();

		if ( isset( self::$variations[ $blog_id ][ (int) $post_id ] ) ) {
			foreach ( self::$variations[ $blog_id ][ (int) $post_id ] as $variation_id ) {
				self::collect( $variation_id, false );
			}

			unset( self::$variations[ $blog_id ][ (int) $post_id ] );
		}

		self::collect( $post_id, false );
	}

	/**
	 * A category, brand, attribute value, type or visibility was added to a product or taken from it.
	 *
	 * @param int       $object_id Object of the relation.
	 * @param int|int[] $tt_ids    Term taxonomy ids.
	 * @param string    $taxonomy  Taxonomy.
	 * @return void
	 */
	public static function on_relation( $object_id, $tt_ids, $taxonomy = '' ) {
		if ( in_array( $taxonomy, self::PRODUCT_TAXONOMIES, true ) || self::is_sent_taxonomy( $taxonomy ) ) {
			self::collect( $object_id, true );
		}
	}

	/**
	 * @param int    $term_id  Term that is going to be edited.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function before_term_edit( $term_id, $taxonomy ) {
		if ( ! self::is_sent_taxonomy( $taxonomy ) ) {
			return;
		}

		self::$old_terms[ get_current_blog_id() ][ (int) $term_id ] = self::get_term_data( $term_id, $taxonomy );
	}

	/**
	 * Only the name, the slug (a part of links) and the parent (the path of a category) of a term reach the catalog.
	 *
	 * @param int    $term_id  Edited term.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function after_term_edit( $term_id, $tt_id, $taxonomy ) {
		if ( ! self::is_sent_taxonomy( $taxonomy ) ) {
			return;
		}

		$blog_id = get_current_blog_id();
		$old     = isset( self::$old_terms[ $blog_id ][ (int) $term_id ] ) ? self::$old_terms[ $blog_id ][ (int) $term_id ] : null;

		unset( self::$old_terms[ $blog_id ][ (int) $term_id ] );

		if ( null === $old || self::get_term_data( $term_id, $taxonomy ) !== $old ) {
			self::collect_term( $taxonomy, $term_id );
		}
	}

	/**
	 * The children of a deleted category move up: their path changes. They are read while they are still its children.
	 *
	 * @param int    $term_id  Term that is going to be deleted.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function before_term_delete( $term_id, $taxonomy ) {
		if ( self::CATEGORY_TAXONOMY !== $taxonomy || ! Yespo_Product_Sync_State::is_enabled() ) {
			return;
		}

		$children = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'parent'     => (int) $term_id,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		self::$old_children[ get_current_blog_id() ][ (int) $term_id ] = is_array( $children ) ? $children : array();
	}

	/**
	 * The products of the deleted term itself are collected by on_relation() while WordPress takes the term from them.
	 *
	 * @param int    $term_id  Deleted term.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function after_term_delete( $term_id, $tt_id, $taxonomy ) {
		$blog_id = get_current_blog_id();

		if ( self::CATEGORY_TAXONOMY !== $taxonomy || ! isset( self::$old_children[ $blog_id ][ (int) $term_id ] ) ) {
			return;
		}

		foreach ( self::$old_children[ $blog_id ][ (int) $term_id ] as $child_id ) {
			self::collect_term( $taxonomy, $child_id );
		}

		unset( self::$old_children[ $blog_id ][ (int) $term_id ] );
	}

	/**
	 * A renamed attribute changes the keys of the tags, a new slug the links of variations and the taxonomy the brand may be
	 * taken from. WooCommerce calls this before it renames the taxonomy; the action for the products is queued at the end of
	 * the request.
	 *
	 * @param int    $attribute_id Attribute.
	 * @param array  $data         Its new data.
	 * @param string $old_slug     Slug it had, without "pa_".
	 * @return void
	 */
	public static function on_attribute( $attribute_id, $data, $old_slug = '' ) {
		if ( empty( $data['attribute_name'] ) ) {
			return;
		}

		if ( '' !== (string) $old_slug ) {
			Yespo_Product_Sync_State::rename_brand_attribute( $old_slug, $data['attribute_name'] );
		}

		self::collect_term( wc_attribute_taxonomy_name( $data['attribute_name'] ), 0 );
	}

	/**
	 * Write what was collected: the ids into the queue of their site, the changed terms as actions of their site.
	 *
	 * @return void
	 */
	public static function flush() {
		foreach ( array_keys( self::$ids ) as $blog_id ) {
			self::write_ids( $blog_id );
		}

		$terms       = self::$terms;
		self::$terms = array();

		foreach ( $terms as $blog_id => $jobs ) {
			self::run_on_site(
				$blog_id,
				static function () use ( $jobs ) {
					foreach ( $jobs as $job ) {
						Yespo_Products_Term_Expansion::schedule( $job[0], $job[1] );
					}
				}
			);
		}
	}

	/**
	 * Variations of products, in any status (in the trash too). One query per CHUNK_SIZE products.
	 *
	 * @param int[] $product_ids Ids; ids without variations add nothing.
	 * @return int[]
	 */
	public static function get_variation_ids( array $product_ids ) {
		global $wpdb;

		$variation_ids = array();

		foreach ( array_chunk( $product_ids, Yespo_Products_Queue::CHUNK_SIZE ) as $chunk ) {
			$in = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'product_variation' AND post_parent IN ({$in})", array_merge( array( $wpdb->posts ), $chunk ) ) );

			foreach ( $found as $id ) {
				$variation_ids[] = (int) $id;
			}
		}

		return $variation_ids;
	}

	/**
	 * Remember a changed product or variation of the current site.
	 *
	 * @param int  $id              Id.
	 * @param bool $with_variations Take its variations too.
	 * @return void
	 */
	private static function collect( $id, $with_variations ) {
		$id = (int) $id;

		if ( $id <= 0 || ! Yespo_Product_Sync_State::is_enabled() ) {
			return;
		}

		$blog_id = get_current_blog_id();

		self::$ids[ $blog_id ][ $id ] = $with_variations || ! empty( self::$ids[ $blog_id ][ $id ] );

		if ( count( self::$ids[ $blog_id ] ) >= Yespo_Products_Queue::CHUNK_SIZE ) {
			self::write_ids( $blog_id );
		}
	}

	/**
	 * Remember a changed term of the current site.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term, 0 for every term of the taxonomy.
	 * @return void
	 */
	private static function collect_term( $taxonomy, $term_id ) {
		if ( ! Yespo_Product_Sync_State::is_enabled() ) {
			return;
		}

		self::$terms[ get_current_blog_id() ][ $taxonomy . ':' . (int) $term_id ] = array( $taxonomy, (int) $term_id );
	}

	/**
	 * Put the collected ids of one site into its queue, with the variations of the products among them.
	 *
	 * @param int $blog_id Site the ids were collected on.
	 * @return void
	 */
	private static function write_ids( $blog_id ) {
		if ( empty( self::$ids[ $blog_id ] ) ) {
			return;
		}

		$ids = self::$ids[ $blog_id ];
		unset( self::$ids[ $blog_id ] );

		self::run_on_site(
			$blog_id,
			static function () use ( $ids ) {
				$parents = array_keys( array_filter( $ids ) );

				Yespo_Products_Queue::add( array_merge( array_keys( $ids ), self::get_variation_ids( $parents ) ) );
			}
		);
	}

	/**
	 * Call inside the site the ids or terms belong to. Not for a site that was deleted meanwhile or does not run the plugin.
	 *
	 * @param int      $blog_id  Site.
	 * @param callable $callback Called without arguments.
	 * @return void
	 */
	private static function run_on_site( $blog_id, $callback ) {
		if ( ! is_multisite() ) {
			$callback();

			return;
		}

		if ( ! Yespo_Site_State::is_active_on_site( $blog_id ) ) {
			return;
		}

		switch_to_blog( $blog_id );

		try {
			$callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * @param mixed $post Post.
	 * @return bool A product or a variation.
	 */
	private static function is_product_post( $post ) {
		return $post instanceof \WP_Post && ( 'product' === $post->post_type || 'product_variation' === $post->post_type );
	}

	/**
	 * Is the taxonomy a part of what is sent, while the product sync is on: the categories, the attributes (tags) and the
	 * taxonomy the brand is taken from.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	private static function is_sent_taxonomy( $taxonomy ) {
		if ( ! Yespo_Product_Sync_State::is_enabled() ) {
			return false;
		}

		return self::CATEGORY_TAXONOMY === $taxonomy
			|| 0 === strpos( $taxonomy, 'pa_' )
			|| Yespo_Product_Brand_Source::get_setting()['source'] === $taxonomy;
	}

	/**
	 * @param int    $term_id  Term.
	 * @param string $taxonomy Taxonomy.
	 * @return array|null Name, slug and parent; null when there is no such term.
	 */
	private static function get_term_data( $term_id, $taxonomy ) {
		$term = get_term( (int) $term_id, $taxonomy );

		return $term instanceof \WP_Term ? array( $term->name, $term->slug, (int) $term->parent ) : null;
	}
}
