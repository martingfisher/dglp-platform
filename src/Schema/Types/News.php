<?php
/**
 * News fields.
 *
 * @package DGL
 */

declare( strict_types=1 );

namespace DGL\Schema\Types;

use DGL\Org\Options;
use DGL\Schema\Field;
use DGL\Schema\TypeDefinition;

defined( 'ABSPATH' ) || exit;

/**
 * News carries the least of its own, because the shared basics already cover a
 * headline, a story and an image. It never expires on its own: a story about
 * something that happened stays true.
 */
final class News implements TypeDefinition {

	/**
	 * @return Field[]
	 */
	public static function fields(): array {
		return [
			// "Date of the story" went in December 2026: it only repeated the
			// date the item was published. A story's date is its publish date.
			// Where in Leeds, from the ward list, so people can find news for
			// their area. Both optional: plenty of news is about nowhere.
			new Field(
				key: 'all_areas',
				label: __( 'All areas of Leeds', 'dgl-platform' ),
				type: Field::CHECKBOX,
				help: __( 'Tick if this is for the whole city. It then shows whichever area somebody looks for.', 'dgl-platform' ),
			),
			new Field(
				key: 'areas',
				label: __( 'Or the areas it relates to', 'dgl-platform' ),
				type: Field::CHOICES,
				options: \DGL\Schema\Types\Venue::wards(),
				help: __( 'Tick as many as apply, or none.', 'dgl-platform' ),
			),
			new Field(
				key: 'source_url',
				label: __( 'Read more link', 'dgl-platform' ),
				type: Field::URL,
				help: __( 'A link to the full story on your own site, if there is one.', 'dgl-platform' ),
			),
		];
	}

	/**
	 * Pure: the ward a free-text location from before the list existed
	 * points at, or ''. A ward named in the text wins; anything else that
	 * says Leeds is Leeds-wide; the rest is left for the member to choose.
	 */
	public static function ward_from_text( string $text ): string {
		$text = strtolower( trim( $text ) );

		if ( '' === $text ) {
			return '';
		}

		foreach ( Options::wards() as $key => $label ) {
			$label = strtolower( (string) $label );

			if ( 'leeds_wide' === $key ) {
				continue;
			}

			if ( str_contains( $text, $label ) || ( strlen( $text ) >= 5 && str_starts_with( $label, $text ) ) ) {
				return (string) $key;
			}
		}

		return str_contains( $text, 'leeds' ) ? 'leeds_wide' : '';
	}

	/**
	 * Schema 14: news "Location" (free text) became "Area of Leeds" (the
	 * ward list). Each old location that names a ward, or Leeds, is carried
	 * over; the old text stays in the database, unused.
	 */
	public static function migrate_locations(): void {
		$ids = get_posts(
			[
				'post_type'      => \DGL\PostTypes::NEWS,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => 'dgl_location', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a one-off upgrade.
			]
		);

		foreach ( $ids as $id ) {
			if ( ! empty( get_post_meta( (int) $id, 'dgl_all_areas', true ) ) || ! empty( get_post_meta( (int) $id, 'dgl_areas', true ) ) ) {
				continue;
			}

			$ward = self::ward_from_text( (string) get_post_meta( (int) $id, 'dgl_location', true ) );

			if ( 'leeds_wide' === $ward ) {
				update_post_meta( (int) $id, 'dgl_all_areas', true );
			} elseif ( '' !== $ward ) {
				update_post_meta( (int) $id, 'dgl_areas', [ $ward ] );
			}
		}
	}

	public static function expiry_field(): ?string {
		return null;
	}

	public static function expiry_fallback(): ?string {
		return null;
	}

	public static function has_contact(): bool {
		return true;
	}

	public static function has_topics(): bool {
		return true;
	}
}
