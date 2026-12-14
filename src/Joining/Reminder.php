<?php
/**
 * One reminder for a sign-up that was started and not finished.
 *
 * @package DGL
 */

declare( strict_types=1 );

namespace DGL\Joining;

use DateTimeImmutable;
use DGL\Audit\Log;
use DGL\Email\JoinCopy;
use DGL\Email\Mailer;

defined( 'ABSPATH' ) || exit;

/**
 * About a third of the people who open their link stop on the second page
 * and never come back, and some never open the link at all because it went
 * to a junk folder. A day later each gets one email: a fresh link, and an
 * invitation to reply if something got in the way, so a person on the DGL
 * team can help them finish.
 *
 * One reminder only: the new sign-up it starts is marked reminded, so it is
 * never followed by another. Nobody who already has an account gets one.
 * The earlier link keeps working until the reminder has actually been sent,
 * so a failed send never leaves somebody holding a dead link.
 *
 * Sign-ups from before the reminder existed are left alone (the "since"
 * option, set when the schema that added it ran): writing to them is a
 * decision for the DGL team, not something a deploy should do.
 *
 * Runs on the hourly sweep, and sends only in the daytime.
 */
final class Reminder {

	/** How long after starting a sign-up the reminder is due. */
	public const AFTER_HOURS = 24;

	/** How far back the sweep looks, so a missed night still catches up. */
	public const WINDOW_HOURS = 72;

	/** The most sent in one run. */
	public const BATCH = 50;

	/** Sent only from this hour to before the next, Leeds time. */
	public const FIRST_HOUR = 8;
	public const LAST_HOUR  = 20;

	/** Sign-ups started before this (UTC, Y-m-d H:i:s) are never reminded. */
	public const OPTION_SINCE = 'dgl_join_reminders_since';

	/**
	 * Set the starting line once. Later runs keep the first value.
	 */
	public static function start_from_now(): void {
		if ( '' === (string) get_option( self::OPTION_SINCE, '' ) ) {
			update_option( self::OPTION_SINCE, Store::now(), false );
		}
	}

	/**
	 * Whether a time, in the site's zone, is within sending hours.
	 */
	public static function in_sending_hours( DateTimeImmutable $local ): bool {
		$hour = (int) $local->format( 'G' );

		return $hour >= self::FIRST_HOUR && $hour < self::LAST_HOUR;
	}

	/**
	 * The started-between window for a run at $now (UTC timestamp), never
	 * reaching back before $since.
	 *
	 * @return array{0:string, 1:string} From and to, UTC, Y-m-d H:i:s.
	 */
	public static function window( int $now, string $since ): array {
		$from = gmdate( 'Y-m-d H:i:s', $now - self::WINDOW_HOURS * 3600 );
		$to   = gmdate( 'Y-m-d H:i:s', $now - self::AFTER_HOURS * 3600 );

		return [ max( $from, $since ), $to ];
	}

	/**
	 * Send the reminders that are due.
	 *
	 * @return int How many were sent.
	 */
	public static function send_due( ?int $now = null ): int {
		$now   = $now ?? time();
		$since = (string) get_option( self::OPTION_SINCE, '' );

		// Mail switched off: nothing could go, so do not touch the sign-ups.
		if ( '' === $since || ! \DGL\Email\Routing::is_enabled() || ! Store::exists() ) {
			return 0;
		}

		$local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );

		if ( ! self::in_sending_hours( $local ) ) {
			return 0;
		}

		[ $from, $to ] = self::window( $now, $since );

		if ( $from > $to ) {
			return 0;
		}

		$sent = 0;

		foreach ( Store::due_for_reminder( $from, $to, self::BATCH ) as $signup ) {
			$sent += self::remind( $signup, $now ) ? 1 : 0;
		}

		return $sent;
	}

	/**
	 * When a sign-up was started, as the email says it: "Yesterday" for the
	 * next-day reminder, the day and date for anything older.
	 */
	public static function when( string $created_at_utc, int $now ): string {
		$zone    = wp_timezone();
		$started = ( new DateTimeImmutable( $created_at_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone );
		$today   = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );

		if ( $started->format( 'Y-m-d' ) === $today->modify( '-1 day' )->format( 'Y-m-d' ) ) {
			return 'Yesterday';
		}

		return 'On ' . $started->format( 'l j F' );
	}

	/**
	 * The unfinished sign-ups from the last $days that have had no reminder,
	 * ignoring the start date the hourly run keeps to. For a one-off catch-up
	 * the DGL team have agreed to, run by hand.
	 *
	 * @return Signup[]
	 */
	public static function catch_up_list( int $days, ?int $now = null ): array {
		$now  = $now ?? time();
		$from = gmdate( 'Y-m-d H:i:s', $now - max( 1, $days ) * 86400 );
		$to   = gmdate( 'Y-m-d H:i:s', $now - self::AFTER_HOURS * 3600 );

		return Store::due_for_reminder( $from, $to, 1000 );
	}

	/**
	 * Remind one sign-up.
	 *
	 * @return bool Whether an email went.
	 */
	public static function remind( Signup $signup, ?int $now = null ): bool {
		$now = $now ?? time();

		// Finished another way, or never needed to: no email, and never again.
		if ( get_user_by( 'email', $signup->email ) instanceof \WP_User ) {
			Store::mark_reminded( $signup->id );

			return false;
		}

		$expires = gmdate( 'Y-m-d H:i:s', $now + Rules::LINK_HOURS * 3600 );
		$started = Store::start_reminder( $signup->email, $signup->domain, $expires );
		$opened  = Signup::VERIFIED === $signup->state;

		$message = JoinCopy::reminder( Joining::link( $started['token'] ), $opened, self::when( $signup->created_at, $now ) );

		if ( ! Mailer::send( $message->for_recipients( [ $signup->email ] ) ) ) {
			// Try again next hour with the earlier link still working.
			Store::delete( $started['id'] );

			return false;
		}

		Store::mark_reminded( $signup->id );
		Store::supersede( $signup->email, $started['id'] );

		Log::record( 'join_reminded', 'signup', $started['id'], 0, $signup->email, [ 'previous' => $signup->id, 'had_opened_link' => $opened ], 0 );

		return true;
	}
}
