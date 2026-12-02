<?php
/**
 * "Tidy with AI": the headline, summary and description sent to the dgl-tidy
 * Worker, and its suggestions shown back to the member.
 *
 * @package DGL
 */

declare( strict_types=1 );

namespace DGL\Tidy;

use DGL\Content;
use DGL\Dashboard\UploadEndpoint;
use DGL\Dashboard\Wizard;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The Worker holds the Anthropic key; this site holds only the Worker's
 * address and a token for it. Nothing is saved here: the browser gets the
 * suggestions, the member picks what to use, and the ordinary save applies
 * it. The member's text goes to Anthropic for the tidy and nowhere else.
 *
 * Off unless both options are set, so the button simply is not there.
 */
final class Tidy {

	public const ACTION        = 'dgl_tidy';
	public const OPTION_URL    = 'dgl_tidy_url';
	public const OPTION_TOKEN  = 'dgl_tidy_token';

	/** Tidies a person may ask for in an hour. */
	public const PER_HOUR = 30;

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'handle' ] );
	}

	public static function available(): bool {
		return '' !== self::url() && '' !== (string) get_option( self::OPTION_TOKEN, '' );
	}

	private static function url(): string {
		$url = trim( (string) get_option( self::OPTION_URL, '' ) );

		return str_starts_with( $url, 'https://' ) ? $url : '';
	}

	/**
	 * Pure: what to send, trimmed to the Worker's limits.
	 *
	 * @param array<string, mixed> $raw
	 * @return array{title: string, summary: string, body: string}
	 */
	public static function payload( array $raw ): array {
		$text = static fn( string $key, int $max ): string => mb_substr( is_scalar( $raw[ $key ] ?? '' ) ? trim( (string) $raw[ $key ] ) : '', 0, $max );

		return [
			'title'   => $text( 'title', 300 ),
			'summary' => $text( 'summary', 1500 ),
			'body'    => $text( 'body', 30000 ),
		];
	}

	/**
	 * Pure: the Worker's answer made safe for the page. Headline and summary
	 * are plain text; the description is cleaned the same way the save cleans
	 * it, so a suggestion can never put anything on the page a member could
	 * not have typed.
	 *
	 * @param array<string, mixed> $answer
	 * @return array{fields: array<string, array{value: string, changed: bool, held: bool, corrections: array<int, array{from: string, to: string}>}>, notes: string[]}|null
	 */
	public static function suggestions( array $answer ): ?array {
		if ( empty( $answer['ok'] ) || ! is_array( $answer['fields'] ?? null ) ) {
			return null;
		}

		$fields = [];

		foreach ( [ 'title', 'summary', 'body' ] as $key ) {
			$field = (array) ( $answer['fields'][ $key ] ?? [] );
			$value = (string) ( $field['value'] ?? '' );

			// Each spelling change, so the member checks the word, not just the sentence.
			$corrections = [];

			foreach ( array_slice( (array) ( $field['corrections'] ?? [] ), 0, 20 ) as $pair ) {
				$from = trim( wp_strip_all_tags( (string) ( $pair['from'] ?? '' ) ) );
				$to   = trim( wp_strip_all_tags( (string) ( $pair['to'] ?? '' ) ) );

				if ( '' !== $from && '' !== $to && $from !== $to ) {
					$corrections[] = [ 'from' => mb_substr( $from, 0, 60 ), 'to' => mb_substr( $to, 0, 60 ) ];
				}
			}

			$clean     = static fn( string $v ): string => 'body' === $key ? Content::clean( $v ) : trim( wp_strip_all_tags( $v ) );
			$suggested = ! empty( $field['held'] ) ? $clean( (string) ( $field['suggested'] ?? '' ) ) : '';

			$fields[ $key ] = [
				'value'       => $clean( $value ),
				'changed'     => ! empty( $field['changed'] ),
				'held'        => ! empty( $field['held'] ) && '' !== $suggested,
				'corrections' => $corrections,
				// A held field: the suggestion all the same, and in plain words what it changed that the checks would not pass.
				'suggested'   => $suggested,
				'differences' => array_slice( array_values( array_filter( array_map( static fn( $d ): string => mb_substr( trim( wp_strip_all_tags( (string) $d ) ), 0, 300 ), (array) ( $field['differences'] ?? [] ) ) ) ), 0, 8 ),
			];
		}

		$notes = array_values( array_filter( array_map( static fn( $n ): string => trim( wp_strip_all_tags( (string) $n ) ), (array) ( $answer['notes'] ?? [] ) ) ) );

		return [ 'fields' => $fields, 'notes' => array_slice( $notes, 0, 10 ) ];
	}

	/** Whether this person has tidies left this hour; counts this one. */
	public static function within_limit( int $user_id ): bool {
		$key   = 'dgl_tidy_' . $user_id;
		$count = (int) get_transient( $key );

		if ( $count >= self::PER_HOUR ) {
			return false;
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		return true;
	}

	/**
	 * @param array{title: string, summary: string, body: string} $payload
	 * @return array<string, mixed>|WP_Error
	 */
	public static function ask( array $payload ) {
		$response = wp_remote_post(
			self::url(),
			[
				// Up to two tries at the model when the first one is held back.
				'timeout' => 90,
				'headers' => [
					'Authorization' => 'Bearer ' . (string) get_option( self::OPTION_TOKEN, '' ),
					'Content-Type'  => 'application/json',
					'User-Agent'    => 'DoingGoodLeeds/' . \DGL\VERSION . '; ' . home_url( '/' ),
				],
				'body'    => (string) wp_json_encode( $payload ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'dgl_tidy_down', __( 'The tidy service did not answer. Try again in a minute.', 'dgl-platform' ) );
		}

		$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $answer ) ) {
			return new WP_Error( 'dgl_tidy_bad', __( 'The tidy came back unreadable. Try again.', 'dgl-platform' ) );
		}

		if ( empty( $answer['ok'] ) ) {
			return new WP_Error( 'dgl_tidy_refused', (string) ( $answer['error'] ?? __( 'The text could not be tidied.', 'dgl-platform' ) ) );
		}

		return $answer;
	}

	public static function handle(): void {
		if ( ! check_ajax_referer( Wizard::NONCE, '_wpnonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'The page has expired. Reload it and try again.', 'dgl-platform' ) ], 403 );
		}

		if ( ! self::available() ) {
			wp_send_json_error( [ 'message' => __( 'Tidying is switched off.', 'dgl-platform' ) ], 503 );
		}

		$user_id = get_current_user_id();
		$post_id = isset( $_POST['post'] ) ? (int) $_POST['post'] : 0;

		// The same check as a picture: only somebody who may edit this item, and never the live copy.
		$allowed = UploadEndpoint::may_edit( $user_id, $post_id );

		if ( is_wp_error( $allowed ) ) {
			wp_send_json_error( [ 'message' => $allowed->get_error_message() ], (int) ( $allowed->get_error_data()['status'] ?? 400 ) );
		}

		if ( ! self::within_limit( $user_id ) ) {
			wp_send_json_error( [ 'message' => __( 'That is a lot of tidying for one hour. Try again later.', 'dgl-platform' ) ], 429 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sent on as text, cleaned on the way back.
		$payload = self::payload( (array) wp_unslash( $_POST ) );

		if ( '' === $payload['title'] && '' === $payload['summary'] && '' === wp_strip_all_tags( $payload['body'] ) ) {
			wp_send_json_error( [ 'message' => __( 'Write something first, then tidy it.', 'dgl-platform' ) ], 400 );
		}

		$answer = self::ask( $payload );

		if ( is_wp_error( $answer ) ) {
			wp_send_json_error( [ 'message' => $answer->get_error_message() ], 502 );
		}

		$suggestions = self::suggestions( $answer );

		if ( null === $suggestions ) {
			wp_send_json_error( [ 'message' => __( 'The tidy came back unreadable. Try again.', 'dgl-platform' ) ], 502 );
		}

		\DGL\Audit\Log::record( 'ai_tidy', 'item', $post_id, (int) \DGL\Org\Org::for_item( $post_id ), '', [], $user_id );

		wp_send_json_success( $suggestions );
	}
}
