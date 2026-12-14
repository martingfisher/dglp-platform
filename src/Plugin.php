<?php
/**
 * Bootstrap.
 *
 * @package DGL
 */

declare( strict_types=1 );

namespace DGL;

use DGL\Access\Access;
use DGL\Admin\Admin;
use DGL\Admin\Guard;
use DGL\Dashboard\AdminLockout;
use DGL\Dashboard\SignIn;
use DGL\Dashboard\Router;
use DGL\Email\Command as MailCommand;
use DGL\Email\Mailer;
use DGL\Invites\Invites;
use DGL\Org\ImportCommand;
use DGL\Privacy\Command as PrivacyCommand;
use DGL\Privacy\Privacy;
use DGL\Tools\ProbeCommand;
use DGL\Invites\Command as InviteCommand;
use DGL\Email\Digest\Frequency;
use DGL\Email\Digest\Runner as DigestRunner;
use DGL\Email\Digest\Command as DigestCommand;
use DGL\Index\Sync;
use DGL\Frontend\Frontend;
use DGL\Index\Command as IndexCommand;
use DGL\Workflow\Revisions;
use DGL\Workflow\Transition;
use DGL\Schema\FieldRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress.
 *
 * Registration order matters: post types, then statuses, then taxonomies, so
 * that statuses and terms attach to types that already exist.
 */
final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		add_action( 'init', [ self::class, 'register_content' ], 5 );
		add_action( 'init', [ FieldRegistry::class, 'register_meta' ], 6 );
		add_action( 'init', [ self::class, 'load_textdomain' ] );
		add_action( 'admin_init', [ Install::class, 'maybe_migrate' ] );
		// And on the front end: joining creates rows before anybody has opened
		// wp-admin on a fresh install. The check is one option read.
		add_action( 'init', [ Install::class, 'maybe_migrate' ], 3 );
		// The topic list, once per version of it, after the taxonomy exists (priority 5).
		add_action( 'init', [ \DGL\Topics\Topics::class, 'maybe_sync' ], 7 );

		/*
		 * On `init`, not `admin_init`. Cron fires on the front end, and a site
		 * whose administrator has not opened wp-admin since the upgrade would
		 * otherwise never schedule anything.
		 */
		add_action( 'init', [ Install::class, 'maybe_schedule' ], 20 );

		/*
		 * After the post types and rewrite rules are registered, so the flush
		 * rebuilds from the complete set. Priority 99 on `init`, not
		 * `admin_init`: the routes this repairs are on the front end.
		 */
		add_action( 'init', [ Install::class, 'maybe_flush_rewrites' ], 99 );

		Access::init();
		Sync::init();
		Router::init();
		AdminLockout::init();
		SignIn::init();
		\DGL\Dashboard\LoginBrand::init();
		Admin::init();
		\DGL\Dashboard\UploadEndpoint::init();
		\DGL\Tidy\Tidy::init();
		\DGL\Joining\MatchEndpoint::init();
		Frontend::init();
		\DGL\Frontend\Crawl::init();
		\DGL\Frontend\Finder::init();
		\DGL\News\LegacyRedirect::init();
		\DGL\Frontend\PageRedirects::init();

		/*
		 * Not inside Admin::init(). A status can be changed from WP-CLI, from a
		 * REST call or from another plugin's code, none of which are wp-admin, and
		 * an audit trail that only watches one surface is an audit trail with
		 * holes in it.
		 */
		Guard::init();
		Revisions::init();
		Mailer::init();
		\DGL\Email\Settings::init();
		\DGL\Spaces\Cascade::init();
		\DGL\Spaces\Enquiry::init();
		\DGL\Spaces\Geocode::init();
		\DGL\Spaces\Visibility::init();
		Invites::init();
		Privacy::init();
		\DGL\Jobs\ValJobs::init();
		\DGL\Training\ValTraining::init();
		\DGL\Padlet\Board::init();
		\DGL\Padlet\Settings::init();
		\DGL\Funding\Import::init();
		\DGL\Funding\Visibility::init();
		\DGL\Funding\Settings::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			MailCommand::register();
			DigestCommand::register();
			IndexCommand::register();
			\DGL\Events\Command::register();
			InviteCommand::register();
			PrivacyCommand::register();
			ImportCommand::register();
			\DGL\Topics\Command::register();
			ProbeCommand::register();
			\DGL\Tools\ContentCommand::register();
			\DGL\Reports\Command::register();
			\DGL\Joining\Command::register();
			\DGL\Schema\LinksCommand::register();
			\DGL\Tools\LinksCommand::register();
			\DGL\Tools\MediaCommand::register();
			\DGL\News\Command::register();
			\DGL\Demo\Command::register();
			\DGL\Spaces\Command::register();
			\DGL\Jobs\Command::register();
			\DGL\Training\Command::register();
			\DGL\Padlet\Command::register();
			\DGL\Funding\Command::register();
		}

		\DGL\Admin\Health::watch();

		// Next dates roll forward first, so a series that has run out is expired by the sweep in the same run.
		// Zero accepted arguments: a bare do_action() passes '' otherwise, which a typed $limit refuses.
		add_action( self::EXPIRY_HOOK, [ \DGL\Events\Series::class, 'roll_forward' ], 5, 0 );
		add_action( self::EXPIRY_HOOK, [ \DGL\Events\Reminder::class, 'send_due' ], 7, 0 );
		add_action( self::EXPIRY_HOOK, [ \DGL\Joining\Reminder::class, 'send_due' ], 7, 0 );
		add_action( self::EXPIRY_HOOK, [ \DGL\Workflow\Pins::class, 'lapse' ], 8, 0 );
		add_action( self::EXPIRY_HOOK, [ Transition::class, 'run_expiry_sweep' ], 10, 0 );
		add_action( self::EXPIRY_HOOK, static fn() => \DGL\Dashboard\Wizard::purge_empty_drafts() );
		add_action( self::DIGEST_HOOK, [ self::class, 'run_digests' ] );
		// An account deleted in wp-admin takes its digest row with it. The privacy eraser already does the same for an erasure request.
		add_action( 'deleted_user', [ \DGL\Email\Digest\Store::class, 'forget' ], 10, 1 );
		add_filter( 'cron_schedules', [ Install::class, 'schedules' ] ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- five minutes, under real server cron.
	}

	/**
	 * Register post types, statuses and taxonomies.
	 */
	public static function register_content(): void {
		PostTypes::register();
		Statuses::register();
		Taxonomies::register();
	}

	/**
	 * Cron hook name for the expiry sweep.
	 */
	public const EXPIRY_HOOK = 'dgl_run_expiry_sweep';

	/**
	 * Cron hook name for the digest sweep.
	 */
	public const DIGEST_HOOK = 'dgl_send_digests';

	public static function load_textdomain(): void {
		load_plugin_textdomain( 'dgl-platform', false, dirname( plugin_basename( PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Send whatever digests are owed, across all three cadences.
	 *
	 * One hook rather than three schedules. Each cadence decides for itself
	 * whether anybody is owed anything, so a run where nothing is due costs one
	 * indexed read per cadence.
	 */
	public static function run_digests(): void {
		DigestRunner::run_all();
	}
}
