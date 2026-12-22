<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Contact_Mapping;

/**
 * Payload of a product or a variation for the Products API of Yespo (POST /api/v1/products).
 *
 * The mapper does not decide whether the product belongs to the catalog (Yespo_Product_Eligibility), sends nothing and
 * writes nothing to the table of the sync. A payload never holds null: a field without a value is left out, and what a
 * product may have had before is named in "remove".
 *
 * Use one mapper for one request to Yespo: all its products get the same "updatedDate", which is larger than any date of
 * the earlier mappers of the site (Yespo ignores an update with an older date).
 *
 * Map a product in a request of its own site: after switch_to_blog() the permalink settings and the attribute taxonomies
 * are still those of the site the request started on.
 */
class Yespo_Product_Mapper
{
	const ACTION_CREATE = 'create';
	const ACTION_UPDATE = 'update';

	// Characters Yespo takes.
	const DESCRIPTION_LIMIT = 10000;
	const BRAND_LIMIT       = 256;

	// Name of the category of a product without categories.
	const DEFAULT_CATEGORY = 'Uncategorized';

	const CATEGORY_TAXONOMY = 'product_cat';

	// Fields of the payload that are no data of the product: they stay out of the hash.
	const UNHASHED_FIELDS = array( 'action', 'updatedDate', 'remove' );

	// Languages whose region is a part of the language of the catalog; every other catalog is named by the language alone.
	const REGIONAL_LANGUAGES = array( 'pt', 'zh' );

	// Names Yespo takes as the key of a tag; it rejects the whole product for any other one.
	const TAG_KEY_PATTERN = '/^[A-Za-z0-9_.-]+$/D';

	// Ukrainian and Russian letters of a slug (lowercase) in Latin ones. A letter of both languages is written as in
	// Ukrainian.
	const CYRILLIC_LETTERS = array(
		'а' => 'a',
		'б' => 'b',
		'в' => 'v',
		'г' => 'h',
		'ґ' => 'g',
		'д' => 'd',
		'е' => 'e',
		'є' => 'ye',
		'ё' => 'e',
		'ж' => 'zh',
		'з' => 'z',
		'и' => 'y',
		'і' => 'i',
		'ї' => 'yi',
		'й' => 'y',
		'к' => 'k',
		'л' => 'l',
		'м' => 'm',
		'н' => 'n',
		'о' => 'o',
		'п' => 'p',
		'р' => 'r',
		'с' => 's',
		'т' => 't',
		'у' => 'u',
		'ф' => 'f',
		'х' => 'kh',
		'ц' => 'ts',
		'ч' => 'ch',
		'ш' => 'sh',
		'щ' => 'shch',
		'ъ' => '',
		'ы' => 'y',
		'ь' => '',
		'э' => 'e',
		'ю' => 'yu',
		'я' => 'ya',
	);

	/**
	 * @var array<int, string> "updatedDate" of this mapper by blog id.
	 */
	private $updated_dates = array();

	/**
	 * Language of the catalog of the current site ("languageCode" of the request): the pinned one of the state, if there is
	 * one; otherwise the main language of the site, as the translation provider or else the locale of the site gives it.
	 * "uk_UA" is "uk", "en_US" is "en", "pt_BR" is "pt-BR".
	 *
	 * @return string
	 */
	public static function get_language_code() {
		$pinned = Yespo_Product_Sync_State::get()['catalog_language'];

		if ( '' !== $pinned ) {
			return $pinned;
		}

		$tag      = Yespo_Contact_Mapping::get_site_language();
		$language = strtok( $tag, '-' );

		return false === $language || in_array( $language, self::REGIONAL_LANGUAGES, true ) ? $tag : $language;
	}

	/**
	 * Read the data of many products at once before they are mapped one by one, so that the queries do not grow with each
	 * product: the products, the parents of the variations, their meta, terms and images.
	 *
	 * @param int[] $product_ids Ids of products and variations.
	 * @return void
	 */
	public static function prime_caches( array $product_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );

		if ( empty( $ids ) ) {
			return;
		}

		_prime_post_caches( $ids, true, true );

		$parents = array();

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( $post && $post->post_parent ) {
				$parents[] = (int) $post->post_parent;
			}
		}

		$parents = array_values( array_unique( $parents ) );

		if ( ! empty( $parents ) ) {
			_prime_post_caches( $parents, true, true );
		}

		$images = array();

		foreach ( array_merge( $ids, $parents ) as $id ) {
			$images[] = (int) get_post_meta( $id, '_thumbnail_id', true );
		}

		$images = array_values( array_unique( array_filter( $images ) ) );

		if ( ! empty( $images ) ) {
			_prime_post_caches( $images, false, true );
		}
	}

	/**
	 * @param \WC_Product $product  Product or variation of the catalog.
	 * @param array|null  $sync_row Its row of the table of the sync (Yespo_Products_Sync_Table::get()), null when there is none.
	 * @return array{product_id: int, parent_id: int, payload: array, payload_hash: string, tag_keys: string[]} The payload
	 *               and what the row keeps once Yespo accepts it.
	 */
	public function map( \WC_Product $product, $sync_row = null ) {
		$parent = null;

		if ( $product instanceof \WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$parent = $parent ? $parent : null;
		}

		$parent_id = $product instanceof \WC_Product_Variation ? (int) $product->get_parent_id() : 0;
		$payload   = array( 'productId' => (string) $product->get_id() );

		if ( $parent_id ) {
			$payload['itemGroupId'] = (string) $parent_id;
		}

		$payload['action']      = empty( $sync_row['payload_hash'] ) ? self::ACTION_CREATE : self::ACTION_UPDATE;
		$payload['updatedDate'] = $this->get_updated_date();

		$name = $this->clean_text( $product->get_name() );

		if ( '' !== $name ) {
			$payload['name'] = $name;
		}

		$payload['imageUrl']  = $this->get_image_url( $product, $parent );
		$payload['url']       = (string) $product->get_permalink();
		$payload['isInStock'] = $product->is_in_stock() ? 1 : 0;
		$payload             += $this->get_prices( $product );
		$payload['currency']  = get_woocommerce_currency();

		$payload['categories'] = $this->get_categories( $parent ? $parent : $product );

		$brand = $this->clean_text( (string) Yespo_Product_Brand_Resolver::get( $product ) );

		if ( '' !== $brand ) {
			$payload['brand'] = mb_substr( $brand, 0, self::BRAND_LIMIT, 'UTF-8' );
		}

		$description = $this->get_description( $product, $parent );

		if ( '' !== $description ) {
			$payload['description'] = $description;
		}

		$tags     = $this->get_tags( $product, $parent );
		$tag_keys = array_map( 'strval', array_keys( $tags ) );

		if ( ! empty( $tags ) ) {
			// Keys 0, 1, … would be encoded as a JSON list.
			$payload['tags'] = array_keys( $tags ) === range( 0, count( $tags ) - 1 ) ? (object) $tags : $tags;
		}

		$translations = $this->get_translations( $product );

		if ( ! empty( $translations ) ) {
			$payload['translations'] = $translations;
		}

		$payload_hash = sha1( (string) wp_json_encode( array_diff_key( $payload, array_flip( self::UNHASHED_FIELDS ) ) ) );

		$remove = $this->get_remove( $payload, $tag_keys, $sync_row );

		if ( ! empty( $remove ) ) {
			$payload['remove'] = $remove;
		}

		return array(
			'product_id'   => (int) $product->get_id(),
			'parent_id'    => $parent_id,
			'payload'      => $payload,
			'payload_hash' => $payload_hash,
			'tag_keys'     => $tag_keys,
		);
	}

	/**
	 * @return string The date of this mapper for the current site, taken on the first call.
	 */
	private function get_updated_date() {
		$blog_id = (int) get_current_blog_id();

		if ( ! isset( $this->updated_dates[ $blog_id ] ) ) {
			$this->updated_dates[ $blog_id ] = Yespo_Product_Sync_State::next_updated_date();
		}

		return $this->updated_dates[ $blog_id ];
	}

	/**
	 * Price and old price as a visitor of the shop sees them: with or without tax by the settings of the shop, rounded as
	 * shown. The customer of the current request is set aside, so the catalog does not depend on who triggered the send.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array price, and oldPrice when the regular price is higher.
	 */
	private function get_prices( \WC_Product $product ) {
		if ( '' === (string) $product->get_price() ) {
			return array();
		}

		$woocommerce = WC();
		$customer    = $woocommerce->customer;
		$decimals    = wc_get_price_decimals();
		$prices      = array();

		$woocommerce->customer = null;

		try {
			$prices['price'] = round( (float) wc_get_price_to_display( $product ), $decimals );
			$regular         = $product->get_regular_price();

			if ( '' !== (string) $regular ) {
				$old_price = round( (float) wc_get_price_to_display( $product, array( 'price' => $regular ) ), $decimals );

				if ( $old_price > $prices['price'] ) {
					$prices['oldPrice'] = $old_price;
				}
			}
		} finally {
			$woocommerce->customer = $customer;
		}

		return $prices;
	}

	/**
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent of a variation.
	 * @return string Image of the variation, else of the parent, else the placeholder of the shop.
	 */
	private function get_image_url( \WC_Product $product, $parent ) {
		foreach ( array_filter( array( $product, $parent ) ) as $source ) {
			$image_id = (int) $source->get_image_id();
			$url      = $image_id ? wp_get_attachment_image_url( $image_id, 'full' ) : false;

			if ( $url ) {
				return $url;
			}
		}

		return (string) wc_placeholder_img_src( 'full' );
	}

	/**
	 * @param \WC_Product $product Product, the parent for a variation.
	 * @return array[] Categories in the order of their ids; the default one when there is none.
	 */
	private function get_categories( \WC_Product $product ) {
		$categories = array();
		$term_ids   = array_map( 'intval', $product->get_category_ids() );

		sort( $term_ids );

		foreach ( $term_ids as $term_id ) {
			$term = get_term( $term_id, self::CATEGORY_TAXONOMY );

			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$path = array();

			foreach ( array_reverse( get_ancestors( $term_id, self::CATEGORY_TAXONOMY, 'taxonomy' ) ) as $ancestor_id ) {
				$ancestor = get_term( $ancestor_id, self::CATEGORY_TAXONOMY );

				if ( $ancestor instanceof \WP_Term ) {
					$path[] = $this->clean_text( $ancestor->name );
				}
			}

			$name   = $this->clean_text( $term->name );
			$path[] = $name;

			$categories[] = array(
				'id'   => (string) $term_id,
				'name' => $name,
				'path' => $path,
				'type' => 'category',
			);
		}

		if ( empty( $categories ) ) {
			$categories[] = array(
				'name' => self::DEFAULT_CATEGORY,
				'type' => 'category',
			);
		}

		return $categories;
	}

	/**
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent of a variation.
	 * @return string Plain text of the description of the variation, else of the parent; empty when there is none.
	 */
	private function get_description( \WC_Product $product, $parent ) {
		foreach ( array_filter( array( $product, $parent ) ) as $source ) {
			$html = wp_check_invalid_utf8( (string) $source->get_description(), true );
			// A "<" that starts no tag ("<=", "<3") is text; strip_tags() would take it for one and cut what follows.
			$html = (string) preg_replace( '#<(?![A-Za-z/!?\s])#', '&lt;', $html );
			// A space where a block ends, or the words of two blocks would stick together.
			$html = (string) preg_replace( '#<(?:br|/p|/div|/h[1-6]|/li|/ul|/ol|/tr|/td|/th|/table|/blockquote)(?=[\s/>])[^>]*>#i', '$0 ', $html );
			// Yespo rejects a description with a tag, also one that was written as entities and is a tag only now. Only
			// "<name…>" is cut out here: a second strip_tags() would also cut the text after "&lt;b" and "&lt;=". An unclosed
			// "<letter" stored as it is still takes the rest of the text with it in the first stripping (wp_strip_all_tags()).
			$text = (string) preg_replace( '#<[A-Za-z/!?][^>]*>#', ' ', $this->clean_text( $html ) );
			$text = $this->collapse_spaces( $text );

			if ( '' !== $text ) {
				return rtrim( mb_substr( $text, 0, self::DESCRIPTION_LIMIT, 'UTF-8' ), ' ' );
			}
		}

		return '';
	}

	/**
	 * Attributes as tags. A variation: the values of its own attributes ("Any …" has none) and the visible attributes of
	 * the parent that are not used for variations. Any other product: its visible attributes.
	 *
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent of a variation.
	 * @return array<string, string[]> Key of the attribute (get_tag_key()) => values.
	 */
	private function get_tags( \WC_Product $product, $parent ) {
		$tags   = array();
		$holder = $product;

		if ( $product instanceof \WC_Product_Variation ) {
			if ( ! $parent ) {
				return $tags;
			}

			$holder     = $parent;
			$attributes = $parent->get_attributes();

			foreach ( $product->get_attributes() as $key => $value ) {
				if ( '' === (string) $value || ! isset( $attributes[ $key ] ) || ! $attributes[ $key ]->get_variation() ) {
					continue;
				}

				$attribute = $attributes[ $key ];

				$this->add_tag( $tags, $attribute, $holder, array( $this->get_variation_value( $attribute, (string) $value ) ) );
			}
		}

		foreach ( $holder->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_visible() ) {
				continue;
			}

			if ( $holder !== $product && $attribute->get_variation() ) {
				continue;
			}

			if ( $attribute->is_taxonomy() ) {
				$values = wp_list_pluck( (array) $attribute->get_terms(), 'name' );
			} else {
				$values = $attribute->get_options();
			}

			$this->add_tag( $tags, $attribute, $holder, $values );
		}

		return $tags;
	}

	/**
	 * A variation holds the slug of a term of a global attribute, the value itself of a custom one.
	 *
	 * @param \WC_Product_Attribute $attribute Attribute of the parent.
	 * @param string                $value     Value of the variation.
	 * @return string
	 */
	private function get_variation_value( \WC_Product_Attribute $attribute, $value ) {
		if ( ! $attribute->is_taxonomy() ) {
			return $value;
		}

		foreach ( (array) $attribute->get_terms() as $term ) {
			if ( $term instanceof \WP_Term && $term->slug === $value ) {
				return $term->name;
			}
		}

		$term = get_term_by( 'slug', $value, $attribute->get_name() );

		return $term ? $term->name : $value;
	}

	/**
	 * Key of the tag of an attribute: its slug (without "pa_" for a global attribute, made from the name for a custom one) in
	 * ASCII. Cyrillic and accented letters are written in Latin ones, every other run of characters Yespo does not take in a
	 * key becomes one "-".
	 *
	 * The one place that says what the key is.
	 *
	 * @param \WC_Product_Attribute $attribute Attribute.
	 * @param \WC_Product           $holder    Product of the attribute.
	 * @return string Empty when nothing is left of the slug.
	 */
	private function get_tag_key( \WC_Product_Attribute $attribute, \WC_Product $holder ) {
		// A fixed locale here and below: with the one of the site a change of its language would change the keys.
		$slug = $attribute->is_taxonomy()
			? (string) preg_replace( '/^pa_/', '', urldecode( $attribute->get_name() ) )
			: urldecode( sanitize_title( remove_accents( $attribute->get_name(), 'en_US' ) ) );

		$slug = remove_accents( $slug, 'en_US' );
		// The apostrophe inside a Ukrainian word is not written in Latin.
		$slug = (string) preg_replace( '/(?<=\p{Cyrillic})[\'’ʼ](?=\p{Cyrillic})/u', '', $slug );
		$key  = (string) preg_replace( '/[^A-Za-z0-9_.-]+/u', '-', strtr( $slug, self::CYRILLIC_LETTERS ) );

		return trim( (string) preg_replace( '/-{2,}/', '-', $key ), '-' );
	}

	/**
	 * @param array                 $tags      Tags, by reference.
	 * @param \WC_Product_Attribute $attribute Attribute the values belong to.
	 * @param \WC_Product           $holder    Product of the attribute.
	 * @param array                 $values    Values as they are stored.
	 * @return void
	 */
	private function add_tag( array &$tags, \WC_Product_Attribute $attribute, \WC_Product $holder, array $values ) {
		$key    = $this->get_tag_key( $attribute, $holder );
		$values = array_values( array_filter( array_map( array( $this, 'clean_text' ), $values ), 'strlen' ) );

		if ( ! preg_match( self::TAG_KEY_PATTERN, $key ) || empty( $values ) ) {
			return;
		}

		// Attributes with the same key are one tag.
		$tags[ $key ] = array_values( array_unique( array_merge( isset( $tags[ $key ] ) ? $tags[ $key ] : array(), $values ) ) );
	}

	/**
	 * @param \WC_Product $product Product or variation.
	 * @return array[] One object per language ({language: fields}), ordered by language.
	 */
	private function get_translations( \WC_Product $product ) {
		$translations = Yespo_Translations::get_provider()->get_translations( $product );
		$result       = array();

		ksort( $translations );

		foreach ( $translations as $language => $fields ) {
			$fields = array_filter(
				(array) $fields,
				static function ( $value ) {
					return null !== $value && '' !== $value;
				}
			);

			if ( ! empty( $fields ) ) {
				$result[] = array( $language => $fields );
			}
		}

		return $result;
	}

	/**
	 * What the product has not now and may have had: the optional fields without a value and the tags of the last accepted
	 * send that are gone.
	 *
	 * @param array      $payload  Payload so far.
	 * @param string[]   $tag_keys Tag keys of the payload.
	 * @param array|null $sync_row Row of the product.
	 * @return array "fields" and "tags", each only when it names something.
	 */
	private function get_remove( array $payload, array $tag_keys, $sync_row ) {
		$fields = array();

		if ( ! isset( $payload['oldPrice'] ) ) {
			$fields[] = 'oldPrice';
		}

		if ( ! isset( $payload['description'] ) ) {
			$fields[] = 'description';
		}

		if ( ! isset( $payload['brand'] ) && Yespo_Product_Brand_Resolver::is_active() ) {
			$fields[] = 'brand';
		}

		$tags = empty( $sync_row['tag_keys'] ) ? array() : array_values( array_diff( $sync_row['tag_keys'], $tag_keys ) );

		return array_filter(
			array(
				'fields' => $fields,
				'tags'   => $tags,
			)
		);
	}

	/**
	 * @param mixed $text Value as WordPress stores it (it may hold HTML and entities).
	 * @return string Plain text on one line.
	 */
	private function clean_text( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return $this->collapse_spaces( wp_check_invalid_utf8( $text, true ) );
	}

	/**
	 * @param string $text Plain text.
	 * @return string The text on one line, with single spaces.
	 */
	private function collapse_spaces( $text ) {
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ), ' ' );
	}
}
