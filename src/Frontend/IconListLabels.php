<?php
/**
 * Names for the links in Greenshift icon lists.
 *
 * @package DGL
 */

declare( strict_types=1 );

namespace DGL\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Greenshift's icon list makes each linked item clickable with an empty link
 * laid over the item, and puts the item's words beside it, outside the link.
 * A screen reader finds a link with no name ("link", and nothing else) and a
 * line of plain text after it. The footer's Cookies, Terms, Complaints and
 * Contact links were all like this, and so are the link cards on the home
 * page (WCAG 2.4.4 and 4.1.2).
 *
 * The block's own settings hold each item's words, so the link is named from
 * them as the block is drawn. Nothing in the stored page changes, so editing
 * the block in WordPress stays as it was, and a list added later is covered.
 * A link that already has a name (aria-label or title) is left alone.
 */
final class IconListLabels {

	public const BLOCK = 'greenshift-blocks/iconlist';

	public static function init(): void {
		add_filter( 'render_block_' . self::BLOCK, [ self::class, 'name_links' ], 10, 2 );
	}

	/**
	 * @param array<string,mixed> $block
	 */
	public static function name_links( string $html, array $block ): string {
		$items = (array) ( $block['attrs']['iconsList'] ?? [] );

		if ( [] === $items || ! str_contains( $html, 'gspb_iconsList__link' ) ) {
			return $html;
		}

		return self::label( $html, $items );
	}

	/**
	 * The markup with each item's link named after the item's words.
	 *
	 * @param array<int,mixed> $items The block's iconsList attribute, in order.
	 */
	public static function label( string $html, array $items ): string {
		$names = [];

		foreach ( array_values( $items ) as $i => $item ) {
			$names[ $i ] = self::words( (string) ( is_array( $item ) ? ( $item['content'] ?? '' ) : '' ) );
		}

		$tags    = new \WP_HTML_Tag_Processor( $html );
		$current = null;

		while ( $tags->next_tag() ) {
			$class = (string) $tags->get_attribute( 'class' );

			if ( str_contains( ' ' . $class . ' ', ' gspb_iconsList__item ' ) ) {
				$id      = $tags->get_attribute( 'data-id' );
				$current = is_string( $id ) && ctype_digit( $id ) ? (int) $id : null;
				continue;
			}

			if ( 'A' !== $tags->get_tag() || ! str_contains( ' ' . $class . ' ', ' gspb_iconsList__link ' ) || null === $current ) {
				continue;
			}

			$named = '' !== trim( (string) $tags->get_attribute( 'aria-label' ) ) || '' !== trim( (string) $tags->get_attribute( 'title' ) );
			$name  = $names[ $current ] ?? '';

			if ( ! $named && '' !== $name ) {
				$tags->set_attribute( 'aria-label', $name );
			}

			$current = null;
		}

		return $tags->get_updated_html();
	}

	/**
	 * An item's words as plain text: its content can carry markup.
	 */
	private static function words( string $content ): string {
		$text = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
