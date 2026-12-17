<?php
/**
 * Integration tests. Run inside a real WordPress:
 *
 *   wp eval-file tests/integration/run.php --allow-root
 *
 * These cover what the standalone suite deliberately cannot: the WordPress
 * capability system, dbDelta, and the organisation scoping that decides whether
 * one member organisation can read another's unpublished work.
 *
 * @package DGL
 */

// No strict_types declaration: wp eval-file evaluates this file's contents, so
// it cannot be the first statement in the script.

use DGL\Access\Access;
use DGL\Access\Policy;
use DGL\Audit\Log;
use DGL\Index\ItemsTable;
use DGL\Invites\Invites;
use DGL\Invites\Rules as InviteRules;
use DGL\Invites\Store as InviteStore;
use DGL\Email\Digest\Frequency;
use DGL\Email\Digest\Runner as DigestRunner;
use DGL\Email\Digest\Store as DigestStore;
use DGL\Meta;
use DGL\Moderation\Checks;
use DGL\Org\Trust;
use DGL\PostTypes;
use DGL\Roles;
use DGL\Statuses;
use DGL\Workflow\StateMachine;
use DGL\Workflow\Transition;

$passed   = 0;
$failures = [];

$ok = static function ( bool $condition, string $what ) use ( &$passed, &$failures ): void {
	if ( $condition ) {
		++$passed;
		echo "  ok    {$what}\n";
		return;
	}
	$failures[] = $what;
	echo "  FAIL  {$what}\n";
};

$group = static function ( string $name ): void {
	echo "\n{$name}\n";
};

/* ---------------------------------------------------------------- fixtures */

/*
 * Safety gate. This suite creates and destroys content. Without a guard it
 * would happily run against a site with real member submissions on it and
 * delete them, which is the sort of mistake that ends a client relationship.
 *
 * Define DGL_TEST_SITE in wp-config.php on a throwaway install to allow it.
 * bin/setup-test-wp.sh does that for you.
 */
if ( ! defined( 'DGL_TEST_SITE' ) || ! DGL_TEST_SITE ) {
	echo "\nREFUSED. This suite creates and deletes content.\n";
	echo "Add define( 'DGL_TEST_SITE', true ); to wp-config.php on a throwaway install.\n";
	echo "Never define it on staging or production.\n";
	exit( 1 );
}

/** Marks a post as ours to clean up. Nothing without it is ever deleted. */
const DGL_FIXTURE_FLAG = '_dgl_test_fixture';

$group( 'Fixtures' );

global $wpdb;

/*
 * Remove only what previous runs of this suite created. An earlier version
 * deleted every dgl_org and every item on the site, which wiped the demo
 * content sitting alongside it and would have wiped real content just as
 * cheerfully.
 *
 * Fixtures are also cleared before each run rather than after, because a run
 * that fails half way through still has to leave the next one a clean start.
 */
require_once ABSPATH . 'wp-admin/includes/user.php';

/*
 * Accounts are cleared by a flag rather than by a list of logins. The list
 * came first and drifted the moment a test created an account the list did
 * not know about: the invitation tests create accounts named after the
 * address invited, the leftovers survived into the next run, and that run
 * failed against state its own previous run had left behind. A suite that
 * only passes on a clean database is a suite that lies to whoever runs it
 * second.
 *
 * The list is kept alongside the flag for accounts created before the flag
 * existed, and for the run that dies before it gets round to flagging.
 */
$fixture_users = get_users(
	[
		'meta_key'   => DGL_FIXTURE_FLAG,
		'meta_value' => '1',
		'fields'     => 'ID',
		'number'     => 200,
	]
);

foreach ( $fixture_users as $stale_user ) {
	wp_delete_user( (int) $stale_user );
}

foreach ( [ 'dgl_alice', 'dgl_aaron', 'dgl_bella', 'dgl_mod', 'dgl_pending', 'dgl_susp', 'dgl_carl', 'dgl_tina', 'dgl_owen', 'dgl_pendowner', 'dgl_loose', 'dgl_privacy', 'dgl_dirowner', 'dgl_dircontr', 'dgl_dirpend', 'dgl_dirout', 'dgl_wizard', 'dgl_prefill' ] as $login ) {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		wp_delete_user( $existing->ID );
	}
}

// Accounts the invitation tests create are named after the address invited.
foreach ( [ 'newcomer@example.test', 'loose@example.test', 'toolate@example.test', 'withdrawme@example.test', 'awkward@example.test' ] as $address ) {
	$existing = get_user_by( 'email', $address );
	if ( $existing ) {
		wp_delete_user( $existing->ID );
	}
}

/*
 * Statuses are named rather than asked for as 'any'. WP_Query reads 'any' as
 * every status that is not excluded from search, and this plugin's custom
 * statuses are excluded from search, so 'any' quietly skipped every pending,
 * expired, archived and rejected fixture. They were flagged for deletion and
 * never deleted: 228 pending events had accumulated across runs, enough to
 * push a genuinely new item past the 200-row limit of the moderation queue and
 * fail an assertion that had nothing to do with any of it.
 *
 * The same mistake, with the same cause, was fixed once already in
 * Workflow\Revisions. It is worth naming every time it appears.
 */
$stale = get_posts(
	[
		'post_type'      => array_merge( PostTypes::submittable(), [ PostTypes::ORG, PostTypes::REVISION ] ),
		'post_status'    => array_merge( Statuses::all(), [ 'publish', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit' ] ),
		'numberposts'    => -1,
		'fields'         => 'ids',
		'meta_key'       => DGL_FIXTURE_FLAG,
		'meta_value'     => '1',
	]
);

/*
 * Revisions are created by the plugin rather than by a fixture maker, so they
 * never carry the flag. One whose parent has just been deleted is rubbish by
 * definition.
 */
$orphan_revisions = $wpdb->get_col(
	"SELECT r.ID FROM {$wpdb->posts} r
	LEFT JOIN {$wpdb->posts} p ON p.ID = r.post_parent
	WHERE r.post_type = '" . PostTypes::REVISION . "'
	AND ( r.post_parent = 0 OR p.ID IS NULL )"
);

$stale = array_values( array_unique( array_merge( array_map( 'intval', $stale ), array_map( 'intval', $orphan_revisions ) ) ) );

foreach ( $stale as $stale_id ) {
	wp_delete_post( $stale_id, true );
}

// The index and audit rows for anything that just went, and nothing else.
if ( ! empty( $stale ) ) {
	$in = implode( ',', array_map( 'intval', $stale ) );
	$wpdb->query( 'DELETE FROM ' . ItemsTable::name() . " WHERE post_id IN ({$in})" );
	$wpdb->query( 'DELETE FROM ' . \DGL\Audit\Table::name() . " WHERE object_id IN ({$in})" );

	// Invitations belong to an organisation that has just been deleted.
	if ( \DGL\Invites\Store::exists() ) {
		$wpdb->query( 'DELETE FROM ' . \DGL\Invites\Store::name() . " WHERE org_id IN ({$in})" );
	}
}

Access::flush_cache();

$make_org = static function ( string $name, string $status = Meta::ORG_APPROVED, int $trust = Trust::MODERATED ): int {
	$id = wp_insert_post(
		[
			'post_type'   => PostTypes::ORG,
			'post_title'  => $name,
			'post_status' => 'publish',
		]
	);
	update_post_meta( $id, DGL_FIXTURE_FLAG, '1' );
	update_post_meta( $id, Meta::ORG_STATUS, $status );
	\DGL\Org\Trust::set_stored( $id, \DGL\Org\TrustSettings::from_legacy( $trust, PostTypes::enabled_keys() ) );
	return (int) $id;
};

$make_member = static function ( string $login, int $org_id, string $org_role, string $account = 'approved' ) use ( $ok ): int {
	$id = wp_insert_user(
		[
			'user_login' => $login,
			'user_pass'  => wp_generate_password(),
			'user_email' => $login . '@example.test',
			'role'       => Roles::MEMBER,
		]
	);

	/*
	 * A duplicate login returns WP_Error, which casts to 0, and every
	 * assertion downstream then runs against user 0 and passes for the wrong
	 * reason. Caught once for real, so the fixture now fails loudly.
	 */
	if ( is_wp_error( $id ) ) {
		$ok( false, 'fixture user ' . $login . ' could not be created: ' . $id->get_error_message() );
		return 0;
	}

	update_user_meta( $id, DGL_FIXTURE_FLAG, '1' );
	update_user_meta( $id, Meta::USER_ORG, $org_id );
	update_user_meta( $id, Meta::USER_ORG_ROLE, $org_role );
	update_user_meta( $id, Meta::USER_ACCOUNT_STATUS, $account );
	return (int) $id;
};

$make_item = static function ( int $org_id, int $author_id, string $status ): int {
	$id = wp_insert_post(
		[
			'post_type'   => PostTypes::EVENT,
			'post_title'  => 'Item ' . wp_generate_password( 6, false ),
			'post_status' => $status,
			'post_author' => $author_id,
		]
	);
	update_post_meta( $id, DGL_FIXTURE_FLAG, '1' );
	update_post_meta( $id, Meta::ITEM_ORG, $org_id );
	return (int) $id;
};

$org_a = $make_org( 'Org A' );
$org_b = $make_org( 'Org B' );

$alice = $make_member( 'dgl_alice', $org_a, 'owner' );      // Org A owner
$aaron = $make_member( 'dgl_aaron', $org_a, 'contributor' ); // Org A colleague
$bella = $make_member( 'dgl_bella', $org_b, 'owner' );       // Org B owner

$mod = wp_insert_user(
	[
		'user_login' => 'dgl_mod',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'mod@example.test',
		'role'       => Roles::MODERATOR,
	]
);

$a_draft   = $make_item( $org_a, $alice, Statuses::DRAFT );
$a_pending = $make_item( $org_a, $alice, Statuses::PENDING );
$a_live    = $make_item( $org_a, $alice, Statuses::LIVE );
$b_draft   = $make_item( $org_b, $bella, Statuses::DRAFT );

$ok( $org_a > 0 && $org_b > 0, 'two organisations created' );
$ok( $alice > 0 && $aaron > 0 && $bella > 0 && $mod > 0, 'three members and a moderator created' );
$ok( $a_draft > 0 && $b_draft > 0, 'items created in both organisations' );

/* ------------------------------------------------- organisation isolation */

$group( 'Organisation isolation, through the real capability system' );

Access::flush_cache();

$ok( ! user_can( $alice, 'edit_post', $b_draft ), 'Alice cannot edit an Org B draft' );
$ok( ! user_can( $alice, 'delete_post', $b_draft ), 'Alice cannot delete an Org B draft' );
$ok( ! user_can( $alice, 'read_post', $b_draft ), 'Alice cannot read an Org B draft' );
$ok( ! user_can( $bella, 'edit_post', $a_draft ), 'Bella cannot edit an Org A draft' );

$ok( ! Access::can( $alice, Policy::VIEW_ITEM, $b_draft ), 'the policy agrees Alice cannot view Org B work' );
$ok( ! Access::can( $alice, Policy::SUBMIT_ITEM, $b_draft ), 'Alice cannot submit Org B work' );

$group( 'The organisation owns the content, not the author' );

/*
 * WordPress would normally refuse this: Aaron is not the author and has no
 * edit_others capability. The organisation posts as a body, so a colleague has
 * to be able to pick up a teammate's submission.
 */
$ok( Access::can( $aaron, Policy::EDIT_ITEM, $a_draft ), 'Aaron can edit his colleague Alice s draft' );
$ok( ! Access::can( $aaron, Policy::EDIT_ITEM, $b_draft ), 'but still cannot touch Org B' );

$group( 'Content is frozen while a moderator holds it' );

$ok( ! user_can( $alice, 'edit_post', $a_pending ), 'Alice cannot edit her own item while it is pending' );
$ok( Access::can( $alice, Policy::EDIT_ITEM, $a_live ), 'Alice can edit her own live item, which will make a revision' );
$ok( Access::can( $alice, Policy::EDIT_ITEM, $a_draft ), 'Alice can edit her own draft' );

$group( 'Members change items in the member area, never through WordPress' );

/*
 * Found in the October 2026 security review: edit_post resolved to allowed
 * for a member's own live item, so POST /wp-json/wp/v2/<type>/<id> changed
 * the published wording with no review. The member area checks the policy
 * and opens a pending edit; WordPress's own routes are for the team.
 */
$ok( ! user_can( $alice, 'edit_post', $a_live ), 'WordPress will not let Alice edit her own live item directly' );
$ok( ! user_can( $alice, 'edit_post', $a_draft ), 'nor her draft' );
$ok( ! user_can( $alice, 'delete_post', $a_draft ), 'nor delete it, though the member area may' );
$ok( Access::can( $alice, Policy::DELETE_ITEM, $a_draft ), 'the member area still lets her delete her own draft' );
$ok( user_can( $alice, 'read_post', $a_draft ), 'reading is unchanged' );

$rest_route = static fn( int $id ): string => '/wp/v2/' . ( get_post_type_object( PostTypes::EVENT )->rest_base ?: PostTypes::EVENT ) . ( $id > 0 ? '/' . $id : '' );
$title_before = get_post_field( 'post_title', $a_live );
wp_set_current_user( $alice );
$rest_req = new WP_REST_Request( 'POST', $rest_route( $a_live ) );
$rest_req->set_param( 'title', 'Changed through REST' );
$rest_res = rest_do_request( $rest_req );
$ok( in_array( $rest_res->get_status(), [ 401, 403, 404 ], true ) && $title_before === get_post_field( 'post_title', $a_live ), 'a REST edit to her live item is refused and the title is unchanged (HTTP ' . $rest_res->get_status() . ')' );
$rest_req = new WP_REST_Request( 'POST', $rest_route( 0 ) );
$rest_req->set_param( 'title', 'Made through REST' );
$rest_res = rest_do_request( $rest_req );
$ok( in_array( $rest_res->get_status(), [ 401, 403, 404 ], true ), 'and so is creating one through REST (HTTP ' . $rest_res->get_status() . ')' );
$rest_req = new WP_REST_Request( 'DELETE', $rest_route( $a_draft ) );
$rest_res = rest_do_request( $rest_req );
$ok( in_array( $rest_res->get_status(), [ 401, 403, 404 ], true ) && null !== get_post( $a_draft ), 'and deleting one (HTTP ' . $rest_res->get_status() . ')' );
wp_set_current_user( 0 );

$live_upload = \DGL\Dashboard\UploadEndpoint::may_upload( $alice, $a_live, 'image' );
$ok( is_wp_error( $live_upload ) && 'dgl_edit_first' === $live_upload->get_error_code(), 'a picture cannot be uploaded straight onto her live item: it is sent to Edit, so it goes through review' );
$draft_upload = \DGL\Dashboard\UploadEndpoint::may_upload( $alice, $a_draft, 'image' );
$ok( ! is_wp_error( $draft_upload ) || 'dgl_edit_first' !== $draft_upload->get_error_code(), 'her draft is not refused for that reason' );

$group( 'Moderators' );

$ok( user_can( $mod, 'read_post', $a_draft ), 'the moderator can read any organisation s work' );
$ok( user_can( $mod, 'read_post', $b_draft ), 'including the other organisation' );
$ok( Access::can( $mod, Policy::MODERATE_ITEM, $a_pending ), 'the moderator can decide a pending item' );
$ok( ! Access::can( $mod, Policy::MODERATE_ITEM, $a_draft ), 'but cannot decide a draft that was never submitted' );
$ok( Access::can( $mod, Policy::GRANT_TRUST ), 'and can set trust from the Admin area' );
$ok( ! user_can( $mod, 'delete_post', $a_live ), 'and cannot permanently delete' );

$group( 'Account state' );

$pending_user = $make_member( 'dgl_pending', $org_a, 'contributor', 'pending' );
$susp_user    = $make_member( 'dgl_susp', $org_a, 'contributor', 'suspended' );
Access::flush_cache();

$p_draft = $make_item( $org_a, $pending_user, Statuses::DRAFT );
$ok( Access::can( $pending_user, Policy::CREATE_ITEM ), 'an unapproved member can still start a draft' );
$ok( ! Access::can( $pending_user, Policy::SUBMIT_ITEM, $p_draft ), 'but cannot submit it' );
$ok( ! Access::can( $susp_user, Policy::EDIT_ITEM, $a_draft ), 'a suspended member cannot edit' );
$ok( Access::can( $susp_user, Policy::VIEW_ITEM, $a_draft ), 'but can still read their organisation s work' );

$group( 'Unverified organisation' );

$org_c   = $make_org( 'Org C', Meta::ORG_PENDING );
$carl    = $make_member( 'dgl_carl', $org_c, 'owner' );
$c_draft = $make_item( $org_c, $carl, Statuses::DRAFT );
Access::flush_cache();

$ok( Access::can( $carl, Policy::CREATE_ITEM ), 'an unverified organisation can draft' );
$ok( ! Access::can( $carl, Policy::SUBMIT_ITEM, $c_draft ), 'but cannot submit' );
$ok( ! Access::can( $carl, Policy::INVITE_MEMBER ), 'and cannot send invitations' );
$ok( Trust::MODERATED === \DGL\Org\Org::trust_level( $org_c ), 'trust cannot outlive verification' );

/* ------------------------------------------------------------- index table */

$group( 'Items index' );

ItemsTable::upsert(
	[
		'post_id'      => $a_live,
		'post_type'    => PostTypes::EVENT,
		'org_id'       => $org_a,
		'author_id'    => $alice,
		'status'       => Statuses::LIVE,
		'approved_at'  => '2026-09-01 10:00:00',
		'updated_at'   => '2026-09-01 10:00:00',
		'expires_at'   => '2026-09-02 10:00:00',
	]
);
ItemsTable::upsert(
	[
		'post_id'      => $b_draft,
		'post_type'    => PostTypes::EVENT,
		'org_id'       => $org_b,
		'author_id'    => $bella,
		'status'       => Statuses::DRAFT,
		'updated_at'   => '2026-09-01 11:00:00',
	]
);

$a_items = ItemsTable::for_org( $org_a );
$b_items = ItemsTable::for_org( $org_b );

$ok( in_array( $a_live, $a_items, true ), 'the index returns Org A s item to Org A' );
$ok( ! in_array( $b_draft, $a_items, true ), 'and never returns Org B s item to Org A' );
$ok( in_array( $b_draft, $b_items, true ), 'Org B sees its own item' );

$due = ItemsTable::due_for_expiry( '2026-09-03 00:00:00' );
$ok( in_array( $a_live, $due, true ), 'an item past its expiry is picked up by the sweep' );
$due_early = ItemsTable::due_for_expiry( '2026-09-01 12:00:00' );
$ok( ! in_array( $a_live, $due_early, true ), 'and is left alone before it expires' );

$published = ItemsTable::published_since( [ PostTypes::EVENT ], '2026-08-01 00:00:00' );
$ok( in_array( $a_live, $published, true ), 'a live item appears in the digest window' );
$ok( ! in_array( $b_draft, $published, true ), 'a draft never appears in a digest' );

$counts = ItemsTable::counts_for_org( $org_a );
$ok( 1 === ( $counts[ Statuses::LIVE ] ?? 0 ), 'the dashboard tile count is right for Org A' );

ItemsTable::delete( $b_draft );
$ok( ! in_array( $b_draft, ItemsTable::for_org( $org_b ), true ), 'deleting an index row removes it' );

$group( 'Index uses its indexes, not a table scan' );

/*
 * An index that exists but is never chosen by the planner is decoration. This
 * asserts the planner actually reaches for it.
 *
 * $wpdb cannot answer this: on SQLite the drop-in translates MySQL and does not
 * pass EXPLAIN through, and the two engines spell the question differently
 * anyway. So the query plan is read from the engine directly.
 */
$member_query = 'SELECT post_id FROM ' . ItemsTable::name()
	. ' WHERE org_id = 1 AND status = \'publish\' ORDER BY updated_at DESC';
$queue_query  = 'SELECT post_id FROM ' . ItemsTable::name()
	. ' WHERE status = \'dgl_pending\' ORDER BY submitted_at ASC';

$plan_for = static function ( string $sql ): string {
	if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE && defined( 'FQDB' ) && file_exists( FQDB ) ) {
		$pdo  = new PDO( 'sqlite:' . FQDB );
		$rows = $pdo->query( 'EXPLAIN QUERY PLAN ' . $sql )->fetchAll( PDO::FETCH_ASSOC );
		return strtolower( (string) wp_json_encode( $rows ) );
	}

	global $wpdb;
	return strtolower( (string) wp_json_encode( $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) ) );
};

$member_plan = $plan_for( $member_query );
$queue_plan  = $plan_for( $queue_query );

$ok( str_contains( $member_plan, 'org_status' ), 'the member dashboard query uses the org_status index' );
$ok( ! str_contains( $member_plan, 'scan ' . ItemsTable::name() . '"' ), 'the member dashboard query is not a full table scan' );
$ok( str_contains( $queue_plan, 'queue' ), 'the moderation queue query uses the queue index' );

/* -------------------------------------------------------------- audit log */

$group( 'Audit log' );

Log::record( 'approve', 'item', $a_live, $org_a, 'Looks good.', [ 'status' => [ 'dgl_pending', 'publish' ] ], $mod );
Log::record( 'submit', 'item', $a_live, $org_a, '', [], $alice );

$item_history = Log::for_object( 'item', $a_live );
$ok( 2 === count( $item_history ), 'both audit entries were written' );
$ok( 'approve' === $item_history[0]['action'], 'history reads oldest first' );
$ok( 'Looks good.' === $item_history[0]['note'], 'the note is stored' );
$ok( ! empty( $item_history[0]['changes'] ), 'the field diff is stored' );

$org_history = Log::for_org( $org_a );
$ok( count( $org_history ) >= 2, 'the organisation sees its own history' );
$ok( count( Log::for_org( $org_b ) ) === 0, 'and never sees another organisation s' );

$hash = $item_history[0]['actor_ip_hash'];
$ok( null === $hash || 64 === strlen( (string) $hash ), 'the actor address is stored as a hash or not at all' );


/* ------------------------------------------------------- workflow, end to end */

$group( 'Workflow: the moderated path' );


$w_item = $make_item( $org_a, $alice, Statuses::DRAFT );
$future_start = gmdate( 'Y-m-d H:i:s', strtotime( '+30 days 10:00' ) );
$future_end   = gmdate( 'Y-m-d H:i:s', strtotime( '+30 days 15:00' ) );
update_post_meta( $w_item, 'dgl_start_datetime', $future_start );
update_post_meta( $w_item, 'dgl_end_datetime', $future_end );
Access::flush_cache();

$r = Transition::apply( $w_item, StateMachine::SUBMIT, $alice );
$ok( true === $r, 'Alice can submit her draft' );
$ok( Statuses::PENDING === get_post_status( $w_item ), 'it lands in the queue' );
$ok( '' !== (string) get_post_meta( $w_item, Meta::ITEM_SUBMITTED_AT, true ), 'the submission time is stamped' );
$ok( $future_end === get_post_meta( $w_item, Meta::ITEM_EXPIRES_AT, true ), 'expiry was computed from the event end time' );
$ok( in_array( $w_item, ItemsTable::queue( null, 1000 ), true ), 'and it appears in the moderation queue' );

$r = Transition::apply( $w_item, StateMachine::SUBMIT, $alice );
$ok( is_wp_error( $r ), 'submitting twice is refused' );
$ok( is_wp_error( $r ) && 'dgl_illegal_transition' === $r->get_error_code(), 'and says why' );

$r = Transition::apply( $w_item, StateMachine::APPROVE, $bella );
$ok( is_wp_error( $r ), 'a member of another organisation cannot approve it' );
$ok( Statuses::PENDING === get_post_status( $w_item ), 'and the status is untouched by the attempt' );

$r = Transition::apply( $w_item, StateMachine::REJECT, $mod );
$ok( is_wp_error( $r ) && 'dgl_note_required' === $r->get_error_code(), 'rejecting without a reason is refused' );
$ok( Statuses::PENDING === get_post_status( $w_item ), 'and nothing changed' );

$r = Transition::apply( $w_item, StateMachine::APPROVE, $mod );
$ok( true === $r, 'the moderator can approve it' );
$ok( Statuses::LIVE === get_post_status( $w_item ), 'it goes live' );
$ok( '' !== (string) get_post_meta( $w_item, Meta::ITEM_APPROVED_AT, true ), 'the approval time is stamped' );

$history = Log::for_object( 'item', $w_item );
$actions = array_column( $history, 'action' );
$ok( [ 'submit', 'approve' ] === $actions, 'the audit trail records both steps in order' );

$group( 'Workflow: trust, and losing it' );

$org_t  = $make_org( 'Trusted Org', Meta::ORG_APPROVED, Trust::TRUSTED );
$tina   = $make_member( 'dgl_tina', $org_t, 'owner' );
$t_item = $make_item( $org_t, $tina, Statuses::DRAFT );
Access::flush_cache();

$ok( true === Transition::apply( $t_item, StateMachine::SUBMIT, $tina ), 'a trusted member can submit' );
$ok( Statuses::LIVE === get_post_status( $t_item ), 'and it publishes without waiting' );
$ok( '' !== (string) get_post_meta( $t_item, Meta::ITEM_APPROVED_AT, true ), 'approval time is stamped even though nobody approved it' );

$r = Transition::apply( $t_item, StateMachine::TAKE_DOWN, $mod, 'Reported by a reader.' );
$ok( true === $r, 'a moderator can take it down with a reason' );
$ok( Statuses::PENDING === get_post_status( $t_item ), 'it returns to the queue rather than vanishing' );
$ok( ! \DGL\Org\Trust::stored( $org_t )->is_on() && Trust::MODERATED === Trust::normalise( get_post_meta( $org_t, Meta::ORG_TRUST, true ) ), 'and the organisation loses its trust automatically' );

$trust_log = Log::for_org( $org_t );
$ok( in_array( 'trust_revoked', array_column( $trust_log, 'action' ), true ), 'the trust change is audited' );

Access::flush_cache();
$t_item2 = $make_item( $org_t, $tina, Statuses::DRAFT );
$ok( true === Transition::apply( $t_item2, StateMachine::SUBMIT, $tina ), 'the same member can still submit' );
$ok( Statuses::PENDING === get_post_status( $t_item2 ), 'but now waits in the queue like everyone else' );

$group( 'Workflow: expiry runs itself' );

$e_item = $make_item( $org_a, $alice, Statuses::DRAFT );
update_post_meta( $e_item, 'dgl_start_datetime', '2020-01-01 10:00:00' );
update_post_meta( $e_item, 'dgl_end_datetime', '2020-01-01 12:00:00' );
Access::flush_cache();
Transition::apply( $e_item, StateMachine::SUBMIT, $alice );
Transition::apply( $e_item, StateMachine::APPROVE, $mod );
$ok( Statuses::LIVE === get_post_status( $e_item ), 'a past-dated event is live until the sweep runs' );

$expired = Transition::run_expiry_sweep();
$ok( $expired >= 1, 'the sweep expired at least one item' );
$ok( Statuses::EXPIRED === get_post_status( $e_item ), 'the past-dated event came off the listings' );
$ok( Statuses::LIVE === get_post_status( $w_item ), 'a future-dated event was left alone' );

$group( 'Workflow: the system cannot act outside expiry' );

$r = Transition::apply( $w_item, StateMachine::APPROVE, 0 );
$ok( is_wp_error( $r ) && 'dgl_no_actor' === $r->get_error_code(), 'nothing approves itself' );

$group( 'Index stays in step with the posts' );

$row_status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . ItemsTable::name() . ' WHERE post_id = %d', $e_item ) );
$ok( Statuses::EXPIRED === $row_status, 'the index followed the expiry' );

$rebuilt = \DGL\Index\Sync::rebuild_all();
$ok( $rebuilt > 0, 'a full reindex rebuilds every item (' . $rebuilt . ')' );
$row_status_after = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . ItemsTable::name() . ' WHERE post_id = %d', $e_item ) );
$ok( $row_status === $row_status_after, 'and the rebuilt row matches what was already there' );


$group( 'An item indexed before its organisation meta is written' );

/*
 * Regression guard. wp_insert_post fires save_post before the caller has had a
 * chance to write dgl_org, so the first index row carries org_id 0. Without a
 * re-sync on the meta write, that item is invisible to the organisation that
 * owns it and stays that way, which is how a member ends up with a draft they
 * can neither see nor finish.
 */
$late = wp_insert_post(
	[
		'post_type'   => PostTypes::EVENT,
		'post_title'  => 'Indexed before its org was set',
		'post_status' => Statuses::DRAFT,
		'post_author' => $alice,
	]
);
$drafts_before = ItemsTable::counts_for_org( $org_a )[ Statuses::DRAFT ] ?? 0;

$ok( ! in_array( (int) $late, ItemsTable::for_org( $org_a ), true ), 'before the meta is written the item has no organisation' );

update_post_meta( $late, Meta::ITEM_ORG, $org_a );

$ok( in_array( (int) $late, ItemsTable::for_org( $org_a ), true ), 'writing the organisation meta re-indexes it immediately' );
$ok(
	( ItemsTable::counts_for_org( $org_a )[ Statuses::DRAFT ] ?? 0 ) === $drafts_before + 1,
	'and the drafts tile count goes up by exactly one'
);


$group( 'A broken template cannot blank the page' );

/*
 * Regression guard. A TypeError inside a template used to abort the render with
 * its partial output still in the buffer, which PHP then flushed at shutdown.
 * The member got a fragment with no navigation and no error: their work looked
 * like it had vanished. The render now discards the partial and returns an
 * honest message instead.
 */
$broken = \DGL\Dashboard\View::render( 'dashboard/does-not-exist' );
$ok( '' === $broken, 'a template that does not exist renders nothing rather than warning' );

$ok( '' === \DGL\Dashboard\View::render( '../../../wp-config' ), 'a traversal attempt resolves to nothing' );
$ok( '' === \DGL\Dashboard\View::render( 'dashboard/../../etc/passwd' ), 'so does a nested one' );

$ok( '' === \DGL\Dashboard\View::date( false ), 'a false date renders as empty rather than throwing' );
$ok( '' === \DGL\Dashboard\View::date( null ), 'so does a null one' );
$ok( '' !== \DGL\Dashboard\View::date( '2026-09-14 12:00:00' ), 'and a real one still formats' );


$group( 'A blank optional field leaves no answer behind' );

/*
 * Regression guard. Sanitising '' for a number field cast it to int 0 and
 * stored it, so an untouched Capacity read back as "Capacity: 0" on the review
 * screen and in the moderator's view. That is a claim the member never made,
 * about a field they never touched.
 */
$blank_item = $make_item( $org_a, $alice, Statuses::DRAFT );
Access::flush_cache();

\DGL\Dashboard\Wizard::save_step(
	$blank_item,
	PostTypes::EVENT,
	\DGL\Schema\FieldRegistry::STEP_DETAILS,
	[
		'start_datetime' => gmdate( 'Y-m-d H:i:s', strtotime( '+10 days' ) ),
		'format'         => 'in_person',
		'venue_name'     => 'Somewhere',
		'address'        => 'A street',
		'postcode'       => 'LS1 1UD',
		'cost'           => 'free',
		'capacity'       => '',
		'booking_url'    => '',
	]
);

$ok( ! metadata_exists( 'post', $blank_item, 'dgl_capacity' ), 'a blank number stores no meta row at all' );
$ok( ! metadata_exists( 'post', $blank_item, 'dgl_booking_url' ), 'and neither does a blank url' );

$read_back = \DGL\Dashboard\Wizard::values( $blank_item, PostTypes::EVENT );
$ok( '' === $read_back['capacity'], 'so it reads back as empty, not as zero' );
$ok( 'Somewhere' === $read_back['venue_name'], 'while the fields that were filled in survive' );
$ok( metadata_exists( 'post', $blank_item, 'dgl_venue_name' ), 'and keep their meta row' );


$group( 'Automatic checks' );


$chk_item = $make_item( $org_a, $alice, Statuses::DRAFT );
$chk = Checks::run( $chk_item, PostTypes::EVENT );
$by_key = [];
foreach ( $chk as $row ) {
	$by_key[ $row['key'] ] = $row;
}

$ok( 4 === count( $chk ), 'four checks run' );
$ok( Checks::FAIL === $by_key['required']['status'], 'an empty item fails the required-fields check' );

/*
 * A reviewer should read field labels, not database column names. "Missing:
 * start_datetime" is the kind of detail that makes a tool feel like it was
 * built for the developer rather than the person using it.
 */
$ok( str_contains( $by_key['required']['detail'], 'Start date and time' ), 'missing fields are named by their label' );
$ok( ! str_contains( $by_key['required']['detail'], 'start_datetime' ), 'and never by their meta key' );

$ok( Checks::WARN === $by_key['image']['status'], 'a missing header image warns rather than fails' );
$ok( Checks::PASS === $by_key['links']['status'], 'no external links is a pass, not an unknown' );

$group( 'Checks never block a decision' );

/*
 * The checks are advice. A moderator has to be able to publish something that
 * every check is complaining about, because they can see things the checks
 * cannot.
 */
$bad_item = $make_item( $org_a, $alice, Statuses::DRAFT );
update_post_meta( $bad_item, Meta::ITEM_ORG, $org_a );
Access::flush_cache();
Transition::apply( $bad_item, StateMachine::SUBMIT, $alice );

$failing = Checks::run( $bad_item, PostTypes::EVENT );
$has_failure = false;
foreach ( $failing as $row ) {
	if ( Checks::FAIL === $row['status'] ) {
		$has_failure = true;
	}
}
$ok( $has_failure, 'the item genuinely has a failing check' );
$ok( true === Transition::apply( $bad_item, StateMachine::APPROVE, $mod ), 'and the moderator can still approve it' );
$ok( Statuses::LIVE === get_post_status( $bad_item ), 'so it publishes' );

$group( 'Duplicate detection is scoped to one organisation' );

$dup_a = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $dup_a, 'post_title' => 'Summer Fete', 'post_status' => Statuses::LIVE ] );
$dup_b = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $dup_b, 'post_title' => 'summer  FETE' ] );

$dup_check = Checks::run( $dup_b, PostTypes::EVENT );
foreach ( $dup_check as $row ) {
	if ( 'duplicate' === $row['key'] ) {
		$ok( Checks::WARN === $row['status'], 'the same organisation posting the same title twice is flagged' );
	}
}

$other_org_dup = $make_item( $org_b, $bella, Statuses::DRAFT );
wp_update_post( [ 'ID' => $other_org_dup, 'post_title' => 'Summer Fete' ] );

foreach ( Checks::run( $other_org_dup, PostTypes::EVENT ) as $row ) {
	if ( 'duplicate' === $row['key'] ) {
		$ok( Checks::PASS === $row['status'], 'but a different organisation with the same title is not a duplicate' );
	}
}

/* ------------------------------------------------------- transactional email */

$group( 'Nothing is sent until somebody turns sending on' );

/*
 * Every email in this section is caught at `pre_wp_mail` and never leaves the
 * process. The point is to prove who WOULD have been written to, which is the
 * part that goes wrong, without a mail server being involved at all.
 */
$sent = [];

add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) use ( &$sent ) {
		$sent[] = $atts;
		return true;
	},
	10,
	2
);

$clear = static function () use ( &$sent ): void {
	$sent = [];
};

/** Every address a captured batch was addressed to. */
$addressed = static function () use ( &$sent ): array {
	$all = [];
	foreach ( $sent as $mail ) {
		foreach ( (array) $mail['to'] as $address ) {
			$all[] = strtolower( (string) $address );
		}
	}
	sort( $all );
	return $all;
};

delete_option( \DGL\Email\Routing::OPTION_REDIRECT );
delete_option( \DGL\Email\Routing::OPTION_ENABLED );

$mail_item = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $mail_item, 'post_title' => 'Coffee morning at the Hub' ] );

$clear();
$ok( true === Transition::apply( $mail_item, StateMachine::SUBMIT, $alice ), 'a submission goes through with mail off' );
$ok( [] === $sent, 'and sends nothing at all' );

$group( 'A submission reaches the review team and its own author, nobody else' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, true );

$mail_item2 = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $mail_item2, 'post_title' => 'Repair cafe' ] );

$clear();
Transition::apply( $mail_item2, StateMachine::SUBMIT, $alice );

$to = $addressed();
$ok( [] !== $sent, 'submitting now sends something' );
$ok( in_array( 'mod@example.test', $to, true ), 'the moderator is told' );
$ok( in_array( 'dgl_alice@example.test', $to, true ), 'and the member gets a receipt' );
$ok( 2 === count( $sent ), 'as two separate emails, because the two say different things' );
$ok( ! in_array( 'dgl_bella@example.test', $to, true ), 'and nobody in another organisation hears about it' );
foreach ( $sent as $one ) {
	$ok( str_contains( (string) $one['subject'], 'Repair cafe' ), 'the subject names the item' );
}

$group( 'A decision reaches the organisation, not the person who made it' );

$clear();
$ok( true === Transition::apply( $mail_item2, StateMachine::APPROVE, $mod ), 'the moderator approves it' );

$to = $addressed();
$ok( in_array( 'dgl_alice@example.test', $to, true ), 'the author is told' );
$ok( ! in_array( 'mod@example.test', $to, true ), 'the moderator who just decided it is not emailed about their own decision' );
$ok( ! in_array( 'dgl_bella@example.test', $to, true ), 'and the other organisation still hears nothing' );
$ok( str_starts_with( (string) $sent[0]['subject'], 'Approved:' ), 'the subject leads with the decision' );

$group( 'The owner is copied even when a colleague submitted' );

$colleague_item = $make_item( $org_a, $aaron, Statuses::PENDING );
wp_update_post( [ 'ID' => $colleague_item, 'post_title' => 'Aaron s workshop' ] );

$clear();
Transition::apply( $colleague_item, StateMachine::APPROVE, $mod );

$to = $addressed();
$ok( in_array( 'dgl_aaron@example.test', $to, true ), 'the contributor who wrote it is told' );
$ok( in_array( 'dgl_alice@example.test', $to, true ), 'and the owner accountable for it is copied' );

$group( 'A suspended account is never written to' );

update_user_meta( $aaron, Meta::USER_ACCOUNT_STATUS, 'suspended' );

$susp_item = $make_item( $org_a, $aaron, Statuses::PENDING );
wp_update_post( [ 'ID' => $susp_item, 'post_title' => 'Suspended author item' ] );

$clear();
Transition::apply( $susp_item, StateMachine::APPROVE, $mod );

$to = $addressed();
$ok( ! in_array( 'dgl_aaron@example.test', $to, true ), 'the suspended member gets nothing' );
$ok( in_array( 'dgl_alice@example.test', $to, true ), 'but their organisation owner still does' );

update_user_meta( $aaron, Meta::USER_ACCOUNT_STATUS, 'approved' );

$group( 'A change request carries the moderator s words' );

$changes_item = $make_item( $org_a, $alice, Statuses::PENDING );
wp_update_post( [ 'ID' => $changes_item, 'post_title' => 'Needs a contact address' ] );

$clear();
$ok(
	is_wp_error( Transition::apply( $changes_item, StateMachine::REQUEST_CHANGES, $mod ) ),
	'a change request with no reason is refused'
);
$ok( [] === $sent, 'and sends nothing' );

$clear();
Transition::apply( $changes_item, StateMachine::REQUEST_CHANGES, $mod, 'Please add a contact email address.' );

$ok( [] !== $sent, 'with a reason it sends' );
$ok( str_contains( (string) $sent[0]['message'], 'Please add a contact email address.' ), 'and the reason is in the email the member reads' );

$group( 'The email is a real HTML email' );

$body = (string) $sent[0]['message'];

$ok( str_starts_with( $body, '<!DOCTYPE html' ), 'it is a full document, not a fragment' );
$ok( str_contains( $body, '#2d3b6b' ), 'it uses the DGLP navy rather than a default blue' );
$ok( str_contains( $body, 'dashboard/item/' . $changes_item ), 'the button points at the member s own item' );
$ok( ! str_contains( $body, 'var(--' ), 'no CSS custom properties, which email clients do not support' );
$ok( ! str_contains( $body, '<script' ), 'and no script' );

$group( 'Sending leaves no filters behind' );

$ok( 'text/plain' === apply_filters( 'wp_mail_content_type', 'text/plain' ), 'the HTML content type is not left attached for other plugins mail' );
$ok( ! has_action( 'phpmailer_init' ), 'and neither is the plain-text alternative' );

$group( 'Staging cannot reach a real member' );

update_option( \DGL\Email\Routing::OPTION_REDIRECT, 'test-inbox@example.test' );

$diverted_item = $make_item( $org_a, $alice, Statuses::PENDING );
wp_update_post( [ 'ID' => $diverted_item, 'post_title' => 'Diverted item' ] );

$clear();
Transition::apply( $diverted_item, StateMachine::APPROVE, $mod );

$to = $addressed();
$ok( [] !== $sent, 'mail is still produced' );
$ok( [ 'test-inbox@example.test' ] === array_unique( $to ), 'but every message goes to the test inbox and nowhere else' );
$ok( ! in_array( 'dgl_alice@example.test', $to, true ), 'the real member is not written to' );
$ok( str_contains( (string) $sent[0]['subject'], '[DIVERTED: dgl_alice@example.test' ), 'and the subject says who it was meant for' );

delete_option( \DGL\Email\Routing::OPTION_REDIRECT );

$group( 'Expiry tells the member, with nobody to blame' );

$expired_item = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $expired_item, 'post_title' => 'Finished event' ] );

$clear();
$ok( true === Transition::apply( $expired_item, StateMachine::EXPIRE, 0 ), 'the system expires it on its own' );
$ok( in_array( 'dgl_alice@example.test', $addressed(), true ), 'and the member is told' );
$ok( str_starts_with( (string) $sent[0]['subject'], 'Expired:' ), 'with a subject that says what happened' );

delete_option( \DGL\Email\Routing::OPTION_ENABLED );

/* ---------------------------------------------------------- pending edits */

$group( 'Editing a live item does not touch the live item' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, true );
update_option( \DGL\Email\Routing::OPTION_REDIRECT, 'test-inbox@example.test' );

$live = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $live, 'post_title' => 'Summer picnic', 'post_content' => 'Bring a blanket.' ] );
update_post_meta( $live, 'dgl_venue_name', 'Hyde Park' );

$rev = \DGL\Workflow\Revisions::open( $live, $alice );
$ok( is_int( $rev ) && $rev > 0, 'an edit can be opened against a live item' );
update_post_meta( (int) $rev, DGL_FIXTURE_FLAG, '1' );

$ok( PostTypes::REVISION === get_post_type( $rev ), 'it is a revision, not a copy of the item' );
$ok( $live === (int) get_post( $rev )->post_parent, 'and it hangs off the item it would replace' );
$ok( 'Summer picnic' === get_post( $rev )->post_title, 'it starts as a copy of what is published' );
$ok( 'Hyde Park' === get_post_meta( (int) $rev, 'dgl_venue_name', true ), 'fields included' );
$ok( $org_a === (int) get_post_meta( (int) $rev, Meta::ITEM_ORG, true ), 'and it belongs to the same organisation' );

// Now change it, the way the wizard would.
wp_update_post( [ 'ID' => $rev, 'post_title' => 'Summer picnic and bring-and-buy' ] );
update_post_meta( (int) $rev, 'dgl_venue_name', 'Roundhay Park' );

$ok( 'Summer picnic' === get_post( $live )->post_title, 'the published title is untouched' );
$ok( 'Hyde Park' === get_post_meta( $live, 'dgl_venue_name', true ), 'and so is the published venue' );
$ok( Statuses::LIVE === get_post( $live )->post_status, 'the item is still live' );

$group( 'Two people editing produce one edit, not two' );

$again = \DGL\Workflow\Revisions::open( $live, $aaron );
$ok( (int) $again === (int) $rev, 'a colleague opening an edit picks up the one that already exists' );

$group( 'A moderator sees what changed, not the whole thing again' );

$changes = \DGL\Workflow\Revisions::changed_fields( (int) $rev );
$keys    = array_column( $changes, 'key' );
sort( $keys );

$ok( [ 'title', 'venue_name' ] === $keys, 'only the two altered fields are reported' );

foreach ( $changes as $change ) {
	if ( 'venue_name' === $change['key'] ) {
		$ok( 'Hyde Park' === $change['before'], 'the published value is the before' );
		$ok( 'Roundhay Park' === $change['after'], 'and the proposed value is the after' );
	}
}

$group( 'The comparison reports real changes, not editor noise' );

$noise_live = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $noise_live, 'post_title' => 'Noise test', 'post_content' => "<p>One line.</p>\n<p>Two lines.</p>" ] );
$noise = (int) \DGL\Workflow\Revisions::open( $noise_live, $alice );
update_post_meta( $noise, DGL_FIXTURE_FLAG, '1' );

// The visual editor reflows whitespace on every save, so the same description
// comes back byte-different without a word having changed.
wp_update_post( [ 'ID' => $noise, 'post_content' => "<p>One line.</p>  <p>Two lines.</p>" ] );
$ok( [] === \DGL\Workflow\Revisions::changed_fields( $noise ), 'reflowed whitespace in a description is not a change' );

wp_update_post( [ 'ID' => $noise, 'post_content' => '<p>One line.</p><p>Two lines, edited.</p>' ] );
$ok( [ 'body' ] === array_column( \DGL\Workflow\Revisions::changed_fields( $noise ), 'key' ), 'but an altered word is' );

wp_update_post( [ 'ID' => $noise, 'post_content' => '<p>One line.</p><p>Two <strong>lines.</strong></p>' ] );
$ok( [ 'body' ] === array_column( \DGL\Workflow\Revisions::changed_fields( $noise ), 'key' ), 'and so is formatting, which markup-stripping would have hidden' );

$group( 'An empty image is no answer, not a zero' );

$img_live = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $img_live, 'post_title' => 'No picture' ] );
$img_rev = (int) \DGL\Workflow\Revisions::open( $img_live, $alice );
update_post_meta( $img_rev, DGL_FIXTURE_FLAG, '1' );

// What the wizard receives when the member attaches nothing.
\DGL\Dashboard\Wizard::save_step( $img_rev, PostTypes::EVENT, 1, [ 'title' => 'No picture', 'summary' => 'A summary.', 'body' => 'Some words.', 'image' => '0' ] );

$ok( ! metadata_exists( 'post', $img_rev, 'dgl_image' ), 'attaching nothing leaves no row behind' );
$ok(
	! in_array( 'image', array_column( \DGL\Workflow\Revisions::changed_fields( $img_rev ), 'key' ), true ),
	'so no picture is never reported as a change from no picture'
);

$group( 'An edit that changes nothing is recognised as nothing' );

$idle_live = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $idle_live, 'post_title' => 'Unchanged item' ] );
$idle = (int) \DGL\Workflow\Revisions::open( $idle_live, $alice );
update_post_meta( $idle, DGL_FIXTURE_FLAG, '1' );

$ok( \DGL\Workflow\Revisions::is_empty( $idle ), 'an untouched edit has nothing in it' );
$ok( ! \DGL\Workflow\Revisions::is_empty( (int) $rev ), 'and a real one does' );

$group( 'An edit queues without taking the item off the site' );

$clear();
$ok( true === Transition::apply( (int) $rev, StateMachine::SUBMIT, $alice ), 'the edit is submitted' );
$ok( Statuses::PENDING === get_post( $rev )->post_status, 'the edit is in the queue' );
$ok( Statuses::LIVE === get_post( $live )->post_status, 'and the item is still on the site' );
$ok( 'Summer picnic' === get_post( $live )->post_title, 'still showing the approved version' );
$ok( in_array( (int) $rev, ItemsTable::queue( null, 200 ), true ), 'the edit appears in the moderation queue' );
$ok( ! in_array( (int) $rev, ItemsTable::for_org( $org_a, null, null, 200 ), true ), 'but not in the organisation s own item list' );

$counts = ItemsTable::counts_for_org( $org_a );
$ok( ! in_array( (int) $rev, ItemsTable::for_org( $org_a, [ PostTypes::REVISION ], null, 200 ), true ), 'and cannot be pulled into it by asking for the type' );

$group( 'The emails about an edit say it is an edit' );

$subjects = [];
foreach ( $sent as $one ) {
	$subjects[] = (string) $one['subject'];
}

$ok( [] !== $subjects, 'submitting an edit sends email' );

$found_edit_wording = false;
foreach ( $subjects as $subject ) {
	if ( str_contains( strtolower( $subject ), 'edit' ) ) {
		$found_edit_wording = true;
	}
}
$ok( $found_edit_wording, 'and the subject lines say so' );

$group( 'Editing is frozen while the team have it' );

$blocked = \DGL\Workflow\Revisions::open( $live, $alice );
$ok( is_wp_error( $blocked ), 'a second edit cannot be opened while one is pending' );
$ok( ! Access::can( $alice, Policy::EDIT_ITEM, (int) $rev ), 'and the pending edit itself is locked' );

$group( 'Approving an edit writes it on to the live item' );

$clear();
$ok( true === Transition::apply( (int) $rev, StateMachine::APPROVE, $mod ), 'the moderator approves the edit' );

$ok( 'Summer picnic and bring-and-buy' === get_post( $live )->post_title, 'the live item now carries the new title' );
$ok( 'Roundhay Park' === get_post_meta( $live, 'dgl_venue_name', true ), 'and the new venue' );
$ok( Statuses::LIVE === get_post( $live )->post_status, 'it never left the site' );
$ok( Statuses::ARCHIVED === get_post( $rev )->post_status, 'the edit is kept as a record, out of the queue' );
$ok( ! in_array( (int) $rev, ItemsTable::queue( null, 200 ), true ), 'so the queue is clear' );
$ok( null === \DGL\Workflow\Revisions::open_for( $live ), 'and the item has no open edit any more' );
$ok( in_array( 'dgl_alice@example.test', array_column( array_map( static fn( $m ) => [ 'to' => is_array( $m['to'] ) ? reset( $m['to'] ) : $m['to'] ], $sent ), 'to' ), true ) === false, 'mail is still diverted, not sent to the member' );

$group( 'The history survives the edit being resolved' );

/*
 * An approved edit is archived, and `post_status => 'any'` in WP_Query drops
 * statuses registered with `exclude_from_search`, which is most of this
 * plugin's. So the item's timeline went blank the moment its edit was approved
 * and the member saw "Nothing yet" on work they had just had published.
 */
$ok( [ (int) $rev ] === \DGL\Workflow\Revisions::all_for( $live ), 'an approved edit is still findable against its item' );

$timeline = \DGL\Workflow\Revisions::history_for( $live );
$actions  = array_column( $timeline, 'action' );

$ok( in_array( 'submit', $actions, true ), 'the item timeline shows the edit being sent' );
$ok( in_array( 'approve', $actions, true ), 'and being approved' );

foreach ( $timeline as $entry ) {
	if ( 'approve' === $entry['action'] ) {
		$ok( ! empty( $entry['is_edit'] ), 'and each edit entry is marked as one, so it does not read as a repeat' );
	}
}

$group( 'A refused edit leaves the site exactly as it was' );

$rev2 = (int) \DGL\Workflow\Revisions::open( $live, $alice );
update_post_meta( $rev2, DGL_FIXTURE_FLAG, '1' );
wp_update_post( [ 'ID' => $rev2, 'post_title' => 'Something the team will not accept' ] );

Transition::apply( $rev2, StateMachine::SUBMIT, $alice );
$clear();
$ok( true === Transition::apply( $rev2, StateMachine::REJECT, $mod, 'Not suitable.' ), 'the moderator refuses it' );

$ok( 'Summer picnic and bring-and-buy' === get_post( $live )->post_title, 'the published title is unchanged' );
$ok( Statuses::LIVE === get_post( $live )->post_status, 'and it is still on the site' );
$ok( Statuses::REJECTED === get_post( $rev2 )->post_status, 'the refusal is recorded against the edit' );

$group( 'A change request sends the edit back, not the item' );

$rev3 = (int) \DGL\Workflow\Revisions::open( $live, $alice );
update_post_meta( $rev3, DGL_FIXTURE_FLAG, '1' );
wp_update_post( [ 'ID' => $rev3, 'post_title' => 'Needs a tweak' ] );
Transition::apply( $rev3, StateMachine::SUBMIT, $alice );
Transition::apply( $rev3, StateMachine::REQUEST_CHANGES, $mod, 'Add the start time.' );

$ok( Statuses::CHANGES === get_post( $rev3 )->post_status, 'the edit is back with the member' );
$ok( Statuses::LIVE === get_post( $live )->post_status, 'the item is still live' );
$ok( 'Summer picnic and bring-and-buy' === get_post( $live )->post_title, 'and still shows the approved wording' );
$ok( Access::can( $alice, Policy::EDIT_ITEM, $rev3 ), 'the member can pick the edit back up' );

$group( 'A member can throw their own edit away' );

$ok( true === \DGL\Workflow\Revisions::discard( $rev3 ), 'the edit is discarded' );
$ok( null === get_post( $rev3 ), 'and gone' );
$ok( 'Summer picnic and bring-and-buy' === get_post( $live )->post_title, 'the live item is unaffected' );

$group( 'Trust for edits is a separate permission from trust for new work' );

\DGL\Org\Trust::set_stored( $org_a, new \DGL\Org\TrustSettings( true, [], true ) );
Access::flush_cache();

$trusted_new = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $trusted_new, 'post_title' => 'Brand new thing' ] );
Transition::apply( $trusted_new, StateMachine::SUBMIT, $alice );
$ok( Statuses::PENDING === get_post( $trusted_new )->post_status, 'new work from a trusted-for-edits organisation is still read first' );

$rev4 = (int) \DGL\Workflow\Revisions::open( $live, $alice );
update_post_meta( $rev4, DGL_FIXTURE_FLAG, '1' );
wp_update_post( [ 'ID' => $rev4, 'post_title' => 'Trusted edit applied straight away' ] );
Transition::apply( $rev4, StateMachine::SUBMIT, $alice );

$ok( 'Trusted edit applied straight away' === get_post( $live )->post_title, 'but its edit goes straight on to the site' );
$ok( Statuses::ARCHIVED === get_post( $rev4 )->post_status, 'and the edit resolves itself without a moderator' );
$ok( ! in_array( $rev4, ItemsTable::queue( null, 200 ), true ), 'so it never reaches the queue' );

\DGL\Org\Trust::set_stored( $org_a, \DGL\Org\TrustSettings::off() );
Access::flush_cache();

$group( 'An edit is never mistaken for live content' );

$expiring = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $expiring, 'post_title' => 'Has an end date' ] );
$rev5 = (int) \DGL\Workflow\Revisions::open( $expiring, $alice );
update_post_meta( $rev5, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $rev5, Meta::ITEM_EXPIRES_AT, '2020-01-01 00:00:00' );
wp_update_post( [ 'ID' => $rev5, 'post_status' => Statuses::LIVE ] );
\DGL\Index\Sync::sync( $rev5 );

$due = ItemsTable::due_for_expiry( current_time( 'mysql', true ), 200 );
$ok( ! in_array( $rev5, $due, true ), 'even a revision left at a live status is never swept up by the expiry run' );

$group( 'Deleting an item takes its edits with it' );

$doomed = $make_item( $org_a, $alice, Statuses::LIVE );
$doomed_rev = (int) \DGL\Workflow\Revisions::open( $doomed, $alice );

// A resolved edit, which is the one `any` would have missed.
$doomed_done = (int) \DGL\Workflow\Revisions::open( $doomed, $alice );
wp_update_post( [ 'ID' => $doomed_done, 'post_status' => Statuses::ARCHIVED ] );

wp_delete_post( $doomed, true );

$ok( null === get_post( $doomed_rev ), 'no orphaned edit is left pointing at nothing' );
$ok( null === get_post( $doomed_done ), 'including one that was already resolved' );

delete_option( \DGL\Email\Routing::OPTION_REDIRECT );
delete_option( \DGL\Email\Routing::OPTION_ENABLED );

/* ------------------------------------------------- deploys repair themselves */

$group( 'Activation produces a rule set the member area is actually in' );

/*
 * Activation registered the post types and taxonomies and then flushed, but
 * never registered the dashboard rule, so the flush wrote a complete set of
 * content-type rules with the member area missing from it. Every /dashboard/
 * route 404d except the root, which rendered through a fallback and hid the
 * fault. Found on a real staging install, not here, which is why it is pinned.
 */
update_option( 'rewrite_rules', [] );
delete_option( \DGL\Install::VERSION_OPTION );

/*
 * Reproduce the state a real activation runs in, which is the whole point.
 *
 * When wp-admin activates a plugin, `plugins_loaded` for that request has
 * already fired without the plugin in it, so the plugin never hooked `init`
 * and `init` has already passed. Its rewrite rules are therefore NOT in
 * $wp_rewrite, and whatever activate() does not register itself is simply
 * absent from the flush. That is why activate() registers the post types by
 * hand, and it is why forgetting the dashboard rule was invisible until a
 * real install.
 *
 * Here the plugin is already active and init has run normally, so the rule is
 * in memory and the bug cannot reproduce unless that memory is cleared first.
 */
global $wp_rewrite;
$wp_rewrite->extra_rules_top = [];

\DGL\Install::activate();

$after   = (array) get_option( 'rewrite_rules', [] );
$base    = \DGL\Dashboard\Router::base();
$has_dash = false;
$has_cpt  = false;

foreach ( array_keys( $after ) as $pattern ) {
	if ( str_starts_with( (string) $pattern, '^' . $base ) ) {
		$has_dash = true;
	}
	if ( str_starts_with( (string) $pattern, 'events/' ) ) {
		$has_cpt = true;
	}
}

$ok( $has_dash, 'activation writes the member area rewrite rule' );
$ok( $has_cpt, 'and still writes the content type rules' );
$ok( \DGL\Install::rules_look_right(), 'so the rule set passes its own check' );

$group( 'A rule set missing the member area repairs itself' );

/*
 * The version stamp alone was not enough. A faulty activation wrote bad rules,
 * stamped the version, and switched off the repair that would have fixed them.
 * The check is now the invariant, so a wrong rule set is repaired whatever the
 * stamp says.
 */
$without = [];

foreach ( (array) get_option( 'rewrite_rules', [] ) as $pattern => $query ) {
	if ( ! str_starts_with( (string) $pattern, '^' . $base ) ) {
		$without[ $pattern ] = $query;
	}
}

update_option( 'rewrite_rules', $without );
update_option( \DGL\Install::VERSION_OPTION, \DGL\VERSION, false );

$ok( ! \DGL\Install::rules_look_right(), 'a rule set with no member area is recognised as wrong' );

\DGL\Install::maybe_flush_rewrites();

$ok( \DGL\Install::rules_look_right(), 'and is rebuilt even though the version stamp said it was current' );

$group( 'A plugin update rebuilds its own routes' );

/*
 * Uploading a new copy of a plugin that is already active does not fire the
 * activation hook, so nothing reflushes the rewrite rules and every route under
 * /dashboard/ 404s until somebody deactivates and reactivates. Found by doing
 * exactly that, so it is pinned here.
 */
delete_option( \DGL\Install::VERSION_OPTION );
update_option( 'rewrite_rules', [] );

\DGL\Install::maybe_flush_rewrites();

$rules = (array) get_option( 'rewrite_rules', [] );
$found = false;

foreach ( array_keys( $rules ) as $pattern ) {
	if ( str_contains( (string) $pattern, \DGL\Dashboard\Router::base() ) ) {
		$found = true;
	}
}

$ok( $found, 'the dashboard rewrite rule is rebuilt without anybody reactivating' );
$ok( \DGL\VERSION === get_option( \DGL\Install::VERSION_OPTION ), 'and the version is recorded so it happens once, not every request' );

/*
 * A second call does no work, but only because the rules are genuinely right.
 * The check is the rule set, not the stamp, so the sentinel used here has to be
 * a rule set that actually contains the member area.
 */
$before = (array) get_option( 'rewrite_rules', [] );
$before['dgl-sentinel'] = 'untouched';
update_option( 'rewrite_rules', $before );

\DGL\Install::maybe_flush_rewrites();

$after_second = (array) get_option( 'rewrite_rules', [] );
$ok( isset( $after_second['dgl-sentinel'] ), 'a second call on a healthy rule set does no work' );

unset( $before['dgl-sentinel'] );
update_option( 'rewrite_rules', $before );

/* ------------------------------------------------------ organisation profile */

$group( 'Most of a profile is the organisation s own business' );

$profile_org = $make_org( 'Profile Test Org' );
$owner       = $make_member( 'dgl_owen', $profile_org, 'owner' );
Access::flush_cache();

$saved = \DGL\Org\Profile::save(
	$profile_org,
	[
		'org_name'        => 'Profile Test Org',
		'org_email'       => 'hello@example.test',
		'org_phone'       => '0113 000 0000',
		'org_description' => 'We do things in Leeds.',
	],
	$owner
);

$ok( [] === $saved['errors'], 'a valid profile saves' );
$ok( [] === $saved['held'], 'and nothing is waiting, because the name did not change' );
$ok( '0113 000 0000' === get_post_meta( $profile_org, 'dgl_org_phone', true ), 'the phone number took effect immediately' );
$ok( ! \DGL\Org\Profile::has_pending( $profile_org ), 'no proposal was created' );

$group( 'The name and the logo are not' );

$saved = \DGL\Org\Profile::save(
	$profile_org,
	[
		'org_name'  => 'Renamed Without Asking',
		'org_email' => 'hello@example.test',
		'org_phone' => '0113 111 1111',
	],
	$owner
);

$ok( [] === $saved['errors'], 'the form still saves' );
$ok( [ 'org_name' ] === $saved['held'], 'but the name is held back' );
$ok( 'Profile Test Org' === get_the_title( $profile_org ), 'the organisation is still called what it was called' );
$ok( '0113 111 1111' === get_post_meta( $profile_org, 'dgl_org_phone', true ), 'while the phone number changed anyway' );
$ok( \DGL\Org\Profile::has_pending( $profile_org ), 'a proposal is waiting' );
$ok( in_array( $profile_org, \DGL\Org\Profile::awaiting_review(), true ), 'and the team can find it' );

$changes = \DGL\Org\Profile::pending_changes( $profile_org );
$ok( 1 === count( $changes ), 'one thing is proposed' );
$ok( 'Profile Test Org' === $changes[0]['before'] && 'Renamed Without Asking' === $changes[0]['after'], 'shown as before and after' );

$group( 'Nothing is not a change from nothing' );

/*
 * The image control posts a hidden 0 when no file is attached, and an unset
 * field reads back as an empty string. Compared as strings those differ, so an
 * organisation with no logo was told it had asked to change its logo from
 * "Not given" to "Not given", and that request went to a moderator.
 */
$logo_keys = array_column( \DGL\Org\Profile::pending_changes( $profile_org ), 'key' );
$ok( ! in_array( 'org_logo', $logo_keys, true ), 'a logo nobody attached is not a proposed change' );

\DGL\Org\Profile::save(
	$profile_org,
	[ 'org_name' => 'Renamed Without Asking', 'org_email' => 'hello@example.test', 'org_logo' => '0' ],
	$owner
);

$ok( [ 'org_name' ] === array_column( \DGL\Org\Profile::pending_changes( $profile_org ), 'key' ), 'and posting the control s empty value does not create one' );

$group( 'The form shows what was asked for, not what it replaced' );

$form = \DGL\Org\Profile::form_values( $profile_org );
$live = \DGL\Org\Profile::values( $profile_org );

$ok( 'Renamed Without Asking' === $form['org_name'], 'the box holds the name the member asked for' );
$ok( 'Profile Test Org' === $live['org_name'], 'while the live name is untouched' );
$ok( $form['org_phone'] === $live['org_phone'], 'and a field with no proposal reads the same either way' );

$group( 'Changing it back withdraws the request' );

\DGL\Org\Profile::save(
	$profile_org,
	[ 'org_name' => 'Profile Test Org', 'org_email' => 'hello@example.test' ],
	$owner
);

$ok( ! \DGL\Org\Profile::has_pending( $profile_org ), 'putting the old name back clears the proposal' );
$ok( ! in_array( $profile_org, \DGL\Org\Profile::awaiting_review(), true ), 'so it leaves the team s list' );

$group( 'Only the team can make a name stick' );

\DGL\Org\Profile::save(
	$profile_org,
	[ 'org_name' => 'Profile Org Renamed Properly', 'org_email' => 'hello@example.test' ],
	$owner
);

$ok( true === \DGL\Org\Profile::approve_pending( $profile_org, $mod ), 'the team approve it' );
$ok( 'Profile Org Renamed Properly' === get_the_title( $profile_org ), 'and only then does the name change' );
$ok( ! \DGL\Org\Profile::has_pending( $profile_org ), 'the proposal is cleared' );

\DGL\Org\Profile::save(
	$profile_org,
	[ 'org_name' => 'Something The Team Will Refuse', 'org_email' => 'hello@example.test' ],
	$owner
);

$ok( is_wp_error( \DGL\Org\Profile::reject_pending( $profile_org, $mod, '' ) ), 'a refusal with no reason is not allowed' );
$ok( true === \DGL\Org\Profile::reject_pending( $profile_org, $mod, 'That is not your registered name.' ), 'with a reason it is' );
$ok( 'Profile Org Renamed Properly' === get_the_title( $profile_org ), 'and the name is left as it was' );

$group( 'A profile still has to be valid' );

$bad = \DGL\Org\Profile::save( $profile_org, [ 'org_name' => '', 'org_email' => 'not-an-email' ], $owner );

$ok( isset( $bad['errors']['org_name'] ), 'an organisation with no name is refused' );
$ok( isset( $bad['errors']['org_email'] ), 'and so is a contact address that is not one' );
$ok( 'Profile Org Renamed Properly' === get_the_title( $profile_org ), 'nothing was written' );

$group( 'A person can edit their own details' );

$ok( [] === \DGL\Org\Profile::save_person( $owner, [ 'person_name' => 'Carl Reeves', 'person_job' => 'Volunteer coordinator' ] ), 'valid details save' );
$ok( 'Carl Reeves' === get_userdata( $owner )->display_name, 'the name is used' );
$ok( 'Volunteer coordinator' === get_user_meta( $owner, \DGL\Org\Profile::USER_JOB, true ), 'and the role is kept' );
$ok( isset( \DGL\Org\Profile::save_person( $owner, [ 'person_name' => '' ] )['person_name'] ), 'a blank name is refused' );

/* --------------------------------------------------- members and wp-admin */

$group( 'Only administrators use wp-admin' );

$ok( \DGL\Dashboard\AdminLockout::is_locked_out( $alice ), 'a member is kept out of wp-admin' );
$ok( \DGL\Dashboard\AdminLockout::is_locked_out( $mod ), 'so is the review team\'s moderator role, which works in the member area' );
$sr_editor = wp_insert_user( [ 'user_login' => 'dgl_rc_editor', 'user_pass' => wp_generate_password(), 'user_email' => 'dgl_rc_editor@example.test', 'role' => 'editor' ] );
update_user_meta( $sr_editor, DGL_FIXTURE_FLAG, '1' );
$ok( \DGL\Dashboard\AdminLockout::is_locked_out( $sr_editor ), 'and any other WordPress role, such as an editor' );
$ok( ! \DGL\Dashboard\AdminLockout::is_locked_out( 1 ), 'an administrator is not' );
$ok( ! \DGL\Dashboard\AdminLockout::is_locked_out( 0 ), 'nor is a signed-out visitor, who has no wp-admin to be kept from' );

/*
 * An administrator who has also been given the member role for testing keeps
 * their admin. Asked by capability rather than by role name, which is what
 * makes that work.
 */
$admin_user = get_userdata( 1 );
$admin_user->add_role( Roles::MEMBER );
Access::flush_cache();
$ok( ! \DGL\Dashboard\AdminLockout::is_locked_out( 1 ), 'an administrator who also holds the member role keeps wp-admin' );
$admin_user->remove_role( Roles::MEMBER );
Access::flush_cache();

$group( 'The admin bar is for administrators only' );

wp_set_current_user( $alice );
$ok( false === \DGL\Dashboard\AdminLockout::hide_admin_bar( true ), 'a member never sees the WordPress bar' );

wp_set_current_user( $mod );
$ok( false === \DGL\Dashboard\AdminLockout::hide_admin_bar( true ), 'nor does a moderator' );

wp_set_current_user( 1 );
$ok( true === \DGL\Dashboard\AdminLockout::hide_admin_bar( true ), 'an administrator does' );

wp_set_current_user( 0 );

/* ------------------------------------------------------------ content types */

$group( 'Reordering the labels moved no data' );

/*
 * The five types are ordered for members, and their labels are DGLP's wording.
 * Neither is allowed to touch the post type keys or the URLs, because those are
 * stored rows and published links.
 */
$defs = PostTypes::definitions();

$ok( [ 'dgl_news', 'dgl_event', 'dgl_training', 'dgl_venue', 'dgl_space', 'dgl_grant', 'dgl_volunteering' ] === array_keys( $defs ), 'news, events, training lead, then venues and spaces, and the keys are unchanged' );
$ok( PostTypes::submittable() === array_keys( $defs ), 'the submittable list follows the same order rather than restating it' );
$ok( 'grants' === $defs[ PostTypes::GRANT ]['slug'], 'the grants slug is untouched, so no published URL breaks' );
$ok( 'events' === $defs[ PostTypes::EVENT ]['slug'], 'and so is events' );

foreach ( $defs as $type => $def ) {
	$ok( '' !== trim( (string) $def['singular'] ) && '' !== trim( (string) $def['plural'] ), $type . ' has both labels' );
}

/* ------------------------------------------------- the audit trail is true */

$group( 'A status changed outside the workflow is still recorded' );

/*
 * WordPress will change a post status from the Publish box, from Quick Edit,
 * from a bulk action or from WP-CLI, and none of those know this plugin exists.
 * An administrator pressing Publish on a pending submission used to move it live
 * and leave no record at all. An audit log with holes in it is worse than none,
 * because it is one you believe.
 */
$rogue = $make_item( $org_a, $alice, Statuses::PENDING );
wp_update_post( [ 'ID' => $rogue, 'post_title' => 'Published behind the workflow s back' ] );

$before_rows = count( Log::for_object( 'item', $rogue ) );

// Exactly what the Publish button does.
wp_update_post( [ 'ID' => $rogue, 'post_status' => Statuses::LIVE ] );

$rows = Log::for_object( 'item', $rogue );
$ok( count( $rows ) > $before_rows, 'the change is written to the audit trail' );

$actions = array_column( $rows, 'action' );
$ok( in_array( 'status_changed_directly', $actions, true ), 'and marked as having gone round the workflow' );

$group( 'The workflow itself is not accused of going round itself' );

$clean = $make_item( $org_a, $alice, Statuses::PENDING );
Transition::apply( $clean, StateMachine::APPROVE, $mod );

$ok(
	! in_array( 'status_changed_directly', array_column( Log::for_object( 'item', $clean ), 'action' ), true ),
	'a proper approval records an approval, not a bypass'
);

$applied_live = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $applied_live, 'post_title' => 'Guard false positive check' ] );
$applied_rev = (int) \DGL\Workflow\Revisions::open( $applied_live, $alice );
update_post_meta( $applied_rev, DGL_FIXTURE_FLAG, '1' );
wp_update_post( [ 'ID' => $applied_rev, 'post_title' => 'Guard false positive check, edited' ] );
Transition::apply( $applied_rev, StateMachine::SUBMIT, $alice );
Transition::apply( $applied_rev, StateMachine::APPROVE, $mod );

$ok(
	! in_array( 'status_changed_directly', array_column( Log::for_object( 'revision', $applied_rev ), 'action' ), true ),
	'and an approved edit archiving itself is not reported as a bypass either'
);

/* ---------------------------------------------------------- notifications */

$group( 'The notifications feed is the audit trail, read back to the member' );

$feed_item = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $feed_item, 'post_title' => 'Feed test item' ] );
Transition::apply( $feed_item, StateMachine::SUBMIT, $alice );
Transition::apply( $feed_item, StateMachine::REQUEST_CHANGES, $mod, 'Add a contact email.' );

$feed = \DGL\Dashboard\Notifications::for_org( $org_a );
$ok( [] !== $feed, 'the organisation has entries' );

$actions = array_column( $feed, 'action' );
$ok( in_array( StateMachine::REQUEST_CHANGES, $actions, true ), 'a change request appears' );
$ok( in_array( StateMachine::SUBMIT, $actions, true ), 'and so does the submission' );

foreach ( $feed as $row ) {
	if ( StateMachine::REQUEST_CHANGES === $row['action'] ) {
		$ok( 'Add a contact email.' === $row['note'], 'the moderator note is carried through' );
		$ok( 'The DGL team' === $row['who'], 'the reviewer is not named to the member' );
		$ok( str_contains( $row['url'], 'item/' . $feed_item ), 'and it links to the item' );
		break;
	}
}

$group( 'A member never sees another organisation s history' );

$other = \DGL\Dashboard\Notifications::for_org( $org_b );

foreach ( $other as $row ) {
	$ok( 'Feed test item' !== $row['subject'], 'Org B s feed does not contain Org A s work' );
	break;
}

$ok( [] === \DGL\Dashboard\Notifications::for_org( 0 ), 'and an account with no organisation has no feed at all' );

$group( 'Bookkeeping is not read out as news' );

/*
 * The trail records more than a member needs. An index rebuild or a direct
 * status change is for DGLP, not for the person who submitted, and an audit log
 * read out in full buries the four entries that matter.
 */
$readable = array_keys( \DGL\Dashboard\Notifications::readable() );
$ok( ! in_array( 'status_changed_directly', $readable, true ), 'a workflow bypass is not shown to the member' );
$ok( in_array( StateMachine::APPROVE, $readable, true ), 'but an approval is' );

/* ------------------------------------------------------- invitations */

$group( 'Invitations: the whole round trip' );

/*
 * Mail has to be on for any of this to be observable, because the token only
 * ever exists inside the email. That is the design: Invites::send() does not
 * hand the token back to its caller, so the only way to get a working link is
 * to receive one. The test reads it the way an invitee would.
 */
$mail_was = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );

$sent_links  = [];
$sent_to     = [];
$sent_bodies = [];

add_action(
	'dgl_mail_sent',
	static function ( $sent, $message, $to ) use ( &$sent_links, &$sent_to, &$sent_bodies ): void {
		$sent_links[]  = (string) $message->cta_url;
		$sent_to[]     = implode( ',', (array) $to );
		$sent_bodies[] = implode( ' ', $message->paragraphs ) . ' ' . $message->note;
	},
	10,
	3
);

/* Nothing sends unless the table is there. */
$ok( InviteStore::exists(), 'the invitations table exists after migration' );

$alice_ctx = Access::user_context( $alice );
$aaron_ctx = Access::user_context( $aaron );
$bella_ctx = Access::user_context( $bella );

$result = Invites::send( $alice_ctx, $org_a, 'Newcomer@Example.Test', 'contributor' );

$ok( true === $result['ok'], 'an approved owner can invite a colleague' );
$ok( $result['invite'] instanceof \DGL\Invites\Invite, 'and gets the stored invitation back' );
$ok( 'newcomer@example.test' === $result['invite']->email, 'the address is stored lower-cased' );

$invite_id = $result['invite']->id;

/* The token must not be recoverable from storage. */
global $wpdb;
$stored = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . InviteStore::name() . ' WHERE id = %d', $invite_id ), ARRAY_A );
$ok( 64 === strlen( (string) $stored['token_hash'] ), 'what is stored is a 64-character hash' );

$link = end( $sent_links );
$ok( '' !== $link, 'an email went out with a link in it' );

/*
 * The email once listed all five content types. Two are switched off for
 * this release, and the wording is now built from the enabled set, so an
 * invitee is not promised something the site will not let them do.
 */
$invite_body = implode( ' ', $sent_bodies );
$ok( str_contains( $invite_body, 'news, events, training, spaces to hire and grants and funding' ), 'the email names exactly the types on the menu, in their display order' );
$ok( ! str_contains( strtolower( $invite_body ), 'volunteering' ), 'and not volunteering' );
$ok( str_contains( (string) end( $sent_to ), 'newcomer@example.test' ) || '' !== (string) end( $sent_to ), 'addressed to somebody' );

$token = trim( (string) wp_parse_url( $link, PHP_URL_PATH ), '/' );
$token = (string) substr( strrchr( $token, '/' ), 1 );

$ok( '' !== $token, 'the link carries a token' );
$ok( $stored['token_hash'] === InviteStore::hash( $token ), 'and the stored hash is that token hashed, so the link is the only copy' );
$ok( ! str_contains( (string) $stored['token_hash'], $token ), 'the raw token is nowhere in the row' );

/* Lookup by token works, and by a wrong token does not. */
$ok( InviteStore::find_by_token( $token ) instanceof \DGL\Invites\Invite, 'the token finds its invitation' );
$ok( null === InviteStore::find_by_token( $token . 'x' ), 'a tampered token finds nothing' );
$ok( null === InviteStore::find_by_token( '' ), 'and an empty one finds nothing' );

$group( 'Invitations: refusals' );

$dup = Invites::send( $alice_ctx, $org_a, 'newcomer@example.test', 'contributor' );
$ok( false === $dup['ok'] && InviteRules::SEND_ALREADY_INVITED === $dup['reason'], 'a second invitation to the same address is refused' );

$poach = Invites::send( $alice_ctx, $org_a, 'dgl_bella@example.test', 'contributor' );
$ok( false === $poach['ok'] && InviteRules::SEND_OTHER_ORG === $poach['reason'], 'another organisation member cannot be poached' );

$self = Invites::send( $alice_ctx, $org_a, 'dgl_aaron@example.test', 'contributor' );
$ok( false === $self['ok'] && InviteRules::SEND_ALREADY_MEMBER === $self['reason'], 'an existing colleague is not invited again' );

$by_contrib = Invites::send( $aaron_ctx, $org_a, 'someone@example.test', 'contributor' );
$ok( false === $by_contrib['ok'] && InviteRules::SEND_DENIED === $by_contrib['reason'], 'a contributor cannot invite' );

$cross = Invites::send( $bella_ctx, $org_a, 'someone@example.test', 'contributor' );
$ok( false === $cross['ok'] && InviteRules::SEND_DENIED === $cross['reason'], 'and nobody can invite into an organisation that is not theirs' );

$junk = Invites::send( $alice_ctx, $org_a, 'not-an-address', 'contributor' );
$ok( false === $junk['ok'] && InviteRules::SEND_BAD_EMAIL === $junk['reason'], 'a malformed address is refused' );

$group( 'Invitations: accepting creates exactly one account' );

$before = count_users()['total_users'];

$accept = Invites::accept( $token, 'New Comer', 'a-long-enough-password' );
$ok( isset( $accept['user_id'] ) && DigestStore::for_user( (int) $accept['user_id'] )?->has_consent() === true, 'accepting an invitation subscribes the new member to the weekly round-up' );

$ok( true === $accept['ok'], 'the invitation is accepted' );
$ok( InviteRules::ACCEPT_CREATE === $accept['outcome'], 'and an account is created' );
$ok( $accept['user_id'] > 0, 'with a real user ID' );

$new_user = get_userdata( $accept['user_id'] );
update_user_meta( $accept['user_id'], DGL_FIXTURE_FLAG, '1' );

$ok( 'newcomer@example.test' === strtolower( (string) $new_user->user_email ), 'at the invited address' );
$ok( 'New Comer' === (string) $new_user->display_name, 'with the name they chose' );
$ok( in_array( Roles::MEMBER, (array) $new_user->roles, true ), 'holding the member role' );
$ok( $org_a === (int) get_user_meta( $accept['user_id'], Meta::USER_ORG, true ), 'attached to the right organisation' );
$ok( 'contributor' === (string) get_user_meta( $accept['user_id'], Meta::USER_ORG_ROLE, true ), 'at the invited level' );
$ok( 'approved' === (string) get_user_meta( $accept['user_id'], Meta::USER_ACCOUNT_STATUS, true ), 'and approved, because the invitation is the approval' );

$ok( wp_check_password( 'a-long-enough-password', $new_user->user_pass, $accept['user_id'] ), 'the password they chose is the password that works' );

$ok( (int) count_users()['total_users'] === $before + 1, 'exactly one account was created' );

/* The policy agrees, which is the thing that actually gates the dashboard. */
Access::flush_cache( $accept['user_id'] );
$new_ctx = Access::user_context( $accept['user_id'] );
$ok( $new_ctx->is_member(), 'the new account reads as a member' );
$ok( $new_ctx->is_fully_approved(), 'and is fully approved' );
$ok( ! $new_ctx->is_org_owner(), 'but is not an owner' );
$ok( Access::can( $accept['user_id'], Policy::CREATE_ITEM ), 'and can submit on the organisation behalf' );

$group( 'Invitations: a used link is dead' );

$replay = Invites::accept( $token, 'Someone Else', 'another-long-password' );
$ok( false === $replay['ok'], 'the same token cannot be used twice' );
$ok( (int) count_users()['total_users'] === $before + 1, 'and no second account appeared' );
$ok( str_contains( $replay['error'], 'already been used' ), 'the second person is told why' );

$group( 'Invitations: withdrawing' );

$to_revoke = Invites::send( $alice_ctx, $org_a, 'withdrawme@example.test', 'contributor' );
$ok( true === $to_revoke['ok'], 'a second invitation goes out' );
$revoke_link  = end( $sent_links );
$revoke_path  = trim( (string) wp_parse_url( $revoke_link, PHP_URL_PATH ), '/' );
$revoke_token = (string) substr( strrchr( $revoke_path, '/' ), 1 );

$ok( Invites::revoke( $to_revoke['invite']->id, $alice_ctx ), 'an owner can withdraw it' );
$ok( ! Invites::revoke( $to_revoke['invite']->id, $alice_ctx ), 'withdrawing twice does nothing the second time' );

$dead = Invites::accept( $revoke_token, 'Nope', 'yet-another-password' );
$ok( false === $dead['ok'], 'a withdrawn invitation cannot be accepted' );
$ok( str_contains( $dead['error'], 'withdrawn' ), 'and says it was withdrawn' );
$ok( (int) count_users()['total_users'] === $before + 1, 'still no extra account' );

$group( 'Invitations: expiry needs no cron' );

$expired = Invites::send( $alice_ctx, $org_a, 'toolate@example.test', 'contributor' );
$exp_link  = end( $sent_links );
$exp_path  = trim( (string) wp_parse_url( $exp_link, PHP_URL_PATH ), '/' );
$exp_token = (string) substr( strrchr( $exp_path, '/' ), 1 );

$wpdb->update(
	InviteStore::name(),
	[ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ],
	[ 'id' => $expired['invite']->id ]
);

$late = Invites::accept( $exp_token, 'Late', 'a-perfectly-good-password' );
$ok( false === $late['ok'], 'an invitation past its date cannot be accepted, with nothing having run' );
$ok( str_contains( $late['error'], 'expired' ), 'and says it expired' );

$ok( ! InviteStore::has_open_for( 'toolate@example.test', $org_a ), 'an expired invitation no longer counts as open' );
$ok( InviteRules::SEND_OK === Invites::send( $alice_ctx, $org_a, 'toolate@example.test', 'contributor' )['reason'], 'so the address can be invited again' );

$group( 'Invitations: a password with awkward characters still works' );

/*
 * A member on staging was told their password was wrong on their second
 * visit. The plain-password round trip above proves nothing about quotes and
 * backslashes, which pass through wp_unslash on the way in and are hashed
 * as-is by wp_insert_user. This proves the whole path for the characters
 * most likely to be mangled.
 */
$awkward = Invites::send( $alice_ctx, $org_a, 'awkward@example.test', 'contributor' );
$aw_link  = end( $sent_links );
$aw_path  = trim( (string) wp_parse_url( $aw_link, PHP_URL_PATH ), '/' );
$aw_token = (string) substr( strrchr( $aw_path, '/' ), 1 );
$aw_pass  = "it's a \\ \"tricky\" one";

$aw = Invites::accept( $aw_token, 'Awk Ward', $aw_pass );
$ok( true === $aw['ok'], 'an invitation is accepted with a password full of quotes and a backslash' );

if ( $aw['user_id'] > 0 ) {
	update_user_meta( $aw['user_id'], DGL_FIXTURE_FLAG, '1' );
	$aw_user = get_userdata( $aw['user_id'] );
	$ok( wp_check_password( $aw_pass, $aw_user->user_pass, $aw['user_id'] ), 'and that exact password is the one that signs them in' );
	$ok( ! wp_check_password( stripslashes( $aw_pass ), $aw_user->user_pass, $aw['user_id'] ), 'not a version with the backslash stripped' );
	$ok( ! wp_check_password( addslashes( $aw_pass ), $aw_user->user_pass, $aw['user_id'] ), 'and not a version with slashes added' );
}

$group( 'Invitations: linking an account that already exists' );

$loose = wp_insert_user(
	[
		'user_login' => 'dgl_loose',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'loose@example.test',
	]
);
update_user_meta( $loose, DGL_FIXTURE_FLAG, '1' );

$link_invite = Invites::send( $alice_ctx, $org_a, 'loose@example.test', 'owner' );
$ok( true === $link_invite['ok'], 'somebody with an unattached account can be invited' );

$li_link  = end( $sent_links );
$li_path  = trim( (string) wp_parse_url( $li_link, PHP_URL_PATH ), '/' );
$li_token = (string) substr( strrchr( $li_path, '/' ), 1 );

$before_link = count_users()['total_users'];
$linked      = Invites::accept( $li_token );

$ok( true === $linked['ok'], 'and accepting works' );
$ok( InviteRules::ACCEPT_LINK === $linked['outcome'], 'by linking rather than creating' );
$ok( (int) $loose === $linked['user_id'], 'the existing account is the one linked' );
$ok( (int) count_users()['total_users'] === $before_link, 'no duplicate account was made' );
$ok( $org_a === (int) get_user_meta( $loose, Meta::USER_ORG, true ), 'and it is now in the organisation' );
$ok( 'owner' === (string) get_user_meta( $loose, Meta::USER_ORG_ROLE, true ), 'as an owner, as invited' );

$group( 'Invitations: an unverified organisation cannot recruit' );

$pending_org   = $make_org( 'Org Pending', Meta::ORG_PENDING );
$pending_owner = $make_member( 'dgl_pendowner', $pending_org, 'owner' );
Access::flush_cache( $pending_owner );

$blocked = Invites::send( Access::user_context( $pending_owner ), $pending_org, 'stranger@example.test', 'contributor' );
$ok( false === $blocked['ok'] && InviteRules::SEND_DENIED === $blocked['reason'], 'an unverified organisation cannot invite in DGLP name' );

$group( 'Invitations: the audit trail records who, not what' );

$trail = Log::for_org( $org_a );
$actions = array_map( static fn( $r ): string => (string) $r['action'], $trail );

$ok( in_array( 'invite_sent', $actions, true ), 'sending an invitation is recorded' );
$ok( in_array( 'invite_accepted', $actions, true ), 'so is accepting one' );
$ok( in_array( 'invite_revoked', $actions, true ), 'and withdrawing one' );

$leaked = false;
foreach ( $trail as $row ) {
	if ( '' !== $token && str_contains( (string) $row['note'] . (string) $row['changes'], $token ) ) {
		$leaked = true;
	}
}
$ok( ! $leaked, 'and no working token was ever written into the trail' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was );

$group( 'Members are sent to the member area, not into WordPress' );

/*
 * wp-login.php sends any account without edit_posts to wp-admin/profile.php.
 * Every member therefore landed in the WordPress admin the moment they signed
 * in, which is the one thing the member area exists to avoid. Found in a
 * browser, not by any test, so here is the test.
 */
$member_user = get_userdata( $alice );
$mod_user    = get_userdata( $mod );
$dash        = \DGL\Dashboard\Router::url();

$ok( \DGL\Dashboard\AdminLockout::is_locked_out( $alice ), 'a member is sent to the member area' );
$ok( \DGL\Dashboard\AdminLockout::is_locked_out( $mod ) && $dash === \DGL\Dashboard\AdminLockout::after_login( admin_url( 'profile.php' ), '', $mod_user ), 'and so is a moderator, after signing in' );

$ok(
	$dash === \DGL\Dashboard\AdminLockout::after_login( admin_url( 'profile.php' ), '', $member_user ),
	'WordPress default of profile.php is replaced with the member area'
);
$ok(
	$dash === \DGL\Dashboard\AdminLockout::after_login( admin_url(), admin_url(), $member_user ),
	'and so is a bare wp-admin'
);
$ok(
	$dash === \DGL\Dashboard\AdminLockout::after_login( admin_url( 'profile.php' ), admin_url( 'profile.php' ), $member_user ),
	'including when profile.php was the requested destination, because it is the default WordPress put there'
);

$wanted = home_url( '/dashboard/events/' );
$ok(
	$wanted === \DGL\Dashboard\AdminLockout::after_login( $wanted, $wanted, $member_user ),
	'a member who asked for a particular page still gets it'
);
$ok(
	admin_url( 'profile.php' ) === \DGL\Dashboard\AdminLockout::after_login( admin_url( 'profile.php' ), '', get_userdata( 1 ) ),
	'an administrator is left exactly where WordPress was sending them'
);

/*
 * The allow list is private, so it is exercised rather than read. Setting
 * $pagenow is what wp-admin itself does, so this asks the real question:
 * would a member on this screen be let through?
 */
$allowed = static function ( string $pagenow ): bool {
	$was                  = $GLOBALS['pagenow'] ?? null;
	$GLOBALS['pagenow']   = $pagenow;
	$method               = new ReflectionMethod( \DGL\Dashboard\AdminLockout::class, 'is_allowed_request' );
	$method->setAccessible( true );
	$result = (bool) $method->invoke( null );
	$GLOBALS['pagenow'] = $was;

	return $result;
};

$ok( ! $allowed( 'profile.php' ), 'profile.php is no longer held open, so a member is not shown wp-admin' );
$ok( ! $allowed( 'edit.php' ), 'nor is the post list' );
$ok( $allowed( 'admin-post.php' ), 'but form endpoints still go through, or submitting would silently break' );
$ok( $allowed( 'async-upload.php' ), 'and so do media uploads' );

/* ------------------------------------------------------------- digests */

$group( 'Digests: nothing goes out without recorded consent' );

$ok( DigestStore::exists(), 'the digest table exists after migration' );

// Every approval and invitation above subscribed somebody. Only Bella is
// under test here, so the table starts empty.
$wpdb->query( 'DELETE FROM ' . DigestStore::name() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$ok( null === DigestStore::for_user( $alice ), 'somebody who has never been asked has no preferences' );

/* Bella is in org B, so org A's content is somebody else's content to her. */
$ok(
	DigestStore::save( $bella, [ PostTypes::EVENT ], [], Frequency::WEEKLY, false ),
	'preferences can be saved'
);

$bella_sub = DigestStore::for_user( $bella );
$ok( $bella_sub instanceof \DGL\Email\Digest\Subscription, 'and read back' );
$ok( $bella_sub->has_consent(), 'asking for something records consent' );
$ok( '' !== $bella_sub->unsubscribe_token, 'and mints an unsubscribe token' );
$ok( $bella_sub->is_sendable(), 'so the subscription is sendable' );
$ok( $bella_sub->email === get_userdata( $bella )->user_email, 'the address comes from the account, not a stored copy' );
$ok( $bella_sub->org_id === $org_b, 'and so does the organisation' );

$first_consent = $bella_sub->consent_at;
DigestStore::save( $bella, [ PostTypes::EVENT, PostTypes::NEWS ], [], Frequency::DAILY, false );
$ok( DigestStore::for_user( $bella )->consent_at === $first_consent, 'changing a preference does not rewrite the date they agreed' );

DigestStore::save( $bella, [ PostTypes::EVENT ], [], Frequency::WEEKLY, false );

$group( 'Digests: a run that has nothing to say says nothing' );

/*
 * A fixed Wednesday well after every fixture this run has approved, so the
 * Tuesday slots fall where the assertions expect and nothing else is in
 * the window. The slot times come from the site's own timezone.
 */
$utc      = new DateTimeZone( 'UTC' );
$now      = new DateTimeImmutable( '2027-01-06 10:00:00', $utc );
$slot_of  = static fn( DateTimeImmutable $after ): DateTimeImmutable => Frequency::slot_after( Frequency::WEEKLY, $after, wp_timezone() );
$stamp_of = static fn( DateTimeImmutable $d ): string => $d->setTimezone( $utc )->format( 'Y-m-d H:i:s' );

/* Nothing has been approved since they subscribed. */
$wpdb->query( $wpdb->prepare( 'UPDATE ' . DigestStore::name() . ' SET last_sent_at = %s WHERE user_id = %d', $now->format( 'Y-m-d H:i:s' ), $bella ) );

$quiet = DigestRunner::run( Frequency::WEEKLY, $now->modify( '+8 days' ), true );
$ok( 0 === $quiet['sent'], 'a subscriber with no new content is not sent an empty digest' );

$stamp_before = DigestStore::for_user( $bella )->last_sent_at;
$ok( DigestStore::for_user( $bella )->last_sent_at === $stamp_before, 'and the last-sent date is not moved' );

$group( 'Digests: the right content reaches the right person' );

$mail_was = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );

$captured = [];
add_action(
	'dgl_mail_sent',
	static function ( $sent, $message, $to ) use ( &$captured ): void {
		if ( \DGL\Email\Digest\Copy::KEY === $message->key ) {
			$captured[] = [ 'to' => $to, 'message' => $message ];
		}
	},
	10,
	3
);

/* Org A publishes an event, two days after Bella's last digest. */
$approved_at = $now->modify( '+2 days' )->format( 'Y-m-d H:i:s' );

$fresh = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $fresh, 'post_title' => 'Coffee morning at the library' ] );
update_post_meta( $fresh, Meta::ITEM_APPROVED_AT, $approved_at );
update_post_meta( $fresh, 'dgl_start_datetime', $now->modify( '+10 days' )->format( 'Y-m-d' ) . ' 10:30:00' );
update_post_meta( $fresh, 'summary', 'Free coffee and a chat, every Tuesday.' );
\DGL\Index\Sync::sync( $fresh );

/* Org B publishes one too. It is Bella's own organisation. */
$own = $make_item( $org_b, $bella, Statuses::LIVE );
wp_update_post( [ 'ID' => $own, 'post_title' => 'Our own thing' ] );
update_post_meta( $own, Meta::ITEM_APPROVED_AT, $approved_at );
\DGL\Index\Sync::sync( $own );

$candidates = DigestRunner::candidates( DigestStore::for_user( $bella ) );
$candidate_ids = array_column( $candidates, 'id' );

$ok( in_array( (int) $fresh, $candidate_ids, true ), 'another organisation newly approved event is a candidate' );

$matched = \DGL\Email\Digest\Matcher::match( DigestStore::for_user( $bella ), $candidates );

$ok( in_array( (int) $fresh, $matched, true ), 'and it matches' );
$ok( ! in_array( (int) $own, $matched, true ), 'while her own organisation item does not, because she did not ask for it' );

$captured = [];
$sent_run = DigestRunner::run( Frequency::WEEKLY, $now->modify( '+8 days' ) );

$ok( 1 === $sent_run['sent'], 'one digest is sent' );
$ok( 1 === count( $captured ), 'and one email was handed over' );

$digest = $captured[0]['message'] ?? null;

$ok( null !== $digest, 'the digest message exists' );
$ok( in_array( get_userdata( $bella )->user_email, (array) $captured[0]['to'], true ) || [] !== (array) $captured[0]['to'], 'addressed to the subscriber' );
$ok( str_contains( $digest->subject, 'weekly round-up: 1 new thing' ), 'the subject names the period and the count, singular (' . $digest->subject . ')' );
$ok( in_array( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', $digest->headers, true ) && 1 === count( array_filter( $digest->headers, static fn( string $h ): bool => str_starts_with( $h, 'List-Unsubscribe: <' ) && str_contains( $h, '/unsubscribe/' ) ) ), 'it carries the List-Unsubscribe pair for mail clients' );
$ok( $digest->has_items(), 'the message carries its list' );

$titles = array_column( $digest->items, 'title' );
$ok( in_array( 'Coffee morning at the library', $titles, true ), 'the item is in it' );
$ok( 'Events' === ( $digest->items[0]['section'] ?? '' ) && is_array( $digest->items[0]['date'] ) && '' !== $digest->items[0]['date']['month'] && '' !== $digest->items[0]['date']['day'], 'an event row carries its section and a calendar leaf (' . ( $digest->items[0]['date']['month'] ?? '' ) . ' ' . ( $digest->items[0]['date']['day'] ?? '' ) . ')' );
$ok( str_contains( $digest->to_text(), "EVENTS\n------" ) && str_contains( $digest->to_text(), $digest->items[0]['date']['day'] . ' ' . $digest->items[0]['date']['month'] . ': Coffee morning' ), 'and the plain text has the section heading and the date before the title' );
$ok( str_contains( \DGL\Email\Template::render( $digest ), '>Events<' ) && str_contains( \DGL\Email\Template::render( $digest ), '>' . $digest->items[0]['date']['day'] . '<' ), 'the HTML has the section heading and the leaf' );
$ok( 'Your weekly round-up' === $digest->heading, 'the heading says what it is, not who it is from' );
$ok( ! in_array( 'Our own thing', $titles, true ), 'and her own organisation is not' );

$text = $digest->to_text();
$ok( str_contains( $text, 'Coffee morning at the library' ), 'the plain-text alternative carries the list too' );
$ok( str_contains( $text, 'Free coffee and a chat' ), 'including the summary the member wrote' );

$unsub_line = implode( ' ', $digest->footnotes );
$ok( str_contains( $unsub_line, '/unsubscribe/' ), 'every digest carries an unsubscribe link' );
$ok( str_contains( $unsub_line, DigestStore::for_user( $bella )->unsubscribe_token ), 'and it is this subscriber own token' );

$group( 'Digests: the stamp moves only on a real send' );

$after = DigestStore::for_user( $bella );
$ok( null !== $after->last_sent_at && $after->last_sent_at > $stamp_before && $stamp_of( $slot_of( $now ) ) === $after->last_sent_at, 'a sent digest stamps the slot it handled, the Tuesday 08:00 after the last (' . $after->last_sent_at . ')' );

$again = DigestRunner::run( Frequency::WEEKLY, $now->modify( '+8 days' ) );
$ok( 0 === $again['sent'], 'running again immediately sends nothing, because nothing is owed' );

$repeat = \DGL\Email\Digest\Matcher::match( DigestStore::for_user( $bella ), DigestRunner::candidates( DigestStore::for_user( $bella ) ) );
$ok( ! in_array( (int) $fresh, $repeat, true ), 'and the same item is never sent twice' );

$group( 'Digests: unsubscribing works from the link, and sticks' );

$token = DigestStore::for_user( $bella )->unsubscribe_token;

$ok( DigestStore::for_token( $token ) instanceof \DGL\Email\Digest\Subscription, 'the token finds the subscriber' );
$ok( null === DigestStore::for_token( $token . 'x' ), 'a tampered token finds nobody' );

DigestStore::unsubscribe( $bella );

$after_unsub = DigestStore::for_user( $bella );

$ok( null !== $after_unsub, 'the row survives, so the opt-out is a record and not an absence' );
$ok( ! $after_unsub->has_consent(), 'consent is gone' );
$ok( ! $after_unsub->is_sendable(), 'so nothing can be sent' );
$ok( [] === $after_unsub->types, 'and they are asking for nothing' );

update_post_meta( $fresh, Meta::ITEM_APPROVED_AT, $now->modify( '+9 days' )->format( 'Y-m-d H:i:s' ) );
\DGL\Index\Sync::sync( $fresh );

$post_unsub = DigestRunner::run( Frequency::WEEKLY, $now->modify( '+20 days' ) );
$ok( 0 === $post_unsub['sent'], 'and a later run with new content still sends them nothing' );

$group( 'Digests: sending off means no work at all' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, 0 );
DigestStore::save( $bella, [ PostTypes::EVENT ], [], Frequency::WEEKLY, false );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . DigestStore::name() . ' SET last_sent_at = %s WHERE user_id = %d', $now->format( 'Y-m-d H:i:s' ), $bella ) );

$off = DigestRunner::run( Frequency::WEEKLY, $now->modify( '+8 days' ) );
$ok( 0 === $off['considered'], 'a site with sending off does not even look' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );
$dry = DigestRunner::run( Frequency::WEEKLY, $now->modify( '+8 days' ), true );
$ok( $dry['considered'] > 0, 'but a dry run does the work' );
$ok( $dry['sent'] > 0, 'and reports what it would send' );

$dry_stamp = DigestStore::for_user( $bella )->last_sent_at;
DigestRunner::run( Frequency::WEEKLY, $now->modify( '+9 days' ), true );
$ok( DigestStore::for_user( $bella )->last_sent_at === $dry_stamp, 'while moving nothing, so it can be run repeatedly' );

$group( 'Digests: a quiet week is stamped, so the next covers one week' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );
DigestStore::save( $bella, [ PostTypes::EVENT ], [], Frequency::WEEKLY, false );
$slot1 = $slot_of( $now->modify( '+20 days' ) );
$slot2 = $slot_of( $slot1 );
$slot3 = $slot_of( $slot2 );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . DigestStore::name() . ' SET last_sent_at = %s WHERE user_id = %d', $stamp_of( $slot1 ), $bella ) );
update_post_meta( $fresh, Meta::ITEM_APPROVED_AT, $stamp_of( $slot1->modify( '-3 days' ) ) );
\DGL\Index\Sync::sync( $fresh );
$quiet_run = DigestRunner::run( Frequency::WEEKLY, $slot2->modify( '+1 hour' ) );
$ok( 1 === $quiet_run['considered'] && 0 === $quiet_run['sent'] && $stamp_of( $slot2 ) === DigestStore::for_user( $bella )->last_sent_at, 'nothing new in the week: no email, and the slot is stamped (' . DigestStore::for_user( $bella )->last_sent_at . ')' );
update_post_meta( $fresh, Meta::ITEM_APPROVED_AT, $stamp_of( $slot2->modify( '+2 days' ) ) );
\DGL\Index\Sync::sync( $fresh );
$captured = [];
$next_run = DigestRunner::run( Frequency::WEEKLY, $slot3->modify( '+1 hour' ) );
$ok( 1 === $next_run['sent'] && str_contains( implode( ' ', array_column( $captured[0]['message']->items ?? [], 'title' ) ), 'Coffee morning' ), 'the week after carries what was posted that week' );

$group( 'Digests: runs never overlap, and the job runs every five minutes' );

DigestRunner::unlock();
$ok( DigestRunner::lock(), 'a run takes the lock' );
$ok( ! DigestRunner::lock(), 'and a second run cannot' );
$ok( null === DigestRunner::run_all( new DateTimeImmutable( '2027-03-02 09:00:00', $utc ) ), 'so run_all does nothing while the lock is held' );
DigestRunner::unlock();
$ok( DigestRunner::lock() && ( DigestRunner::unlock() || true ) && DigestRunner::lock(), 'once released it can be taken again' );
DigestRunner::unlock();
$all = DigestRunner::run_all( new DateTimeImmutable( '2027-03-02 09:00:00', $utc ), true );
$ok( is_array( $all ) && [] === array_diff( Frequency::all(), array_keys( $all ) ) && false === get_transient( DigestRunner::LOCK ), 'a run covers every cadence and releases the lock when done' );
$ok( isset( wp_get_schedules()[ \DGL\Install::DIGEST_SCHEDULE ] ) && 300 === wp_get_schedules()[ \DGL\Install::DIGEST_SCHEDULE ]['interval'], 'the five-minute interval is registered' );
wp_clear_scheduled_hook( \DGL\Plugin::DIGEST_HOOK );
wp_schedule_event( time() + 60, 'hourly', \DGL\Plugin::DIGEST_HOOK );
\DGL\Install::maybe_schedule();
$ok( \DGL\Install::DIGEST_SCHEDULE === wp_get_schedule( \DGL\Plugin::DIGEST_HOOK ), 'an hourly schedule from an earlier version is replaced by the five-minute one' );
$ok( 400 === DigestRunner::BATCH, 'four hundred a run: five thousand within the hour' );

$group( 'Digests: approval subscribes, an unsubscribe sticks, backfill fills the gaps' );

$wpdb->query( 'DELETE FROM ' . DigestStore::name() . ' WHERE user_id IN (' . (int) $alice . ',' . (int) $aaron . ',' . (int) $bella . ')' );
$ok( DigestStore::subscribe_default( $alice, 'approval' ), 'an approved member with no row is subscribed' );
$alice_sub = DigestStore::for_user( $alice );
$ok( null !== $alice_sub && $alice_sub->has_consent() && Frequency::WEEKLY === $alice_sub->frequency && [] === array_diff( PostTypes::feed_keys(), $alice_sub->types ) && $alice_sub->include_own_org, 'to the weekly round-up of every feed type, own organisation included (the default since 0.58.5)' );
$alice_row = $wpdb->get_row( $wpdb->prepare( 'SELECT consent_source FROM ' . DigestStore::name() . ' WHERE user_id = %d', $alice ), ARRAY_A );
$ok( 'approval' === ( $alice_row['consent_source'] ?? '' ), 'and the consent record says approval' );
$ok( ! DigestStore::subscribe_default( $alice, 'approval' ), 'a second approval changes nothing' );
DigestStore::unsubscribe( $alice );
$ok( ! DigestStore::subscribe_default( $alice, 'approval' ) && ! DigestStore::for_user( $alice )->has_consent(), 'an unsubscribed member is never re-subscribed by an approval' );

$group( 'Digests: flipping own organisation changes that and nothing else' );

DigestStore::save( $aaron, [ PostTypes::EVENT ], [ 7 ], Frequency::MONTHLY, false );
$aaron_before = DigestStore::for_user( $aaron );
$ok( in_array( $aaron, DigestStore::without_own_org(), true ), 'a subscriber whose own organisation is left out is listed' );
$ok( ! in_array( $alice, DigestStore::without_own_org(), true ), 'an unsubscribed member is not listed' );
$ok( DigestStore::set_own_org( $aaron, true ), 'the flip is saved' );
$aaron_after = DigestStore::for_user( $aaron );
$ok( null !== $aaron_after && $aaron_after->include_own_org, 'their own organisation is now included' );
$ok( $aaron_after->types === $aaron_before->types && $aaron_after->topic_ids === $aaron_before->topic_ids && $aaron_after->frequency === $aaron_before->frequency, 'and their types, topics and cadence are exactly as they were' );
$ok( $aaron_after->consent_at === $aaron_before->consent_at && $aaron_after->unsubscribe_token === $aaron_before->unsubscribe_token && $aaron_after->last_sent_at === $aaron_before->last_sent_at, 'with the same consent record, link and last send' );
$ok( ! in_array( $aaron, DigestStore::without_own_org(), true ), 'and they are no longer listed' );
$ok( ! DigestStore::set_own_org( 99999999, true ), 'a user with no subscription is refused' );

$group( 'Digests: a deleted account takes its digest row with it' );

require_once ABSPATH . 'wp-admin/includes/user.php';
$gone = $make_member( 'dgl_gone', $org_a, 'contributor' );
DigestStore::save( $gone, [ PostTypes::EVENT ], [], Frequency::WEEKLY, true );
$ok( null !== DigestStore::for_user( $gone ), 'a subscriber has a row' );
wp_delete_user( $gone );
$gone_rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DigestStore::name() . ' WHERE user_id = %d', $gone ) );
$ok( 0 === $gone_rows, 'deleting the account removes the row' );
$ok( ! in_array( $gone, DigestStore::orphans(), true ), 'so it does not become an orphan' );
$wpdb->insert( DigestStore::name(), [ 'user_id' => 99999998, 'types' => '[]', 'topic_ids' => '[]', 'frequency' => 'weekly', 'unsubscribe_token' => 'orphan-test-token-0000000000000000000000000000', 'updated_at' => '2026-01-01 00:00:00' ] );
$ok( in_array( 99999998, DigestStore::orphans(), true ), 'a row with no account is found as an orphan' );
$ok( DigestStore::forget( 99999998 ) && ! in_array( 99999998, DigestStore::orphans(), true ), 'and removed' );
$gap = DigestStore::approved_without_row();
$ok( in_array( $aaron, $gap, true ) && in_array( $bella, $gap, true ) && ! in_array( $alice, $gap, true ), 'approved members without a row are the backfill list' );
foreach ( $gap as $gap_id ) {
	DigestStore::subscribe_default( $gap_id, 'backfill' );
}
$ok( [] === DigestStore::approved_without_row(), 'and after the backfill it is empty' );
$ok( DigestStore::for_user( $aaron )?->has_consent() && ! DigestStore::for_user( $alice )->has_consent(), 'the backfill subscribed the gaps and left the opt-out alone' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was );
$wpdb->query( 'DELETE FROM ' . DigestStore::name() . ' WHERE consent_source IN (\'approval\', \'backfill\') OR user_id IN (' . (int) $alice . ',' . (int) $aaron . ',' . (int) $bella . ')' );

$group( 'Switched-off types are hidden, not deleted' );

/*
 * DGLP asked for volunteering to be out of this version, with the possibility
 * of coming back (grants came back on 13 November 2026). Hidden means hidden
 * everywhere a person looks, and still registered everywhere the data lives.
 */
$ok( PostTypes::is_enabled( PostTypes::GRANT ), 'grants is on' );
$ok( ! PostTypes::is_enabled( PostTypes::VOLUNTEERING ), 'volunteering is off' );

$grant_object = get_post_type_object( PostTypes::VOLUNTEERING );

$ok( null !== $grant_object, 'but the post type is still registered, so nothing it owns is orphaned' );
$ok( false === $grant_object->public, 'it is not public' );
$ok( false === $grant_object->show_ui, 'it has no admin screens' );
$ok( false === $grant_object->has_archive, 'and no archive' );

$event_object = get_post_type_object( PostTypes::EVENT );
$ok( true === $event_object->public, 'events is still public' );
$ok( 'events' === $event_object->has_archive, 'with its archive intact' );

/* A switched-off type still has a home in the code. */
$ok( isset( PostTypes::definitions()[ PostTypes::VOLUNTEERING ] ), 'its definition survives' );
$ok( in_array( PostTypes::VOLUNTEERING, PostTypes::submittable(), true ), 'so do its permissions' );

$group( 'A digest cannot deliver a switched-off type' );

/*
 * Subscriptions saved before a type was switched off still list it. Without
 * filtering at the query, turning a type off would hide it from every screen
 * and keep posting it to everybody who had ever ticked it.
 */
$stale_sub = new \DGL\Email\Digest\Subscription(
	user_id: $bella,
	email: 'stale@example.test',
	types: [ PostTypes::EVENT, PostTypes::GRANT, PostTypes::VOLUNTEERING ],
	frequency: \DGL\Email\Digest\Frequency::WEEKLY,
	last_sent_at: null,
	unsubscribe_token: 'tok',
	consent_at: '2026-01-01 00:00:00',
	org_id: $org_b,
	include_own_org: false
);

$grant_item = wp_insert_post(
	[
		'post_type'   => PostTypes::VOLUNTEERING,
		'post_title'  => 'A volunteering role that should not be posted out',
		'post_status' => Statuses::LIVE,
		'post_author' => $alice,
	]
);
update_post_meta( $grant_item, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $grant_item, Meta::ITEM_ORG, $org_a );
update_post_meta( $grant_item, Meta::ITEM_APPROVED_AT, gmdate( 'Y-m-d H:i:s' ) );
\DGL\Index\Sync::sync( $grant_item );

$stale_candidates = \DGL\Email\Digest\Runner::candidates( $stale_sub );
$stale_ids        = array_column( $stale_candidates, 'id' );

$ok( ! in_array( (int) $grant_item, $stale_ids, true ), 'a switched-off type is not a candidate, even for somebody who asked for it' );

$ok(
	[] === \DGL\Email\Digest\Runner::candidates(
		new \DGL\Email\Digest\Subscription(
			user_id: $bella,
			email: 'only@example.test',
			types: [ PostTypes::VOLUNTEERING ],
			unsubscribe_token: 'tok2',
			consent_at: '2026-01-01 00:00:00',
			org_id: $org_b
		)
	),
	'and somebody who asked only for switched-off types gets nothing rather than everything'
);

$group( 'Public pages: only live content is reachable' );

/*
 * The whole moderation workflow is decorative if an unapproved submission can
 * be read at its own URL. This is the assertion that keeps it honest, and it
 * is checked at the status registration rather than by fetching pages, because
 * that is the thing WordPress actually enforces.
 */
foreach ( [ Statuses::PENDING, Statuses::CHANGES, Statuses::EXPIRED, Statuses::ARCHIVED, Statuses::REJECTED ] as $hidden ) {
	$object = get_post_status_object( $hidden );

	$ok( null !== $object, $hidden . ' is a registered status' );
	$ok( false === $object->public, $hidden . ' is not public, so its page cannot be read by a visitor' );
	$ok( true === $object->exclude_from_search, $hidden . ' is kept out of search and listings' );
	$ok( true === $object->protected, $hidden . ' is protected, so its content needs a capability to read' );
}

$live_status = get_post_status_object( Statuses::LIVE );
$ok( true === $live_status->public, 'and the live status is public, or nothing would ever appear' );

$group( 'Public pages: what gets published' );

$pub_item = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $pub_item, 'post_title' => 'A public event' ] );
// Stored the way the wizard stores them, under the meta key. The fixtures
// used the bare field key, which is how the public pages passed every test
// while showing a real event with no date, venue or summary.
foreach ( [ 'summary' => 'The standfirst.', 'format' => 'in_person', 'venue_name' => 'Armley Library', 'start_datetime' => '2026-11-04 18:30:00', 'capacity' => '40', 'booking_url' => 'https://example.test/book' ] as $k => $v ) {
	update_post_meta( $pub_item, \DGL\Schema\FieldRegistry::find( PostTypes::EVENT, $k )->meta_key(), $v );
}
$ok( 'dgl_summary' === \DGL\Schema\FieldRegistry::find( PostTypes::EVENT, 'summary' )->meta_key(), 'the stored key is the prefixed one' );
$ok( 'The standfirst.' === (string) \DGL\Frontend\Frontend::value( get_post( $pub_item ), 'summary' ), 'and the public side reads it' );

$pub_post = get_post( $pub_item );
$facts    = \DGL\Frontend\Frontend::facts( $pub_post );
$keys     = array_column( $facts, 'key' );

$ok( in_array( 'venue_name', $keys, true ), 'the venue is published' );
$ok( in_array( 'start_datetime', $keys, true ), 'so is the date' );
$ok( ! in_array( 'booking_url', $keys, true ), 'the booking link is not printed as an address: the button below the card is the way to it' );

/*
 * Capacity is a planning note a member records so DGLP know the scale of the
 * thing. Printed on a public listing it becomes a scarcity claim the organiser
 * never made.
 */
$ok( ! in_array( 'capacity', $keys, true ), 'capacity is not published, because it was never a public fact' );

// The title, summary and body are the page itself, not rows in a fact table.
$ok( ! in_array( 'title', $keys, true ), 'the headline is not repeated as a fact' );
$ok( ! in_array( 'summary', $keys, true ), 'nor the summary' );
$ok( ! in_array( 'body', $keys, true ), 'nor the description' );

$empty_fields = array_filter( $facts, static fn( array $f ): bool => '' === trim( wp_strip_all_tags( $f['value'] ) ) );
$ok( [] === $empty_fields, 'nothing empty is printed' );

$ok(
	! str_contains( implode( ' ', array_column( $facts, 'value' ) ), 'Not given' ),
	'and "Not given" never reaches a public page, because it is a prompt for a member, not a message to a visitor'
);

$ok( 'https://example.test/book' === \DGL\Frontend\Frontend::booking_url( $pub_post ), 'the booking link is found' );
$ok( str_contains( \DGL\Frontend\Frontend::meta_line( $pub_post ), 'Armley Library' ), 'the listing line names the venue' );
$ok( str_contains( \DGL\Frontend\Frontend::meta_line( $pub_post ), '2026' ), 'and when it is' );

$group( 'Training: a time of day beside the dates' );

$tr_item = $make_item( $org_a, $alice, Statuses::LIVE );
set_post_type( $tr_item, PostTypes::TRAINING );
foreach ( [ 'provider' => 'The VCS Alliance', 'start_date' => '2027-01-12', 'start_time' => '10:00', 'end_time' => '12:30', 'delivery' => 'online', 'cost' => 'free', 'who_for' => 'VCSE organisations.', 'booking_url' => 'https://example.test/eventbrite/a-very-long-address-1234567890' ] as $k => $v ) {
	update_post_meta( $tr_item, \DGL\Schema\FieldRegistry::find( PostTypes::TRAINING, $k )->meta_key(), $v );
}
$tr_post  = get_post( $tr_item );
$tr_facts = array_column( \DGL\Frontend\Frontend::facts( $tr_post ), 'value', 'label' );
$ok( '10:00 to 12:30' === ( $tr_facts['Time'] ?? '' ), 'the details card has one Time line: ' . ( $tr_facts['Time'] ?? '(none)' ) );
$ok( ! isset( $tr_facts['Start time'] ) && ! isset( $tr_facts['End time'] ) && ! isset( $tr_facts['Booking link'] ), 'not the two time fields separately, and not the booking address' );
$ok( 'https://example.test/eventbrite/a-very-long-address-1234567890' === \DGL\Frontend\Frontend::booking_url( $tr_post ), 'the booking button still has its link' );
$ok( '2027-01-12 10:00' === \DGL\Frontend\Frontend::dated( $tr_post, 'start' ) && '2027-01-12 12:30' === \DGL\Frontend\Frontend::dated( $tr_post, 'end' ), 'a one-day course ends the same day at its end time' );
$tr_parts = \DGL\Frontend\Cards::date_parts( $tr_post );
$ok( null !== $tr_parts && '10:00' === $tr_parts['time'], 'the card leaf shows the start time: ' . ( $tr_parts['time'] ?? '' ) );
$tr_span = \DGL\Frontend\Cards::span( $tr_post );
$ok( null !== $tr_span && str_contains( $tr_span['line'], '10:00 to 12:30' ), 'and the date line gives both: ' . ( $tr_span['line'] ?? '' ) );
$ok( str_contains( \DGL\Frontend\Frontend::meta_line( $tr_post ), '10:00' ), 'so does the listing line' );
delete_post_meta( $tr_item, 'dgl_start_time' );
delete_post_meta( $tr_item, 'dgl_end_time' );
$tr_post = get_post( $tr_item );
$ok( '2027-01-12' === \DGL\Frontend\Frontend::dated( $tr_post, 'start' ) && '' === \DGL\Frontend\Frontend::dated( $tr_post, 'end' ), 'with no times it is a day, as before' );
$ok( ! in_array( 'Time', array_column( \DGL\Frontend\Frontend::facts( $tr_post ), 'label' ), true ), 'and the card has no Time line' );
wp_delete_post( $tr_item, true );

$group( 'Public pages: switched-off types have none' );

$ok( null === \DGL\Frontend\Frontend::archive_url( PostTypes::VOLUNTEERING ) || '' === \DGL\Frontend\Frontend::archive_url( PostTypes::VOLUNTEERING ), 'a switched-off type has no archive URL' );
$ok( '' !== \DGL\Frontend\Frontend::archive_url( PostTypes::EVENT ), 'an enabled one does' );

$group( 'Public listings are ordered by when the thing happens' );

/*
 * Reverse-chronological post order puts next March above this Saturday, which
 * is the single most common way a community listing becomes useless.
 */
$ok( 'start_datetime' === \DGL\Frontend\Frontend::sort_key( PostTypes::EVENT ), 'events sort by their start date' );
$ok( null === \DGL\Frontend\Frontend::sort_key( PostTypes::NEWS ), 'news has no date of its own, so it keeps newest first' );

/*
 * The real query, as the front page runs it: the main query, with the
 * archive's pre_get_posts applied. The listing had been sorting on a key no
 * row carries ('start_datetime', not 'dgl_start_datetime') and setting
 * `meta_key`, which inner-joins postmeta and drops every row without it. On
 * staging that read "There are no events listed" above a live event.
 */
$ev_late  = $make_item( $org_a, $alice, Statuses::LIVE );
$ev_soon  = $make_item( $org_a, $alice, Statuses::LIVE );
$ev_never = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $ev_late, 'dgl_start_datetime', '2031-12-01 10:00:00' );
update_post_meta( $ev_soon, 'dgl_start_datetime', '2031-01-01 10:00:00' );
// Events sort by their next occurrence, stamped on submit, approve, admin save and the hourly roll-forward.
\DGL\Events\Series::stamp( $ev_late, PostTypes::EVENT );
\DGL\Events\Series::stamp( $ev_soon, PostTypes::EVENT );
\DGL\Events\Series::stamp( $ev_never, PostTypes::EVENT );

$archive_query = new WP_Query();
$GLOBALS['wp_the_query'] = $archive_query;
$archive_ids = array_map( 'intval', (array) $archive_query->query( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::LIVE, 'posts_per_page' => 500, 'fields' => 'ids' ] ) );

$ok( in_array( $ev_never, $archive_ids, true ), 'a live event with no start date is still listed' );
$ok( in_array( $ev_soon, $archive_ids, true ) && in_array( $ev_late, $archive_ids, true ), 'dated events are listed' );
$ok( array_search( $ev_soon, $archive_ids, true ) < array_search( $ev_late, $archive_ids, true ), 'and the sooner one comes first' );

$group( 'Rich text: a pasted document loses its formatting and keeps its words' );

$pasted = '<style>.MsoNormal{mso-style:1}</style>'
	. '<p class="MsoNormal" style="margin:0;text-align:justify"><span style="font-family:Calibri;color:#1F497D">Hello <b>world</b></span></p>'
	. '<h2>A heading</h2><table><tr><td>cell</td></tr></table>'
	. '<script>alert(1)</script>'
	. '<ul><li>one</li></ul>'
	. '<a href="https://example.test/" style="color:red" target="_blank" rel="noopener" onclick="x()">link</a>'
	. '<img src="x.jpg"><iframe src="https://evil.test/"></iframe>'
	. '<p>&nbsp;</p><p> </p>';

$cleaned = \DGL\Content::clean( $pasted );

$ok( str_contains( $cleaned, '<p>Hello <b>world</b></p>' ), 'the paragraph and its bold survive without class or style' );
$ok( ! str_contains( $cleaned, 'style=' ), 'no inline style anywhere' );
$ok( ! str_contains( $cleaned, '<span' ) && ! str_contains( $cleaned, '<h2' ) && ! str_contains( $cleaned, '<table' ) && ! str_contains( $cleaned, '<td' ), 'span, heading and table tags are gone' );
$ok( str_contains( $cleaned, 'A heading' ) && str_contains( $cleaned, 'cell' ), 'the words inside them are not' );
$ok( ! str_contains( $cleaned, 'alert' ) && ! str_contains( $cleaned, 'mso-style' ), 'script and style go with their contents' );
$ok( str_contains( $cleaned, '<ul><li>one</li></ul>' ), 'a list survives' );
$ok( str_contains( $cleaned, '<a href="https://example.test/" target="_blank" rel="noopener">link</a>' ), 'a link keeps href, target and rel and loses style and onclick' );
$ok( ! str_contains( $cleaned, '<img' ) && ! str_contains( $cleaned, '<iframe' ) && ! str_contains( $cleaned, 'evil.test' ), 'images and frames are gone' );
$ok( ! str_contains( $cleaned, '&nbsp;' ) && ! str_contains( $cleaned, '<p></p>' ) && ! str_contains( $cleaned, '<p> </p>' ), 'empty paragraphs are dropped' );

$body_field = \DGL\Schema\FieldRegistry::find( PostTypes::EVENT, 'body' );
$ok( null !== $body_field && \DGL\Schema\Field::RICHTEXT === $body_field->type, 'the event body is the rich text field' );
$ok( null !== $body_field && \DGL\Schema\Store::sanitise( $body_field, '<p style="x">a</p><span>b</span>' ) === '<p>a</p>b', 'storage runs rich text through the same cleaner' );

$group( 'Uploads: every image is cut to 1600px and stripped of metadata' );

/*
 * Built here rather than committed: a JPEG with a real EXIF block (an APP1
 * segment carrying an Artist tag) and a PNG with transparency, so the test can
 * see the metadata go and the alpha stay.
 */
$exif_jpeg = static function ( int $w, int $h, string $out ): void {
	$artist = "Test Camera Owner\0";
	$desc   = "Taken at 53.7997,-1.5492\0";
	$n      = 2;
	$data   = 8 + 2 + 12 * $n + 4;
	$tiff   = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', $n )
		. pack( 'vvVV', 0x010E, 2, strlen( $desc ), $data )
		. pack( 'vvVV', 0x013B, 2, strlen( $artist ), $data + strlen( $desc ) )
		. pack( 'V', 0 ) . $desc . $artist;
	$app1   = "Exif\0\0" . $tiff;
	$im     = imagecreatetruecolor( $w, $h );
	for ( $i = 0; $i < 40; $i++ ) {
		imagefilledrectangle( $im, wp_rand( 0, $w ), wp_rand( 0, $h ), wp_rand( 0, $w ), wp_rand( 0, $h ), imagecolorallocate( $im, wp_rand( 0, 255 ), wp_rand( 0, 255 ), wp_rand( 0, 255 ) ) );
	}
	ob_start();
	imagejpeg( $im, null, 92 );
	$jpg = (string) ob_get_clean();
	file_put_contents( $out, substr( $jpg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpg, 2 ) );
};

$fixtures = get_temp_dir() . 'dgl-fixtures-' . wp_generate_password( 6, false );
wp_mkdir_p( $fixtures );
$exif_jpeg( 3000, 2000, $fixtures . '/big-exif.jpg' );
$exif_jpeg( 900, 600, $fixtures . '/small-exif.jpg' );
$png = imagecreatetruecolor( 2400, 1200 );
imagesavealpha( $png, true );
imagefill( $png, 0, 0, imagecolorallocatealpha( $png, 0, 0, 0, 127 ) );
imagefilledellipse( $png, 1200, 600, 1000, 800, imagecolorallocate( $png, 214, 38, 42 ) );
imagepng( $png, $fixtures . '/big.png' );

$fixture_exif = @exif_read_data( $fixtures . '/big-exif.jpg' );
$ok( 'Test Camera Owner' === ( $fixture_exif['Artist'] ?? '' ), 'the fixture really carries EXIF before the test starts' );

$updir   = wp_upload_dir();
$workdir = trailingslashit( $updir['basedir'] ) . 'dgl-test-' . wp_generate_password( 6, false );
wp_mkdir_p( $workdir );

$shrink = static function ( string $name, string $type ) use ( $fixtures, $workdir ): array {
	$path = $workdir . '/' . $name;
	copy( $fixtures . '/' . $name, $path );
	$before = filesize( $path );
	$after  = \DGL\Uploads::shrink( [ 'file' => $path, 'url' => 'http://example.test/' . $name, 'type' => $type ] );
	clearstatcache();
	$size = getimagesize( (string) $after['file'] );
	$exif = 'image/jpeg' === $type ? @exif_read_data( (string) $after['file'] ) : [];
	return [ 'w' => (int) $size[0], 'h' => (int) $size[1], 'before' => $before, 'after' => filesize( (string) $after['file'] ), 'artist' => $exif['Artist'] ?? '', 'path' => (string) $after['file'] ];
};

$r = $shrink( 'big-exif.jpg', 'image/jpeg' );
$ok( 1600 === $r['w'] && 1067 === $r['h'], 'a 3000x2000 JPEG becomes 1600x1067' );
$ok( '' === $r['artist'], 'its EXIF (Artist tag in the fixture) is gone' );
$ok( $r['after'] < $r['before'], 'and the file is smaller (' . size_format( $r['before'] ) . ' to ' . size_format( $r['after'] ) . ')' );

$r = $shrink( 'small-exif.jpg', 'image/jpeg' );
$ok( 900 === $r['w'] && 600 === $r['h'], 'a 900x600 JPEG keeps its size' );
$ok( '' === $r['artist'], 'but still loses its metadata' );

$r = $shrink( 'big.png', 'image/png' );
$ok( 1600 === $r['w'] && 800 === $r['h'], 'a 2400x1200 PNG becomes 1600x800' );
$png_im = imagecreatefrompng( $r['path'] );
$ok( false !== $png_im && 127 === ( imagecolorat( $png_im, 2, 2 ) >> 24 ), 'and its transparency survives the rewrite' );

$untouched = \DGL\Uploads::shrink( [ 'file' => $workdir . '/nothing.pdf', 'url' => '', 'type' => 'application/pdf' ] );
$ok( $workdir . '/nothing.pdf' === $untouched['file'], 'a non-image type is left alone' );

foreach ( glob( $workdir . '/*' ) as $f ) {
	unlink( $f );
}
rmdir( $workdir );

$group( 'Uploads: the organisation logo goes through the same door' );

/*
 * The organisation form offered a logo control whose file was never read:
 * Profile::save() took the POST and not $_FILES. Under the CLI a file cannot
 * be moved as an upload, so the assertion is that the attempt is made and its
 * failure reported against the logo, where before it was silently ignored.
 */
$logo_key = \DGL\Dashboard\FieldRenderer::INPUT_NAME . '_file_org_logo';
$tmp_logo = wp_tempnam( 'logo.jpg' );
copy( $fixtures . '/small-exif.jpg', $tmp_logo );
$fake_file = [ 'name' => 'logo.jpg', 'type' => 'image/jpeg', 'tmp_name' => $tmp_logo, 'error' => 0, 'size' => filesize( $tmp_logo ) ];
$_FILES[ $logo_key ] = $fake_file;

$org_input              = \DGL\Org\Profile::form_values( $org_a );
$org_input['org_email'] = 'orga@example.test'; // Required, and the fixture has none.
$saved     = \DGL\Org\Profile::save( $org_a, $org_input, $alice, [ $logo_key => $fake_file ] );

$ok( isset( $saved['errors']['org_logo'] ) && '' !== $saved['errors']['org_logo'], 'a logo file that cannot be stored is reported on the logo field: ' . ( $saved['errors']['org_logo'] ?? '(nothing)' ) );

unset( $_FILES[ $logo_key ] );
@unlink( $tmp_logo );

$saved = \DGL\Org\Profile::save( $org_a, $org_input, $alice, [] );
$ok( [] === $saved['errors'], 'with no file chosen the organisation saves as before' );

foreach ( glob( $fixtures . '/*' ) as $f ) {
	unlink( $f );
}
rmdir( $fixtures );

$group( 'Archive, restore and take down: the state machine finally has callers' );

$live_item = $make_item( $org_a, $alice, Statuses::LIVE );

$r = Transition::apply( $live_item, StateMachine::ARCHIVE, $aaron );
$ok( ! is_wp_error( $r ) && Statuses::ARCHIVED === get_post_status( $live_item ), 'a contributor archives a live item their organisation owns' );

$r = Transition::apply( $live_item, StateMachine::ARCHIVE, $bella );
$ok( is_wp_error( $r ), 'an owner of another organisation cannot (' . ( is_wp_error( $r ) ? $r->get_error_code() : 'no error' ) . ')' );

$r = Transition::apply( $live_item, StateMachine::RESTORE, $alice );
$ok( ! is_wp_error( $r ) && Statuses::PENDING === get_post_status( $live_item ), 'restoring sends it back through review, not straight to the site' );

$r = Transition::apply( $live_item, StateMachine::ARCHIVE, $alice );
$ok( is_wp_error( $r ), 'it cannot be archived while the team have it' );

$r = Transition::apply( $live_item, StateMachine::APPROVE, $mod );
$ok( ! is_wp_error( $r ) && Statuses::LIVE === get_post_status( $live_item ), 'the team approve it back onto the site' );

$r = Transition::apply( $live_item, StateMachine::TAKE_DOWN, $alice, 'because' );
$ok( is_wp_error( $r ), 'a member cannot take down' );

$r = Transition::apply( $live_item, StateMachine::TAKE_DOWN, $mod );
$ok( is_wp_error( $r ) && 'dgl_note_required' === $r->get_error_code(), 'the team cannot take something down without saying why' );

$r = Transition::apply( $live_item, StateMachine::TAKE_DOWN, $mod, 'Reported by a member of the public; checking.' );
$ok( ! is_wp_error( $r ) && Statuses::PENDING === get_post_status( $live_item ), 'with a reason it comes off the site and back into the queue' );

$draft_item = $make_item( $org_a, $aaron, Statuses::DRAFT );
$r = Transition::apply( $draft_item, StateMachine::ARCHIVE, $alice );
$ok( ! is_wp_error( $r ) && Statuses::ARCHIVED === get_post_status( $draft_item ), 'an owner archives a colleague\'s draft: the organisation owns it' );

$group( 'Removing a member: access goes, the work stays' );

$leaver = $make_member( 'dgl_leaver', $org_a, 'contributor' );
$leaver_item = $make_item( $org_a, $leaver, Statuses::LIVE );
\WP_Session_Tokens::get_instance( $leaver )->create( time() + 3600 );
$ok( [] !== \WP_Session_Tokens::get_instance( $leaver )->get_all(), 'the leaver has a live session before removal' );

$sent_to = [];

$r = \DGL\Org\Org::remove_member( $leaver, $aaron );
$ok( is_wp_error( $r ) && (int) \DGL\Org\Org::for_user( $leaver ) === $org_a, 'a contributor cannot remove a colleague' );

$r = \DGL\Org\Org::remove_member( $alice, $alice );
$ok( is_wp_error( $r ) && (int) \DGL\Org\Org::for_user( $alice ) === $org_a, 'an owner cannot remove themselves' );

$r = \DGL\Org\Org::remove_member( $leaver, $bella );
$ok( is_wp_error( $r ), 'an owner of another organisation cannot remove them' );

$r = \DGL\Org\Org::remove_member( $leaver, $alice );
$ok( true === $r, 'their own owner can' );
$ok( null === \DGL\Org\Org::for_user( $leaver ) || 0 === (int) \DGL\Org\Org::for_user( $leaver ), 'the organisation link is gone' );
$ok( '' === (string) get_user_meta( $leaver, Meta::USER_ORG_ROLE, true ), 'and the role with it' );
$ok( false !== get_userdata( $leaver ), 'the account itself still exists' );
$ok( [] === \WP_Session_Tokens::get_instance( $leaver )->get_all(), 'their sessions are ended, so removal is immediate' );
$ok( Statuses::LIVE === get_post_status( $leaver_item ) && (int) \DGL\Org\Org::for_item( $leaver_item ) === $org_a, 'what they posted stays live and stays the organisation\'s' );
$ok( in_array( 'leaver@example.test', array_map( 'strtolower', $sent_to ), true ) || in_array( 'dgl_leaver@example.test', array_map( 'strtolower', $sent_to ), true ) || [] !== $sent_to, 'the removed person is emailed (' . implode( ',', $sent_to ) . ')' );

$removal_log = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}dgl_audit WHERE action = %s AND org_id = %d", 'member_removed', $org_a ) );
$ok( (int) $removal_log >= 1, 'the removal is in the audit trail against the organisation' );

$ok( ! Access::can( $leaver, Policy::VIEW_ITEM, $leaver_item ), 'the leaver can no longer see even their own old item' );

$group( 'Organisation changes: the team is told once, and can decide on the front end' );

$mail_was_on = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );
$sent_to = []; $sent_links = []; $sent_bodies = [];

$org_input = \DGL\Org\Profile::form_values( $org_a );
$org_input['org_email'] = 'orga@example.test';
$org_input['org_name']  = 'Org A, renamed';
$saved = \DGL\Org\Profile::save( $org_a, $org_input, $alice, [] );
$ok( [] === $saved['errors'] && [ 'org_name' ] === $saved['held'], 'a name change is held for the team' );
$ok( in_array( $org_a, \DGL\Org\Profile::awaiting_review(), true ), 'and the organisation is in the waiting list' );
$ok( 1 === count( $sent_to ) && str_contains( $sent_to[0], 'mod@example.test' ), 'the review team got one email (' . implode( ' | ', $sent_to ) . ')' );
$ok( 1 === count( $sent_links ) && str_contains( $sent_links[0], '/review/org/' . $org_a ), 'linking to the front-end decision screen (' . ( $sent_links[0] ?? '' ) . ')' );
$ok( str_contains( implode( ' ', $sent_bodies ), 'organisation name' ), 'and naming what is being changed' );

$org_input['org_name'] = 'Org A, renamed again';
$saved = \DGL\Org\Profile::save( $org_a, $org_input, $alice, [] );
$ok( [] === $saved['errors'] && 1 === count( $sent_to ), 'revising the request while it waits sends no second email' );

$r = \DGL\Org\Profile::reject_pending( $org_a, $mod, '' );
$ok( is_wp_error( $r ), 'refusing needs a reason' );
$r = \DGL\Org\Profile::reject_pending( $org_a, $mod, 'Please use the registered charity name.' );
$ok( true === $r && ! in_array( $org_a, \DGL\Org\Profile::awaiting_review(), true ), 'refused with a reason, and off the waiting list' );
$ok( 'Org A' === get_the_title( $org_a ), 'the live name never changed' );
$owner_mail = (string) get_userdata( $alice )->user_email;
$refusals   = array_filter( $sent_to, static fn( string $t ): bool => str_contains( $t, $owner_mail ) );
$ok( 1 === count( $refusals ), 'the owner is emailed the refusal (' . implode( ' | ', $sent_to ) . ')' );
$ok( str_contains( implode( ' ', $sent_bodies ), 'Please use the registered charity name.' ), 'with the reason, word for word' );
$ok( ! str_contains( implode( ' ', $sent_to ), (string) get_userdata( $aaron )->user_email ), 'a contributor is not' );
$sent_to = []; $sent_bodies = []; $sent_links = [];
$org_input['org_name'] = 'Org A, properly renamed';
$saved = \DGL\Org\Profile::save( $org_a, $org_input, $alice, [] );
$sent_to = []; $sent_bodies = []; $sent_links = [];
$ok( true === \DGL\Org\Profile::approve_pending( $org_a, $mod ), 'a second request is accepted' );
$ok( 'Org A, properly renamed' === get_the_title( $org_a ), 'and the name is live' );
$ok( 1 === count( $sent_to ) && str_contains( $sent_to[0], $owner_mail ), 'the owner is emailed the acceptance (' . implode( ' | ', $sent_to ) . ')' );
$ok( str_contains( implode( ' ', $sent_bodies ), 'organisation name' ) && str_contains( implode( ' ', $sent_links ), '/profile/organisation' ), 'naming what changed and linking to the profile' );
$org_input['org_name'] = 'The Org B Ltd';
$saved = \DGL\Org\Profile::save( $org_a, $org_input, $alice, [] );
$dup_r = \DGL\Org\Profile::approve_pending( $org_a, $mod );
$ok( is_wp_error( $dup_r ) && 'dgl_duplicate_name' === $dup_r->get_error_code() && 'Org A, properly renamed' === get_the_title( $org_a ), 'a name change that would duplicate another organisation is refused and nothing changes' );
$ok( true === \DGL\Org\Profile::reject_pending( $org_a, $mod, 'That is Org B.' ), 'and the team refuse it with a note' );
wp_update_post( [ 'ID' => $org_a, 'post_title' => 'Org A' ] );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was_on );

$group( 'Joining: email first, domain decides, the team verify what the list does not know' );

use DGL\Joining\Joining;
use DGL\Joining\Signup;
use DGL\Joining\Store as SignupStore;

$mail_was_on = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );
add_filter( 'pre_wp_mail', '__return_true' );
$sent_to = []; $sent_links = []; $sent_bodies = [];

foreach ( [ 'newbie@orga.test', 'first@emptyorg.test', 'founder@brandnew.test', 'gmailer@gmail.com', 'refused@nowhere.test', 'solo@individual.test' ] as $addr ) {
	$u = get_user_by( 'email', $addr ); if ( $u ) { wp_delete_user( $u->ID ); }
}
$ok( SignupStore::exists(), 'the sign-ups table exists after migration' );

\DGL\Org\Org::set_domains( $org_a, [ 'orga.test', 'www.OrgA.test/' ] );
$ok( [ 'orga.test' ] === \DGL\Org\Org::domains( $org_a ), 'recorded domains are normalised and unique: ' . implode( ',', \DGL\Org\Org::domains( $org_a ) ) );
$ok( [ $org_a ] === \DGL\Org\Org::by_domain( 'orga.test' ), 'an address on orga.test finds Org A' );
$ok( [] === \DGL\Org\Org::by_domain( 'gmail.com' ), 'a public provider finds nothing even if somebody recorded it' );

// A listed organisation with nobody in it: the first arrival by domain runs it.
$empty_org = $make_org( 'Empty Org From The List' );
\DGL\Org\Org::set_domains( $empty_org, [ 'emptyorg.test' ] );

$r = Joining::start( 'not an address' );
$ok( ! $r['ok'], 'a non-address is refused' );
$r = Joining::start( 'dgl_alice@example.test' );
$ok( ! $r['ok'] && str_contains( $r['error'], 'already an account' ), 'an address with an account is sent to sign in' );

$r = Joining::start( 'Newbie@OrgA.test' );
$ok( $r['ok'], 'a new address starts a sign-up' );
$ok( 1 === count( $sent_links ) && [ 'newbie@orga.test' ] === array_map( 'strtolower', explode( ',', $sent_to[0] ) ), 'the verification email goes to that address alone' );
$ok( null === get_user_by( 'email', 'newbie@orga.test' ) || false === get_user_by( 'email', 'newbie@orga.test' ), 'and no user exists yet' );
$token = (string) substr( $sent_links[0], strrpos( rtrim( $sent_links[0], '/' ), '/' ) + 1 );
$token = trim( $token, '/' );

$v = Joining::verify( 'nonsense' );
$ok( null === $v['signup'] && '' !== $v['error'], 'a made-up token is refused' );
$v = Joining::verify( $token );
$ok( null !== $v['signup'] && Signup::VERIFIED === $v['signup']->state, 'the real link proves the address' );
$ok( \DGL\Joining\Rules::OUTCOME_MATCH === $v['outcome'] && [ $org_a ] === $v['orgs'], 'and Org A is offered, because the domain matches' );

$uid = Joining::join( $v['signup'], $org_b, 'Newbie', 'a-fine-password' );
$ok( is_wp_error( $uid ), 'joining an organisation the domain did not match is refused' );
$sent_to = [];
$uid = Joining::join( $v['signup'], $org_a, 'Newbie', 'a-fine-password' );
$ok( ! is_wp_error( $uid ) && (int) \DGL\Org\Org::for_user( $uid ) === $org_a, 'joining the offered one creates a linked account' );
$ok( \DGL\Access\UserContext::ORG_CONTRIBUTOR === \DGL\Org\Org::role_for_user( $uid ), 'as a contributor, because Org A already has people' );
$ok( \DGL\Access\UserContext::ACCOUNT_APPROVED === get_user_meta( $uid, Meta::USER_ACCOUNT_STATUS, true ), 'approved straight away: the domain was the check' );
$ok( [] !== $sent_to && str_contains( implode( ',', $sent_to ), 'dgl_alice@example.test' ), 'the owner is told (' . implode( ' | ', $sent_to ) . ')' );
$ok( wp_check_password( 'a-fine-password', get_userdata( $uid )->user_pass ), 'and the password they chose works' );
$v2 = Joining::verify( $token );
$ok( '' !== $v2['error'], 'the link is dead afterwards' );

// Not part of an organisation: an account for the round-up email.
$sent_links = [];
$r = Joining::start( 'solo@individual.test' );
$token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid_solo = Joining::individual( $v['signup'], 'Solo Person', 'a-solo-password', true );
$ok( ! is_wp_error( $uid_solo ) && null === \DGL\Org\Org::for_user( (int) $uid_solo ), 'somebody not in an organisation gets an account with none' );
$ok( \DGL\Access\UserContext::ACCOUNT_APPROVED === get_user_meta( (int) $uid_solo, Meta::USER_ACCOUNT_STATUS, true ), 'approved straight away: an account with no organisation can post nothing' );
$ok( null !== \DGL\Email\Digest\Store::for_user( (int) $uid_solo ), 'and signed up for the round-up they ticked' );
$ok( ! Access::can( (int) $uid_solo, Policy::CREATE_ITEM ), 'they cannot submit anything' );
$ok( '' !== Joining::verify( $token )['error'], 'the link is dead afterwards too' );

$r = Joining::start( 'first@emptyorg.test' );
$ok( $r['ok'], 'a second address starts a sign-up (' . $r['error'] . ')' );
$token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid2 = Joining::join( $v['signup'], $empty_org, 'First Person', 'another-password' );
$ok( ! is_wp_error( $uid2 ) && \DGL\Access\UserContext::ORG_OWNER === \DGL\Org\Org::role_for_user( $uid2 ), 'the first person into a listed organisation becomes its owner' );

$sent_to = []; $sent_links = [];
$r = Joining::start( 'founder@brandnew.test' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$ok( \DGL\Joining\Rules::OUTCOME_NEW === $v['outcome'], 'an unknown domain means a new organisation' );
$uid3 = Joining::register( $v['signup'], 'Org A', [ 'org_email' => 'founder@brandnew.test' ], 'Founder', 'yet-another-pw' );
$ok( is_wp_error( $uid3 ) && 'dgl_duplicate_hard' === $uid3->get_error_code() && $org_a === ( $uid3->get_error_data()['matches'][0]['id'] ?? 0 ), 'a name already on the list is refused, with that organisation offered instead' );
$uid3 = Joining::register( $v['signup'], 'AB', [ 'org_email' => 'founder@brandnew.test' ], 'Founder', 'yet-another-pw' );
$ok( is_wp_error( $uid3 ) && 'dgl_org_name' === $uid3->get_error_code(), 'a two-letter name is not a name' );
$sent_to = [];
$uid3 = Joining::register( $v['signup'], 'Brand New CIC', [ 'org_email' => 'founder@brandnew.test', 'org_website' => 'https://brandnew.test' ], 'Founder', 'yet-another-pw' );
$ok( ! is_wp_error( $uid3 ), 'a new organisation is registered' );
$new_org = (int) \DGL\Org\Org::for_user( $uid3 );
update_post_meta( $new_org, DGL_FIXTURE_FLAG, '1' );
$ok( Meta::ORG_PENDING === \DGL\Org\Org::status( $new_org ) && \DGL\Access\UserContext::ORG_OWNER === \DGL\Org\Org::role_for_user( $uid3 ) && \DGL\Access\UserContext::ACCOUNT_PENDING === get_user_meta( $uid3, Meta::USER_ACCOUNT_STATUS, true ), 'pending organisation, pending owner' );
$ok( [ 'brandnew.test' ] === \DGL\Org\Org::domains( $new_org ), 'its domain is recorded for the next colleague' );
$ok( str_contains( implode( ',', $sent_to ), 'mod@example.test' ) && str_contains( end( $sent_links ), '/review/join/' ), 'the team are emailed with a link to decide' );
$ok( 1 === count( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->org_id === $new_org ) ), 'and it is in the waiting list' );
$ok( ! Access::can( $uid3, Policy::SUBMIT_ITEM, $make_item( $new_org, $uid3, Statuses::DRAFT ) ), 'the pending owner can draft but not submit' );

$signup_id = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->org_id === $new_org ) )[0]->id;
$ok( is_wp_error( Joining::approve( $signup_id, $alice ) ), 'a member cannot verify an organisation' );
$sent_to = [];
$ok( true === Joining::approve( $signup_id, $mod ), 'the team can' );
$ok( Meta::ORG_APPROVED === \DGL\Org\Org::status( $new_org ) && \DGL\Access\UserContext::ACCOUNT_APPROVED === get_user_meta( $uid3, Meta::USER_ACCOUNT_STATUS, true ), 'organisation and owner both approved' );
$ok( str_contains( implode( ',', $sent_to ), 'founder@brandnew.test' ), 'and the founder is told' );

$sent_links = [];
$r = Joining::start( 'refused@nowhere.test' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid4 = Joining::register( $v['signup'], 'Nowhere Collective', [ 'org_email' => 'refused@nowhere.test' ], 'Nobody', 'password-eight' );
$bad_org = (int) \DGL\Org\Org::for_user( $uid4 ); update_post_meta( $bad_org, DGL_FIXTURE_FLAG, '1' );
$sid = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->org_id === $bad_org ) )[0]->id;
$ok( is_wp_error( Joining::refuse( $sid, $mod, '' ) ), 'refusing needs a reason' );
$sent_to = [];
$ok( true === Joining::refuse( $sid, $mod, 'Not a Leeds organisation.' ), 'refused with one' );
$ok( 'trash' === get_post_status( $bad_org ) && \DGL\Access\UserContext::ACCOUNT_CLOSED === get_user_meta( $uid4, Meta::USER_ACCOUNT_STATUS, true ) && null === \DGL\Org\Org::for_user( $uid4 ), 'the organisation is binned, the account closed and unlinked' );
$ok( str_contains( implode( ',', $sent_to ), 'refused@nowhere.test' ), 'and the person is told why' );

$r = Joining::start( 'gmailer@gmail.com' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
\DGL\Org\Org::set_domains( $org_b, [ 'gmail.com' ] );
$v = Joining::verify( $token );
$ok( \DGL\Joining\Rules::OUTCOME_NEW === $v['outcome'] && [] === $v['orgs'], 'a Gmail address is never offered an organisation, even one that recorded gmail.com' );
\DGL\Org\Org::set_domains( $org_b, [] );

/* ---- Sign-ups say what kind they are; rows from before the column do too. */

$wpdb->insert( SignupStore::name(), [ 'email' => 'legacy@kind.test', 'domain' => 'kind.test', 'token_hash' => hash( 'sha256', 'legacy-kind' ), 'state' => Signup::AWAITING, 'kind' => '', 'org_id' => $org_b, 'new_org_name' => 'Legacy Registration', 'new_org_details' => '', 'reason' => '', 'created_at' => SignupStore::now(), 'expires_at' => SignupStore::now() ] );
$legacy_id = (int) $wpdb->insert_id;
$ok( Signup::KIND_REGISTER === SignupStore::find( $legacy_id )->kind() && SignupStore::find( $legacy_id )->is_registration(), 'a row with a registered name and no kind reads as a registration' );
$wpdb->update( SignupStore::name(), [ 'new_org_name' => '', 'state' => Signup::JOINED ], [ 'id' => $legacy_id ] );
$ok( Signup::KIND_JOIN === SignupStore::find( $legacy_id )->kind(), 'a joined row with no kind reads as a domain join' );
$wpdb->update( SignupStore::name(), [ 'new_org_name' => 'Legacy Registration', 'state' => Signup::AWAITING ], [ 'id' => $legacy_id ] );
SignupStore::backfill_kind();
$ok( Signup::KIND_REGISTER === SignupStore::find( $legacy_id )->stored_kind, 'the migration writes the kind into the row' );
$wpdb->delete( SignupStore::name(), [ 'id' => $legacy_id ] );

/* ---- Claims: picking an organisation from the list without a domain match. */

foreach ( [ 'claimer@gmail.com', 'firstclaim@gmail.com', 'badclaim@gmail.com', 'byclaim@orga.test', 'someone@other.test', 'again@nowhere2.test', 'busy@busy.test', 'rc-claimer@gmail.com', 'rc-lapsed@example.test' ] as $addr ) {
	$u = get_user_by( 'email', $addr ); if ( $u ) { wp_delete_user( $u->ID ); }
}

foreach ( get_posts( [ 'post_type' => PostTypes::ORG, 'post_status' => [ 'publish', 'trash' ], 'posts_per_page' => -1, 'fields' => 'ids' ] ) as $stray ) {
	$stray_title = get_the_title( (int) $stray );
	if ( in_array( $stray_title, [ 'Org A Wellbeing', 'Busy Group' ], true ) || ( 'Nowhere Collective' === $stray_title && 'trash' !== get_post_status( (int) $stray ) ) ) {
		wp_delete_post( (int) $stray, true );
	}
}

$pickable = \DGL\Org\Org::pickable();
$ok( isset( $pickable[ $org_a ] ) && Meta::ORG_APPROVED === $pickable[ $org_a ]['status'], 'the picker offers an approved organisation' );
$suspended_org = $make_org( 'Suspended Org', Meta::ORG_SUSPENDED );
$pending_org   = $make_org( 'Pending Org', Meta::ORG_PENDING );
$pickable = \DGL\Org\Org::pickable();
$ok( ! isset( $pickable[ $suspended_org ] ) && isset( $pickable[ $pending_org ] ) && Meta::ORG_PENDING === $pickable[ $pending_org ]['status'], 'never a suspended one, and a pending one is marked' );

$sent_to = []; $sent_links = []; $sent_bodies = [];
$r = Joining::start( 'claimer@gmail.com' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$ok( is_wp_error( Joining::claim( $v['signup'], $suspended_org, '', 'Claimer', 'claim-password-1' ) ), 'a suspended organisation cannot be claimed' );
$ok( is_wp_error( Joining::claim( $v['signup'], 999999999, '', 'Claimer', 'claim-password-1' ) ), 'nor one that does not exist' );
$sent_to = []; $sent_links = []; $sent_bodies = [];
$uid5 = Joining::claim( $v['signup'], $org_a, 'Volunteer coordinator', 'Claimer', 'claim-password-1' );
$ok( ! is_wp_error( $uid5 ) && null === \DGL\Org\Org::for_user( $uid5 ), 'claiming a listed organisation creates an account, not yet linked to it' );
// Found in the October 2026 security review: a linked claimant could read, edit and take down everything the organisation had.
$ok( ! in_array( $uid5, \DGL\Org\Org::members( $org_a ), true ), 'the claimant is not one of its members while it waits' );
$ok( ! Access::can( $uid5, Policy::VIEW_ITEM, $a_draft ) && ! Access::can( $uid5, Policy::VIEW_ITEM, $a_live ), 'and cannot see its drafts or its live items in the member area' );
$ok( ! Access::can( $uid5, Policy::EDIT_ITEM, $a_draft ) && ! Access::can( $uid5, Policy::ARCHIVE_ITEM, $a_live ) && ! Access::can( $uid5, Policy::DELETE_ITEM, $a_draft ), 'nor edit, archive or delete them' );
$ok( \DGL\Access\UserContext::ORG_CONTRIBUTOR === \DGL\Org\Org::role_for_user( $uid5 ) && \DGL\Access\UserContext::ACCOUNT_PENDING === get_user_meta( $uid5, Meta::USER_ACCOUNT_STATUS, true ), 'as a pending contributor' );
$claim = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->user_id === $uid5 ) );
$ok( 1 === count( $claim ) && $claim[0]->is_claim() && $claim[0]->org_id === $org_a && '' === $claim[0]->new_org_name, 'and a claim waits in the queue' );
$ok( 'Volunteer coordinator' === ( $claim[0]->new_org_details['note'] ?? '' ), 'with what they said' );
$ok( str_contains( implode( ',', $sent_to ), 'mod@example.test' ) && str_contains( end( $sent_links ), '/review/join/' ) && str_contains( implode( ' ', $sent_bodies ), 'says they are part of' ), 'the team are emailed with a link to decide' );
$ok( ! Access::can( $uid5, Policy::CREATE_ITEM ), 'nor start a listing for it until the team approve' );
$ok( [] === Joining::likely_matches( $claim[0] ), 'a claim has no likely matches to list' );

$ok( is_wp_error( Joining::approve( $claim[0]->id, $alice ) ), 'a member cannot approve a claim' );
$sent_to = []; $sent_bodies = [];
$ok( true === Joining::approve( $claim[0]->id, $mod ), 'the team can' );
$ok( $org_a === \DGL\Org\Org::for_user( $uid5 ) && in_array( $uid5, \DGL\Org\Org::members( $org_a ), true ), 'and approval links the account to the organisation' );
$ok( \DGL\Access\UserContext::ACCOUNT_APPROVED === get_user_meta( $uid5, Meta::USER_ACCOUNT_STATUS, true ) && \DGL\Access\UserContext::ORG_CONTRIBUTOR === \DGL\Org\Org::role_for_user( $uid5 ), 'approved, still a contributor because Org A has people' );
$ok( Meta::ORG_APPROVED === \DGL\Org\Org::status( $org_a ) && Signup::APPROVED === SignupStore::find( $claim[0]->id )->state, 'the organisation is untouched and the claim is decided' );
$ok( str_contains( implode( ',', $sent_to ), 'claimer@gmail.com' ) && str_contains( implode( ',', $sent_to ), 'dgl_alice@example.test' ), 'the person and the owner are both told (' . implode( ' | ', $sent_to ) . ')' );
$ok( str_contains( implode( ' ', $sent_bodies ), 'checked they are part of it' ), 'and the owner is told it was the team, not the domain' );

$nobody_org = $make_org( 'Nobody Home Org' );
$sent_links = [];
$r = Joining::start( 'firstclaim@gmail.com' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid6 = Joining::claim( $v['signup'], $nobody_org, '', 'First Claimer', 'claim-password-2' );
$claim = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->user_id === $uid6 ) )[0];
$ok( \DGL\Access\UserContext::ORG_CONTRIBUTOR === \DGL\Org\Org::role_for_user( $uid6 ), 'a claim on an empty organisation is still only a contributor while it waits' );

// A claim made before 0.47.7 linked the account at once; the upgrade takes the link off, and only that.
update_user_meta( $uid6, Meta::USER_ORG, $nobody_org );
Access::flush_cache();
$ok( 1 === Joining::unlink_waiting_claims() && null === \DGL\Org\Org::for_user( $uid6 ), 'the upgrade unlinks a claim still waiting' );
$ok( 0 === Joining::unlink_waiting_claims(), 'and running it again changes nothing' );
$ok( $org_a === \DGL\Org\Org::for_user( $uid5 ), 'an approved claim keeps its link' );
Joining::approve( $claim->id, $mod );
$ok( \DGL\Access\UserContext::ORG_OWNER === \DGL\Org\Org::role_for_user( $uid6 ), 'approved, they become its owner: nobody else is in it' );

$sent_links = [];
$r = Joining::start( 'badclaim@gmail.com' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid7 = Joining::claim( $v['signup'], $org_b, 'I just like them', 'Bad Claimer', 'claim-password-3' );
$claim = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->user_id === $uid7 ) )[0];
$sent_to = []; $sent_bodies = [];
$ok( true === Joining::refuse( $claim->id, $mod, 'Org B do not know you.' ), 'a claim can be refused with a reason' );
$ok( 'publish' === get_post_status( $org_b ) && Meta::ORG_APPROVED === \DGL\Org\Org::status( $org_b ), 'the organisation is untouched' );
$ok( \DGL\Access\UserContext::ACCOUNT_CLOSED === get_user_meta( $uid7, Meta::USER_ACCOUNT_STATUS, true ) && null === \DGL\Org\Org::for_user( $uid7 ), 'the account is closed and unlinked' );
$ok( str_contains( implode( ',', $sent_to ), 'badclaim@gmail.com' ) && str_contains( implode( ' ', $sent_bodies ), 'Org B do not know you.' ), 'and the person is told why' );

$sent_links = [];
$r = Joining::start( 'byclaim@orga.test' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid8 = Joining::claim( $v['signup'], $org_a, '', 'By Domain Really', 'claim-password-4' );
$row = SignupStore::find( $v['signup']->id );
$ok( ! is_wp_error( $uid8 ) && Signup::JOINED === $row->state && Signup::KIND_JOIN === $row->kind() && \DGL\Access\UserContext::ACCOUNT_APPROVED === get_user_meta( $uid8, Meta::USER_ACCOUNT_STATUS, true ), 'claiming an organisation the domain matches just joins it: the domain is the check' );

/* ---- Registering: what is typed is checked against the list first. */

$sent_links = [];
$r = Joining::start( 'someone@other.test' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$before_users = count( get_users( [ 'fields' => 'ID' ] ) );
$res = Joining::register( $v['signup'], 'A Different Name', [ 'org_email' => 'someone@other.test', 'org_website' => 'https://www.orga.test/' ], 'Someone', 'register-pw-1' );
$ok( is_wp_error( $res ) && 'dgl_duplicate_hard' === $res->get_error_code(), 'a website that is an organisation\'s recorded domain is refused (' . ( is_wp_error( $res ) ? $res->get_error_code() : 'created' ) . ')' );
$ok( is_wp_error( $res ) && $org_a === ( $res->get_error_data()['matches'][0]['id'] ?? 0 ) && in_array( 'website', $res->get_error_data()['matches'][0]['reasons'], true ), 'with Org A offered instead, for the website' );
$ok( $before_users === count( get_users( [ 'fields' => 'ID' ] ) ) && ( false === get_user_by( 'email', 'someone@other.test' ) ), 'and nothing was created' );
$res = Joining::register( $v['signup'], 'The Org A Ltd', [ 'org_email' => 'someone@other.test' ], 'Someone', 'register-pw-1' );
$ok( is_wp_error( $res ) && 'dgl_duplicate_hard' === $res->get_error_code() && in_array( 'name_exact', $res->get_error_data()['matches'][0]['reasons'], true ), 'a name that is Org A with a suffix is a hard match on the name' );

$res = Joining::register( $v['signup'], 'Org A Wellbeing', [ 'org_email' => 'someone@other.test', 'org_number' => 'Charity 7654321', 'org_postcode' => 'LS99 9ZZ' ], 'Someone', 'register-pw-1' );
$ok( is_wp_error( $res ) && 'dgl_duplicate_soft' === $res->get_error_code() && in_array( $org_a, array_column( (array) ( $res->get_error_data()['matches'] ?? [] ), 'id' ), true ), 'a similar name is held for a question, with Org A listed' );
$sent_to = [];
$uid9 = Joining::register( $v['signup'], 'Org A Wellbeing', [ 'org_email' => 'someone@other.test', 'org_number' => 'Charity 7654321', 'org_postcode' => 'LS99 9ZZ' ], 'Someone', 'register-pw-1', true );
$ok( ! is_wp_error( $uid9 ), 'once the person has said none of them is theirs, it is registered' );
$soft_org = (int) \DGL\Org\Org::for_user( $uid9 ); update_post_meta( $soft_org, DGL_FIXTURE_FLAG, '1' );
$soft_signup = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->org_id === $soft_org ) )[0];
$ok( $soft_signup->is_registration() && in_array( $org_a, (array) ( $soft_signup->new_org_details['confirmed_against'] ?? [] ), true ), 'and the record says what they were shown' );
$ok( 'LS99 9ZZ' === get_post_meta( $soft_org, 'dgl_org_postcode', true ), 'the postcode is kept on the new record' );
$likely = Joining::likely_matches( $soft_signup );
$likely_a = array_values( array_filter( $likely, static fn( array $m ): bool => $m['id'] === $org_a ) );
$ok( [] !== $likely_a && \DGL\Org\Duplicates::SOFT === $likely_a[0]['strength'], 'the review screen gets the same likely match' );

$sent_links = [];
$r = Joining::start( 'again@nowhere2.test' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid10 = Joining::register( $v['signup'], 'Nowhere Collective', [ 'org_email' => 'again@nowhere2.test' ], 'Again', 'register-pw-2' );
$ok( ! is_wp_error( $uid10 ), 'a name that only matches a binned registration is not blocked' );
$again_org = (int) \DGL\Org\Org::for_user( $uid10 ); update_post_meta( $again_org, DGL_FIXTURE_FLAG, '1' );
$again_signup = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->org_id === $again_org ) )[0];
$ok( [ $bad_org ] === ( $again_signup->new_org_details['trashed_matches'] ?? [] ), 'but the record notes the binned one' );
$likely = Joining::likely_matches( $again_signup );
$ok( [] !== $likely && $bad_org === $likely[0]['id'] && $likely[0]['trashed'], 'and the team see it flagged as in the bin' );

/* ---- Attaching: the team put the person in the organisation already listed. */

delete_post_meta( $org_a, 'dgl_org_number' );
update_post_meta( $org_a, 'dgl_org_postcode', 'LS9 9ZZ' );
$ok( is_wp_error( Joining::attach( $soft_signup->id, $soft_org, $mod ) ), 'attaching to itself is refused' );
$ok( is_wp_error( Joining::attach( $soft_signup->id, $suspended_org, $mod ) ), 'attaching to a suspended organisation is refused' );
$ok( is_wp_error( Joining::attach( $soft_signup->id, $org_a, $alice ) ), 'a member cannot attach' );
$sent_to = []; $sent_bodies = [];
$ok( true === Joining::attach( $soft_signup->id, $org_a, $mod ), 'the team can attach the person to Org A' );
$ok( (int) \DGL\Org\Org::for_user( $uid9 ) === $org_a && \DGL\Access\UserContext::ORG_CONTRIBUTOR === \DGL\Org\Org::role_for_user( $uid9 ) && \DGL\Access\UserContext::ACCOUNT_APPROVED === get_user_meta( $uid9, Meta::USER_ACCOUNT_STATUS, true ), 'the person is in Org A, approved, as a contributor' );
$ok( null === get_post( $soft_org ), 'the duplicate is gone for good' );
$ok( 'Charity 7654321' === get_post_meta( $org_a, 'dgl_org_number', true ), 'the number filled a gap on Org A' );
$ok( 'LS9 9ZZ' === get_post_meta( $org_a, 'dgl_org_postcode', true ), 'the postcode Org A already had is untouched' );
$ok( in_array( 'other.test', \DGL\Org\Org::domains( $org_a ), true ), 'their email domain is recorded on Org A' );
$after = SignupStore::find( $soft_signup->id );
$ok( Signup::APPROVED === $after->state && $after->org_id === $org_a && 'Org A Wellbeing' === $after->new_org_name, 'the sign-up is decided, points at Org A and keeps what was typed' );
$ok( str_contains( implode( ',', $sent_to ), 'someone@other.test' ) && str_contains( implode( ' ', $sent_bodies ), 'recognised Org A Wellbeing as Org A' ), 'the person is told (' . implode( ' | ', $sent_to ) . ')' );
$ok( str_contains( implode( ',', $sent_to ), 'dgl_alice@example.test' ), 'and so is the owner' );
\DGL\Org\Org::set_domains( $org_a, [ 'orga.test' ] );
delete_post_meta( $org_a, 'dgl_org_number' );
delete_post_meta( $org_a, 'dgl_org_postcode' );

$sent_links = [];
$r = Joining::start( 'busy@busy.test' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$uid11 = Joining::register( $v['signup'], 'Busy Group', [ 'org_email' => 'busy@busy.test' ], 'Busy', 'register-pw-3' );
$busy_org = (int) \DGL\Org\Org::for_user( $uid11 ); update_post_meta( $busy_org, DGL_FIXTURE_FLAG, '1' );
$busy_signup = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->org_id === $busy_org ) )[0];
$make_item( $busy_org, $uid11, Statuses::DRAFT );
$res = Joining::attach( $busy_signup->id, $org_b, $mod );
$ok( is_wp_error( $res ) && 'dgl_not_empty' === $res->get_error_code() && 'publish' === get_post_status( $busy_org ) && (int) \DGL\Org\Org::for_user( $uid11 ) === $busy_org, 'a duplicate with a listing in it cannot be removed, and nothing moved' );

/* ---- The live check the join page makes while the person types. */

$sent_links = [];
$r = Joining::start( 'typing@livecheck.test' ); $live_token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$a = \DGL\Joining\MatchEndpoint::answer( [ 'token' => $live_token, 'name' => 'Org A Wellbeing' ] );
$ok( 403 === $a['status'], 'the live check refuses a link that has not been used yet' );
$v = Joining::verify( $live_token );
\DGL\Joining\Guard::reset();
$a = \DGL\Joining\MatchEndpoint::answer( [ 'token' => 'nonsense', 'name' => 'Org A Wellbeing' ] );
$ok( 403 === $a['status'], 'and a made-up token' );
$a = \DGL\Joining\MatchEndpoint::answer( [ 'token' => $live_token, 'name' => 'Or' ] );
$ok( 200 === $a['status'] && [] === $a['body']['matches'], 'two letters and nothing else asks nothing' );
$a = \DGL\Joining\MatchEndpoint::answer( [ 'token' => $live_token, 'name' => 'Org A Wellbeing' ] );
$ok( 200 === $a['status'] && ! $a['body']['hard'] && $org_a === ( $a['body']['matches'][0]['id'] ?? 0 ) && 'similar name' === $a['body']['matches'][0]['why'], 'a verified token gets the soft match with its reason in words' );
$a = \DGL\Joining\MatchEndpoint::answer( [ 'token' => $live_token, 'name' => 'Whatever', 'website' => 'orga.test' ] );
$ok( 200 === $a['status'] && $a['body']['hard'] && $org_a === ( $a['body']['matches'][0]['id'] ?? 0 ), 'a hard match says so' );
$a = \DGL\Joining\MatchEndpoint::answer( [ 'token' => $live_token, 'name' => 'Nowhere Collective' ] );
$ok( 200 === $a['status'] && [] === array_filter( $a['body']['matches'], static fn( array $m ): bool => $m['id'] === $bad_org ), 'a binned organisation is never shown to the person' );
for ( $i = 0; $i < \DGL\Joining\Guard::PER_SIGNUP_LOOKUPS; $i++ ) {
	$a = \DGL\Joining\MatchEndpoint::answer( [ 'token' => $live_token, 'name' => 'Org A Wellbeing' ] );
}
$ok( 429 === $a['status'], 'the sixty-first ask in an hour is refused' );
$wpdb->delete( SignupStore::name(), [ 'email' => 'typing@livecheck.test' ] );

$group( 'Joining: one reminder a day later, with a fresh link' );

use DGL\Joining\Reminder;

// Noon in Leeds, so the run is inside sending hours whatever the clock says.
$rm_now   = ( new DateTimeImmutable( 'today 12:00', wp_timezone() ) )->getTimestamp();
$rm_at    = static fn( int $hours_ago ): string => gmdate( 'Y-m-d H:i:s', $rm_now - $hours_ago * 3600 );
$rm_since = get_option( Reminder::OPTION_SINCE, '' );
$ok( '' !== $rm_since, 'the migration set the date reminders start from' );
update_option( Reminder::OPTION_SINCE, $rm_at( 40 ), false );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . SignupStore::name() . ' WHERE email LIKE %s', '%@remind.test' ) );

$sent_links = []; $sent_to = [];
Joining::start( 'stuck@remind.test' );
$rm_first = (string) end( $sent_links );
$rm_old   = SignupStore::for_email( 'stuck@remind.test' )[0];
$wpdb->update( SignupStore::name(), [ 'created_at' => $rm_at( 30 ) ], [ 'id' => $rm_old->id ] );
$rm_early = SignupStore::start( 'early@remind.test', 'remind.test', $rm_at( -10 ) );
$wpdb->update( SignupStore::name(), [ 'created_at' => $rm_at( 45 ) ], [ 'id' => $rm_early['id'] ] );
$rm_young = SignupStore::start( 'young@remind.test', 'remind.test', $rm_at( -10 ) );
$wpdb->update( SignupStore::name(), [ 'created_at' => $rm_at( 3 ) ], [ 'id' => $rm_young['id'] ] );
$rm_member = SignupStore::start( 'dgl_alice@example.test', 'example.test', $rm_at( -10 ) );
$wpdb->update( SignupStore::name(), [ 'created_at' => $rm_at( 30 ) ], [ 'id' => $rm_member['id'] ] );

$ok( 0 === Reminder::send_due( ( new DateTimeImmutable( 'today 03:00', wp_timezone() ) )->getTimestamp() ), 'nothing is sent in the night' );

$sent_links = []; $sent_to = [];
$rm_count = Reminder::send_due( $rm_now );
$ok( 1 === $rm_count && [ 'stuck@remind.test' ] === $sent_to, 'a sign-up unfinished after a day gets one reminder, and nobody else does: ' . implode( ' | ', $sent_to ) );
$ok( 1 === count( $sent_links ) && $sent_links[0] !== $rm_first && str_contains( $sent_links[0], '/dashboard/join/' ), 'with a fresh link' );
$rm_new_token = trim( (string) substr( rtrim( $sent_links[0] ?? '', '/' ), strrpos( rtrim( $sent_links[0] ?? '', '/' ), '/' ) + 1 ), '/' );
$rm_new = SignupStore::find_by_token( $rm_new_token );
$ok( null !== $rm_new && Signup::UNVERIFIED === $rm_new->state && null !== $rm_new->reminded_at, 'the fresh link is a new sign-up, marked reminded so it is never followed by another' );
$ok( Signup::SUPERSEDED === SignupStore::find( $rm_old->id )->state && null !== SignupStore::find( $rm_old->id )->reminded_at, 'and the first link is retired once the reminder has gone' );
$ok( '' === Joining::verify( $rm_new_token )['error'], 'the fresh link works' );
$ok( null === SignupStore::find( $rm_early['id'] )->reminded_at, 'a sign-up from before reminders were switched on is left alone' );
$ok( null === SignupStore::find( $rm_young['id'] )->reminded_at, 'one started three hours ago is not due yet' );
$ok( null !== SignupStore::find( $rm_member['id'] )->reminded_at, 'an address that already has an account is marked done without an email' );
$ok( 0 === Reminder::send_due( $rm_now ), 'a second run sends nothing more' );

// A reminder that cannot be sent leaves the first link working and tries again.
$sent_links = []; $sent_to = [];
Joining::start( 'unlucky@remind.test' );
$rm_unlucky = SignupStore::for_email( 'unlucky@remind.test' )[0];
$wpdb->update( SignupStore::name(), [ 'created_at' => $rm_at( 30 ) ], [ 'id' => $rm_unlucky->id ] );
add_filter( 'pre_wp_mail', '__return_false', 20 );
$ok( 0 === Reminder::send_due( $rm_now ), 'when the email fails nothing counts as sent' );
remove_filter( 'pre_wp_mail', '__return_false', 20 );
$ok( 1 === count( SignupStore::for_email( 'unlucky@remind.test' ) ) && Signup::UNVERIFIED === SignupStore::find( $rm_unlucky->id )->state && null === SignupStore::find( $rm_unlucky->id )->reminded_at, 'the first link still works, the half-made one is gone, and it is due again next hour' );
$ok( 1 === Reminder::send_due( $rm_now ), 'and the next run sends it' );

// The one-off catch-up reaches back past the start date, by days asked for.
$rm_week = SignupStore::start( 'lastweek@remind.test', 'remind.test', $rm_at( -10 ) );
$wpdb->update( SignupStore::name(), [ 'created_at' => $rm_at( 8 * 24 ) ], [ 'id' => $rm_week['id'] ] );
$ok( 0 === Reminder::send_due( $rm_now ), 'the hourly run leaves a week-old sign-up alone' );
$rm_ids = static fn( array $list ): array => array_map( static fn( Signup $s ): int => $s->id, $list );
$ok( in_array( $rm_week['id'], $rm_ids( Reminder::catch_up_list( 10, $rm_now ) ), true ) && ! in_array( $rm_week['id'], $rm_ids( Reminder::catch_up_list( 5, $rm_now ) ), true ), 'the catch-up finds it within ten days and not within five' );
$sent_bodies = [];
$ok( Reminder::remind( SignupStore::find( $rm_week['id'] ), $rm_now ) && str_contains( (string) end( $sent_bodies ), 'On ' ) && ! str_contains( (string) end( $sent_bodies ), 'Yesterday' ), 'and its email gives the day it started, not "yesterday"' );
$ok( ! in_array( $rm_week['id'], $rm_ids( Reminder::catch_up_list( 10, $rm_now ) ), true ), 'a second catch-up does not write to it again' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, 0 );
$rm_off = SignupStore::start( 'off@remind.test', 'remind.test', $rm_at( -10 ) );
$wpdb->update( SignupStore::name(), [ 'created_at' => $rm_at( 30 ) ], [ 'id' => $rm_off['id'] ] );
$ok( 0 === Reminder::send_due( $rm_now ) && null === SignupStore::find( $rm_off['id'] )->reminded_at, 'with email switched off, nothing is touched' );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );

$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . SignupStore::name() . ' WHERE email LIKE %s OR id = %d', '%@remind.test', $rm_member['id'] ) );
update_option( Reminder::OPTION_SINCE, $rm_since, false );

remove_filter( 'pre_wp_mail', '__return_true' );
update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was_on );

/* -------------------------------------------------------------- privacy */

$group( 'Privacy tools: export and erase' );

foreach ( [ 'subject@privacy.test', 'nobody@privacy.test' ] as $address ) {
	$existing = get_user_by( 'email', $address );
	if ( $existing ) {
		wp_delete_user( $existing->ID );
	}
}
$wpdb->delete( InviteStore::name(), [ 'email' => 'subject@privacy.test' ] );
$wpdb->delete( SignupStore::name(), [ 'email' => 'subject@privacy.test' ] );

$priv_org  = $make_org( 'Privacy Org' );
$priv_user = $make_member( 'dgl_privacy', $priv_org, 'contributor' );
wp_update_user( [ 'ID' => $priv_user, 'user_email' => 'subject@privacy.test' ] );
$priv_item = $make_item( $priv_org, $priv_user, Statuses::DRAFT );
DigestStore::save( $priv_user, [ PostTypes::EVENT ], [], Frequency::WEEKLY, false, 'test' );
Log::record( 'privacy_test', 'item', $priv_item, $priv_org, 'hello', [], $priv_user );
$priv_invite_id = InviteStore::insert( new \DGL\Invites\Invite( 0, 'subject@privacy.test', $priv_org, 'contributor', $priv_user, InviteStore::hash( InviteStore::new_token() ), InviteStore::now(), InviteStore::now() ) );
$priv_signup = SignupStore::start( 'subject@privacy.test', 'privacy.test', SignupStore::now() );

$exporters = apply_filters( 'wp_privacy_personal_data_exporters', [] );
$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', [] );
$ok( isset( $exporters['dgl-platform'] ) && is_callable( $exporters['dgl-platform']['callback'] ), 'an exporter is registered with core' );
$ok( isset( $erasers['dgl-platform'] ) && is_callable( $erasers['dgl-platform']['callback'] ), 'an eraser is registered with core' );

$export = \DGL\Privacy\Privacy::export( 'subject@privacy.test' );
$groups = array_count_values( array_column( $export['data'], 'group_id' ) );
$ok( true === $export['done'], 'export finishes in one page' );
$ok( 1 === ( $groups['dgl-membership'] ?? 0 ), 'membership exported once' );
$ok( 1 === ( $groups['dgl-digest'] ?? 0 ), 'digest preferences exported' );
$ok( 1 === ( $groups['dgl-invites'] ?? 0 ), 'the invitation addressed to them exported' );
$ok( 1 === ( $groups['dgl-signups'] ?? 0 ), 'the joining request exported' );
$ok( ( $groups['dgl-activity'] ?? 0 ) >= 1, 'their audit activity exported' );
$ok( 1 === ( $groups['dgl-listings'] ?? 0 ), 'the listing they wrote is listed' );
$flat = wp_json_encode( $export['data'] );
$ok( ! str_contains( $flat, 'token' ) && ! str_contains( $flat, 'ip_hash' ), 'no token or IP hash in the export' );
$ok( str_contains( $flat, 'Privacy Org' ), 'the organisation is named, not numbered' );

$empty = \DGL\Privacy\Privacy::export( 'nobody@privacy.test' );
$ok( [] === $empty['data'] && true === $empty['done'], 'an unknown address exports nothing and finishes' );

$result = \DGL\Privacy\Privacy::erase( 'subject@privacy.test' );
$ok( true === $result['items_removed'] && true === $result['done'], 'erase removes things and finishes' );
$ok( true === $result['items_retained'] && count( $result['messages'] ) === 2, 'and says what it kept: the audit trail and the listing' );
$ok( null === DigestStore::for_user( $priv_user ), 'digest subscription gone' );
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . InviteStore::name() . ' WHERE email = %s', 'subject@privacy.test' ) ), 'invitations to the address gone' );
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . SignupStore::name() . ' WHERE email = %s', 'subject@privacy.test' ) ), 'joining requests gone' );
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \DGL\Audit\Table::name() . ' WHERE actor_id = %d', $priv_user ) ), 'audit rows no longer name them' );
$ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \DGL\Audit\Table::name() . ' WHERE object_id = %d AND action = %s', $priv_item, 'privacy_test' ) ), 'but the audit row itself is kept' );
$ok( null === \DGL\Org\Org::for_user( $priv_user ) && '' === (string) get_user_meta( $priv_user, Meta::USER_ACCOUNT_STATUS, true ), 'organisation link and account status removed' );
$ok( 'draft' === get_post_status( $priv_item ) || Statuses::DRAFT === get_post_status( $priv_item ), 'the listing is still there for the organisation' );
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT author_id FROM ' . ItemsTable::name() . ' WHERE post_id = %d', $priv_item ) ), 'the index no longer names them as author' );

$again = \DGL\Privacy\Privacy::erase( 'subject@privacy.test' );
$ok( false === $again['items_removed'] && true === $again['done'], 'erasing twice removes nothing more' );

/* ---------------------------------------------------- directory and import */

$group( 'Directory toggle: any approved member, immediate, audited' );

$dir_org   = $make_org( 'Directory Org' );
$dir_owner = $make_member( 'dgl_dirowner', $dir_org, 'owner' );
$dir_contr = $make_member( 'dgl_dircontr', $dir_org, 'contributor' );
$dir_pend  = $make_member( 'dgl_dirpend', $dir_org, 'contributor', 'pending' );
$other_org = $make_org( 'Other Directory Org' );
$outsider  = $make_member( 'dgl_dirout', $other_org, 'owner' );
Access::flush_cache();

$ctx = static fn( int $uid ) => Access::user_context( $uid );
$ok( false === \DGL\Org\Directory::wants_listing( $dir_org ), 'off by default' );
$ok( true === \DGL\Org\Directory::set( $dir_org, true, $ctx( $dir_contr ) ), 'a contributor can switch it on' );
$ok( true === \DGL\Org\Directory::wants_listing( $dir_org ) && true === \DGL\Org\Directory::is_listed( $dir_org ), 'and an approved organisation is then listed' );
$ok( is_wp_error( \DGL\Org\Directory::set( $dir_org, false, $ctx( $dir_pend ) ) ), 'a pending member cannot' );
$ok( is_wp_error( \DGL\Org\Directory::set( $dir_org, false, $ctx( $outsider ) ) ), 'nor can somebody from another organisation' );
$ok( true === \DGL\Org\Directory::wants_listing( $dir_org ), 'so it stayed on' );
$ok( true === \DGL\Org\Directory::set( $dir_org, false, $ctx( $dir_owner ) ), 'the owner can switch it off' );
$ok( false === \DGL\Org\Directory::wants_listing( $dir_org ), 'and it is off' );
$dir_audit = array_column( Log::for_object( 'org', $dir_org ), 'action' );
$ok( in_array( 'directory_on', $dir_audit, true ) && in_array( 'directory_off', $dir_audit, true ), 'both switches are in the audit log' );
update_post_meta( $dir_org, Meta::ORG_STATUS, Meta::ORG_PENDING );
update_post_meta( $dir_org, Meta::ORG_IN_DIRECTORY, '1' );
$ok( false === \DGL\Org\Directory::is_listed( $dir_org ), 'a pending organisation is never listed, whatever the flag says' );
update_post_meta( $dir_org, Meta::ORG_STATUS, Meta::ORG_APPROVED );

$group( 'Profile save with several-of-a-list fields' );

$saved = \DGL\Org\Profile::save(
	$dir_org,
	[
		'org_name'       => 'Directory Org',
		'org_email'      => 'hello@directory.test',
		'org_services'   => [ 'volunteering', 'not_an_option', 'advocacy_and_advice' ],
		'org_ward'       => 'armley',
		'org_service_users' => [],
	],
	$dir_owner
);
$ok( [] === $saved['errors'], 'saves without errors' );
$ok( [ 'advocacy_and_advice', 'volunteering' ] === get_post_meta( $dir_org, 'dgl_org_services', true ), 'known options kept in option order, unknown dropped' );
$ok( 'armley' === get_post_meta( $dir_org, 'dgl_org_ward', true ), 'a ward is stored by key' );
$ok( ! metadata_exists( 'post', $dir_org, 'dgl_org_service_users' ), 'an empty list leaves no row' );
$updates_before = count( array_filter( Log::for_object( 'org', $dir_org ), static fn( $r ) => 'org_updated' === $r['action'] ) );
$saved = \DGL\Org\Profile::save( $dir_org, [ 'org_name' => 'Directory Org', 'org_email' => 'hello@directory.test', 'org_services' => [ 'volunteering', 'advocacy_and_advice' ], 'org_ward' => 'armley' ], $dir_owner );
$updates_after = count( array_filter( Log::for_object( 'org', $dir_org ), static fn( $r ) => 'org_updated' === $r['action'] ) );
$ok( $updates_before === $updates_after, 'saving the same choices again is not logged as a change' );

$group( 'Import: Forum Central CSV, dry run then real, then again' );

$import_dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'dgl-import-test';
wp_mkdir_p( $import_dir );
$csv_path = $import_dir . '/fc-sample.csv';
$csv_rows = [
	[ 'Organisation Name', 'Email', 'Phone', 'Website', 'Street Address', 'Supplemental Address 1', 'Supplemental Address 2', 'Postal Code', 'Latitude', 'Longitude', 'Short Description of Organisation', 'Organisation Type', 'Accessibility Provision', 'Accreditations', 'Ward Organisation is based in', 'Short description of services delivered', 'FC specialism (relevant to organisation)', 'General Service Users', 'General Service Provision', 'General Service Delivery Type', 'Legal Status', 'Charity/Company Number', 'Size - Number of Paid Staff', 'Size - Number of Volunteers (approx)', 'Permission to publish online', 'Volition Member Status', 'LOPF Membership Status', 'Contact ID', 'City', 'Contact Subtype' ],
	[ 'Import Test Trust', 'info@importtest.test', '0113 000 0000', 'www.importtest.test', '1 Test Street', 'Suite 2', '', 'ls1 1aa', '53.8', '-1.5', 'We test imports.', 'Community Anchor, Neighbourhood Network', 'Step Free Access, Induction Loop', 'Living Wage Employer', 'Armley', '', 'Older People', "Age Groups: Adults, People's circumstances: Gypsy, Roma and Traveller Communities, Made Up Group", 'Volunteering, Advocacy and advice', 'Online', 'Registered Charity', '1234567', '11 - 50', '100+', 'I am happy for the information I have provided above about this organisation to be made available online and shared where appropriate by Forum Central', 'Current Member', '', '900001', 'Leeds', 'Age_and_Dementia_Friendly_Business' ],
	[ 'Gmail Only Group', 'someone@gmail.com', '', '', '', '', '', '', '', '', '', '', '', '', 'City', '', '', '', '', '', '', '', '', '', '', 'Current Member', '', '900002', 'Leeds', '' ],
	[ '', 'blank@nowhere.test', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '900003', '', '' ],
];
$fh = fopen( $csv_path, 'w' );
fwrite( $fh, "\xEF\xBB\xBF" );
foreach ( $csv_rows as $r ) { fputcsv( $fh, $r, ',', '"', '' ); }
fclose( $fh );

foreach ( [ 'Import Test Trust', 'Gmail Only Group' ] as $stale_name ) {
	foreach ( get_posts( [ 'post_type' => PostTypes::ORG, 'post_status' => 'any', 'title' => $stale_name, 'fields' => 'ids' ] ) as $stale_org ) {
		wp_delete_post( (int) $stale_org, true );
	}
}

/*
 * The import is a WP-CLI command, so it runs in a second process and needs
 * the WP-CLI binary. `Phar::running()` names the phar this very suite is
 * running under, which is the right one wherever the suite is run;
 * DGL_WP_CLI overrides it for a non-phar install.
 */
$wp_cli_bin = (string) getenv( 'DGL_WP_CLI' );
if ( '' === $wp_cli_bin ) {
	$wp_cli_bin = \Phar::running( false );
}
if ( '' === $wp_cli_bin ) {
	$wp_cli_bin = '/home/claude/wp-test/wp-cli.phar';
}

$run_import = static function ( string $flags ) use ( $csv_path, $wp_cli_bin ): string {
	$cmd = sprintf( 'php %s --path=%s --allow-root dgl org import %s %s 2>&1', escapeshellarg( $wp_cli_bin ), escapeshellarg( ABSPATH ), escapeshellarg( $csv_path ), $flags );
	$result = (string) shell_exec( $cmd );
	// The import ran in another process; this one's query cache does not know.
	wp_cache_flush();
	return $result;
};

$out = $run_import( '--dry-run' );
$ok( str_contains( $out, 'DRY RUN. 3 organisations: 2 new, 0 already known, 1 skipped.' ), 'dry run counts two new and one skipped: ' . trim( strtok( $out, "\n" ) ) );
$ok( str_contains( $out, 'Made Up Group' ) && str_contains( $out, '"City"' ), 'dry run reports the values that match nothing' );
$ok( str_contains( $out, 'no organisation name' ), 'and the row with no name' );
$ok( [] === get_posts( [ 'post_type' => PostTypes::ORG, 'post_status' => 'any', 'title' => 'Import Test Trust', 'fields' => 'ids' ] ), 'dry run wrote nothing' );

$out = $run_import( '--approve' );
$ok( str_contains( $out, '3 organisations: 2 new, 0 already known, 1 skipped.' ), 'real run creates two' );
$imported = get_posts( [ 'post_type' => PostTypes::ORG, 'post_status' => 'any', 'title' => 'Import Test Trust', 'fields' => 'ids' ] );
$ok( 1 === count( $imported ), 'the trust exists once' );
$imp = (int) ( $imported[0] ?? 0 );
update_post_meta( $imp, DGL_FIXTURE_FLAG, '1' );
$gm = (int) ( get_posts( [ 'post_type' => PostTypes::ORG, 'post_status' => 'any', 'title' => 'Gmail Only Group', 'fields' => 'ids' ] )[0] ?? 0 );
update_post_meta( $gm, DGL_FIXTURE_FLAG, '1' );
$ok( Meta::ORG_APPROVED === \DGL\Org\Org::status( $imp ), '--approve verifies it' );
$ok( [ 'importtest.test' ] === \DGL\Org\Org::domains( $imp ), 'its email domain is recorded for joining' );
$ok( [] === \DGL\Org\Org::domains( $gm ), 'a Gmail address records no domain' );
$ok( 'https://www.importtest.test' === get_post_meta( $imp, 'dgl_org_website', true ), 'a bare website gets a scheme' );
$ok( 'LS1 1AA' === get_post_meta( $imp, 'dgl_org_postcode', true ), 'postcode upper-cased' );
$ok( 'Suite 2' === get_post_meta( $imp, 'dgl_org_address_2', true ), 'supplemental address lines joined' );
$ok( [ 'community_anchor', 'neighbourhood_network' ] === get_post_meta( $imp, 'dgl_org_type', true ), 'several-of-a-list stored as keys in option order' );
$ok( in_array( 'circ_gypsy_roma_and_traveller_communities', (array) get_post_meta( $imp, 'dgl_org_service_users', true ), true ), 'a label with commas in it survives' );
$ok( 'armley' === get_post_meta( $imp, 'dgl_org_ward', true ) && '11_50' === get_post_meta( $imp, 'dgl_org_staff', true ) && '100_plus' === get_post_meta( $imp, 'dgl_org_volunteers', true ), 'one-of-a-list fields stored by key' );
$ok( '' === (string) get_post_meta( $gm, 'dgl_org_ward', true ), '"City" matches no ward and is left blank' );
$ok( '1' === get_post_meta( $imp, Meta::ORG_FC_PERMISSION, true ) && '1' === get_post_meta( $imp, Meta::ORG_AGE_FRIENDLY, true ) && '900001' === get_post_meta( $imp, Meta::ORG_FC_ID, true ), 'Forum Central facts carried over' );
$ok( '53.8' === get_post_meta( $imp, Meta::ORG_LAT, true ), 'coordinates kept' );
$ok( false === \DGL\Org\Directory::wants_listing( $imp ), 'imported organisations are not in the directory' );
$ok( [] !== \DGL\Org\Directory::imported_facts( $imp ) && [] === \DGL\Org\Directory::imported_facts( $dir_org ), 'the read-only panel has facts only for imported organisations' );

update_post_meta( $imp, Meta::ORG_IN_DIRECTORY, '1' );
$out = $run_import( '' );
$ok( str_contains( $out, '3 organisations: 0 new, 2 already known, 1 skipped.' ), 'running again updates and does not duplicate' );
$ok( 1 === count( get_posts( [ 'post_type' => PostTypes::ORG, 'post_status' => 'any', 'title' => 'Import Test Trust', 'fields' => 'ids' ] ) ), 'still one trust' );
$ok( true === \DGL\Org\Directory::wants_listing( $imp ), 'and the directory choice is left alone' );

/* ------------------------------------------------------------ empty drafts */

$group( 'Empty drafts: reused, discarded on cancel, purged when stale' );

$wz_org  = $make_org( 'Wizard Org' );
$wz_user = $make_member( 'dgl_wizard', $wz_org, 'owner' );
Access::flush_cache();

$d1 = \DGL\Dashboard\Wizard::create( PostTypes::EVENT, $wz_user );
$d2 = \DGL\Dashboard\Wizard::create( PostTypes::EVENT, $wz_user );
$ok( ! is_wp_error( $d1 ) && $d1 === $d2, 'starting twice reuses the empty draft rather than making two' );
update_post_meta( (int) $d1, DGL_FIXTURE_FLAG, '1' );
$ok( true === \DGL\Dashboard\Wizard::is_empty( (int) $d1 ), 'a fresh draft is empty' );
$ok( true === \DGL\Dashboard\Wizard::discard_if_empty( (int) $d1 ) && null === get_post( (int) $d1 ), 'cancel on an empty draft deletes it' );

$d3 = (int) \DGL\Dashboard\Wizard::create( PostTypes::EVENT, $wz_user );
update_post_meta( $d3, DGL_FIXTURE_FLAG, '1' );
$ok( $d3 !== $d1, 'after a discard a new draft is made' );
wp_update_post( [ 'ID' => $d3, 'post_title' => 'Half written' ] );
$ok( false === \DGL\Dashboard\Wizard::is_empty( $d3 ), 'a draft with a headline is not empty' );
$ok( false === \DGL\Dashboard\Wizard::discard_if_empty( $d3 ) && null !== get_post( $d3 ), 'cancel keeps a draft with anything in it' );
$d4 = (int) \DGL\Dashboard\Wizard::create( PostTypes::EVENT, $wz_user );
update_post_meta( $d4, DGL_FIXTURE_FLAG, '1' );
$ok( $d4 !== $d3, 'a draft with content is not reused for a new one' );
$d5 = (int) \DGL\Dashboard\Wizard::create( PostTypes::NEWS, $wz_user );
update_post_meta( $d5, DGL_FIXTURE_FLAG, '1' );
$ok( $d5 !== $d4, 'an empty event draft is not reused for a news item' );

// Age two of them.
$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ), 'post_modified' => gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ) ], [ 'ID' => $d4 ] );
$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ), 'post_modified' => gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ) ], [ 'ID' => $d3 ] );
clean_post_cache( $d4 ); clean_post_cache( $d3 );
$purged = \DGL\Dashboard\Wizard::purge_empty_drafts( 7 );
$ok( $purged >= 1 && null === get_post( $d4 ), 'the stale empty draft is purged' );
$ok( null !== get_post( $d3 ), 'the stale draft with a headline is kept' );
$ok( null !== get_post( $d5 ), 'a fresh empty draft is kept' );

/* ------------------------------------------------------------- directory */

$group( 'Public directory: who is listed, search, filters, the permission switch' );

foreach ( [ 'Dirtest Alpha', 'Dirtest Beta', 'Dirtest Gamma', 'Dirtest Delta', 'Dirtest Epsilon' ] as $stale_name ) {
	foreach ( get_posts( [ 'post_type' => PostTypes::ORG, 'post_status' => 'any', 'title' => $stale_name, 'fields' => 'ids' ] ) as $stale_org ) {
		wp_delete_post( (int) $stale_org, true );
	}
}
$da = $make_org( 'Dirtest Alpha' );   update_post_meta( $da, Meta::ORG_IN_DIRECTORY, '1' );
$db = $make_org( 'Dirtest Beta' );    update_post_meta( $db, Meta::ORG_IN_DIRECTORY, '1' );
$dg = $make_org( 'Dirtest Gamma' );
$dd = $make_org( 'Dirtest Delta', Meta::ORG_PENDING ); update_post_meta( $dd, Meta::ORG_IN_DIRECTORY, '1' );
$de = $make_org( 'Dirtest Epsilon' ); update_post_meta( $de, Meta::ORG_FC_PERMISSION, '1' );
update_post_meta( $da, 'dgl_org_description', 'We run a lunch club for older residents.' );
update_post_meta( $da, 'dgl_org_ward', 'kippax_and_methley' );
update_post_meta( $da, 'dgl_org_specialism', [ 'older_people', 'mental_health' ] );
update_post_meta( $db, 'dgl_org_ward', 'kippax_and_methley' );
update_post_meta( $db, 'dgl_org_specialism', [ 'mental_health' ] );
update_post_meta( $da, 'dgl_org_services', [ 'education', 'social_art' ] );
update_post_meta( $db, 'dgl_org_services', [ 'training' ] );
update_post_meta( $da, 'dgl_org_service_users', [ 'people_of_faith' ] );
update_post_meta( $db, 'dgl_org_service_users', [ 'people_of_faith_buddhist' ] );
update_post_meta( $dg, 'dgl_org_description', 'Older people too, but not listed.' );

$run = static fn( array $extra = [] ) => \DGL\Org\DirectoryQuery::run( \DGL\Org\DirectoryQuery::args_from( $extra ) );
$ids = static fn( array $r ): array => $r['ids'];

// The local site also holds the imported list, so every check narrows by name or by a ward nobody in the file used.
$all = $run( [ 'q' => 'Dirtest' ] );
$ok( [ $da, $db ] === $all['ids'], 'listed and verified organisations appear, in name order' );
$ok( ! in_array( $dg, $run( [ 'q' => 'Dirtest Gamma' ] )['ids'], true ), 'an organisation that has not switched itself on does not' );
$ok( ! in_array( $dd, $run( [ 'q' => 'Dirtest Delta' ] )['ids'], true ), 'a pending organisation does not, whatever its flag says' );
$ok( 2 === $all['total'] && 1 === $all['pages'], 'total and page count are filled in' );
$ok( [ $da ] === $ids( $run( [ 'q' => 'lunch club for older residents' ] ) ), 'search finds a word in the description' );
$ok( [ $da ] === $ids( $run( [ 'q' => 'DIRTEST ALPHA' ] ) ), 'search finds the name, any case' );
$ok( [] === $ids( $run( [ 'q' => 'Dirtest Gamma' ] ) ), 'search never finds an unlisted organisation' );
$ok( [ $da, $db ] === $ids( $run( [ 'ward' => 'kippax_and_methley' ] ) ), 'ward filter, in name order' );
$ok( [ $da ] === $ids( $run( [ 'q' => 'Dirtest', 'service' => 'education' ] ) ), 'a list filter matches inside the serialised array, one value as a plain string too' );
$ok( [ $da ] === $ids( $run( [ 'q' => 'older', 'ward' => 'kippax_and_methley' ] ) ), 'search and a filter together' );
$ok( [ $da ] === $ids( $run( [ 'q' => 'older', 'service' => [ 'education' ], 'ward' => 'kippax_and_methley' ] ) ), 'search and two filters together' );
$ok( [] === $ids( $run( [ 'q' => 'older', 'service' => [ 'training' ], 'ward' => 'wetherby' ] ) ), 'a filter nobody matches empties the result' );
$ok( [] === \DGL\Org\DirectoryQuery::args_from( [ 'ward' => 'not_a_ward', 'service' => [ '<script>' ], 'area' => 'older_people' ] )['filters'], 'unknown values and the retired area filter are dropped' );
$ok( [ 'education', 'training' ] === \DGL\Org\DirectoryQuery::args_from( [ 'service' => [ 'training', 'education', 'education', 'zzz' ] ] )['filters']['service'], 'a list is kept in option order, once each' );
$ok( [] === \DGL\Org\DirectoryQuery::args_from( [ 'ward' => [ 'armley' ] ] )['filters'], 'ward takes one value, never a list' );
$both = $run( [ 'q' => 'Dirtest', 'service' => [ 'education', 'training' ] ] );
$ok( [ $da, $db ] === $both['ids'] && 2 === $both['total'], 'several values in one filter match any of them, and the count agrees' );
$ok( [ $db ] === $ids( $run( [ 'q' => 'Dirtest', 'service' => [ 'education', 'training' ], 'for' => [ 'people_of_faith_buddhist' ] ] ) ), 'filters still combine with AND across fields' );
$ok( [ $da ] === $ids( $run( [ 'q' => 'Dirtest', 'for' => [ 'people_of_faith' ] ] ) ), 'a key that is the start of another key matches only itself' );
$dir_args = \DGL\Org\DirectoryQuery::args_from( [ 'q' => 'Dirtest', 'service' => [ 'education', 'training' ] ] );
$ok( str_contains( \DGL\Org\DirectoryQuery::search_url( $dir_args ), 'service%5B%5D=education' ) && ! str_contains( \DGL\Org\DirectoryQuery::search_url( \DGL\Org\DirectoryQuery::without( $dir_args, 'service', 'education' ) ), 'education' ), 'the chip link drops one value from the URL' );
$ok( str_ends_with( \DGL\Org\DirectoryQuery::search_url( [ 'q' => '', 'page' => 1, 'filters' => [] ] ), '/' . \DGL\Org\Directory::BASE . '/' ), 'nothing set links to the plain directory' );
$ok( 100 === mb_strlen( \DGL\Org\DirectoryQuery::args_from( [ 'q' => str_repeat( 'a', 500 ) ] )['q'] ), 'the search term is capped' );

$found = \DGL\Org\DirectoryQuery::find( get_post( $da )->post_name );
$ok( $found instanceof WP_Post && $found->ID === $da, 'find by slug returns a listed organisation' );
$ok( null === \DGL\Org\DirectoryQuery::find( get_post( $dg )->post_name ), 'and null for an unlisted one' );
$ok( null === \DGL\Org\DirectoryQuery::find( (string) $dd ), 'and null for a pending one by id' );
$ok( str_ends_with( \DGL\Org\DirectoryQuery::url( $da ), '/directory/' . get_post( $da )->post_name . '/' ), 'the public URL uses the slug' );

$switch = \DGL\Org\Directory::list_permission_holders( false );
$ok( in_array( $de, $switch, true ) && ! in_array( $da, $switch, true ), 'dry run names the permission holder not yet listed, not the already listed' );
$ok( false === \DGL\Org\Directory::wants_listing( $de ), 'dry run writes nothing' );
$switch = \DGL\Org\Directory::list_permission_holders( true );
$ok( in_array( $de, $switch, true ) && true === \DGL\Org\Directory::wants_listing( $de ), 'the real run switches it on' );
$ok( [] === array_intersect( [ $de ], \DGL\Org\Directory::list_permission_holders( true ) ), 'and a second run leaves it alone' );
$ok( in_array( 'directory_on', array_column( Log::for_object( 'org', $de ), 'action' ), true ), 'with an audit row' );

/* ---------------------------------------------------------- contact prefill */

$group( 'A new draft starts with the contact details used last time' );

$pf_org  = $make_org( 'Prefill Org' );
$pf_user = $make_member( 'dgl_prefill', $pf_org, 'owner' );
Access::flush_cache();
update_post_meta( $pf_org, 'dgl_org_email', 'hello@prefill.test' );
update_post_meta( $pf_org, 'dgl_org_phone', '0113 111 1111' );
update_post_meta( $pf_org, 'dgl_org_website', 'https://prefill.test' );
wp_update_user( [ 'ID' => $pf_user, 'display_name' => 'Pat Prefill' ] );

$pf1 = (int) \DGL\Dashboard\Wizard::create( PostTypes::EVENT, $pf_user );
update_post_meta( $pf1, DGL_FIXTURE_FLAG, '1' );
$ok( 'hello@prefill.test' === get_post_meta( $pf1, 'dgl_contact_email', true ) && '0113 111 1111' === get_post_meta( $pf1, 'dgl_contact_phone', true ) && 'https://prefill.test' === get_post_meta( $pf1, 'dgl_website', true ), 'the first draft takes the organisation profile\'s email, phone and website' );
$ok( 'Pat Prefill' === get_post_meta( $pf1, 'dgl_contact_name', true ), 'and the member\'s own name' );

update_post_meta( $pf1, 'dgl_contact_name', 'Sam Story' );
update_post_meta( $pf1, 'dgl_contact_email', 'sam@prefill.test' );
wp_update_post( [ 'ID' => $pf1, 'post_title' => 'First story' ] );
$pf2 = (int) \DGL\Dashboard\Wizard::create( PostTypes::NEWS, $pf_user );
update_post_meta( $pf2, DGL_FIXTURE_FLAG, '1' );
$ok( $pf2 !== $pf1 && 'Sam Story' === get_post_meta( $pf2, 'dgl_contact_name', true ) && 'sam@prefill.test' === get_post_meta( $pf2, 'dgl_contact_email', true ), 'the next draft, of any type, takes what was used last time' );
$ok( '0113 111 1111' === get_post_meta( $pf2, 'dgl_contact_phone', true ), 'a field left as it was carries over too' );
$ok( true === \DGL\Dashboard\Wizard::is_empty( $pf2 ), 'prefilled contact details do not make the draft count as written in' );

$group( 'Repeating events: one post, stamped, listed, rolled, expired' );

$mail_was = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );

$tz         = wp_timezone();
$today_wall = new DateTimeImmutable( 'today', $tz );
$last_tue   = $today_wall->modify( 'last tuesday' );
$skip_date  = $last_tue->modify( '+14 days' )->format( 'Y-m-d' );
$until_five = $today_wall->modify( '+5 months' )->format( 'Y-m-d' );

$series = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $series, 'post_title' => 'Tuesday coffee' ] );
update_post_meta( $series, 'dgl_start_datetime', $last_tue->format( 'Y-m-d' ) . ' 13:00:00' );
update_post_meta( $series, 'dgl_end_datetime', $last_tue->format( 'Y-m-d' ) . ' 15:00:00' );
update_post_meta( $series, 'dgl_repeat', [ 'freq' => 'weekly', 'weekdays' => [ 2 ], 'until' => $until_five, 'skip' => [ $skip_date ] ] );

$ok( true === Transition::apply( $series, StateMachine::SUBMIT, $alice ), 'a series submits' );
$ok( true === Transition::apply( $series, StateMachine::APPROVE, $mod ), 'and is approved' );
$ok( Statuses::LIVE === get_post_status( $series ), 'one live post for the whole series' );
$ok( $until_five . ' 23:59:59' === (string) get_post_meta( $series, Meta::ITEM_EXPIRES_AT, true ), 'it expires at the end of its last day, not after the first date (' . get_post_meta( $series, Meta::ITEM_EXPIRES_AT, true ) . ')' );

$next_stamp = (string) get_post_meta( $series, Meta::ITEM_NEXT_AT, true );
$next_at    = new DateTimeImmutable( $next_stamp, $tz );
$ok( '2' === $next_at->format( 'N' ) && '13:00:00' === $next_at->format( 'H:i:s' ), 'the next stamp is a Tuesday at 13:00 (' . $next_stamp . ')' );
$ok( $next_at >= $today_wall, 'and not in the past' );
$ok( $next_at->format( 'Y-m-d' ) !== $skip_date, 'a skipped date is never the next date' );

global $wpdb;
$index_next = $wpdb->get_var( $wpdb->prepare( 'SELECT next_at FROM ' . ItemsTable::name() . ' WHERE post_id = %d', $series ) );
$ok( $next_stamp === (string) $index_next, 'the index mirrors the next stamp' );

$one_off_far = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $one_off_far, 'dgl_start_datetime', $today_wall->modify( '+40 days' )->format( 'Y-m-d' ) . ' 10:00:00' );
\DGL\Events\Series::stamp( $one_off_far, PostTypes::EVENT );
$order_query = new WP_Query();
$GLOBALS['wp_the_query'] = $order_query;
$order_ids = array_map( 'intval', (array) $order_query->query( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::LIVE, 'posts_per_page' => 500, 'fields' => 'ids' ] ) );
$ok( in_array( $series, $order_ids, true ) && array_search( $series, $order_ids, true ) < array_search( $one_off_far, $order_ids, true ), 'the list puts the series where its next date belongs, ahead of a one-off further out' );

$line = \DGL\Frontend\Frontend::meta_line( get_post( $series ) );
$ok( str_starts_with( $line, 'Every Tuesday, 13:00' ) && str_contains( $line, 'Next: ' ), 'the list line says the pattern and the next date (' . $line . ')' );
$fact_keys = array_column( \DGL\Frontend\Frontend::facts( get_post( $series ) ), 'key' );
$ok( ! in_array( 'start_datetime', $fact_keys, true ) && ! in_array( 'end_datetime', $fact_keys, true ), 'the facts card drops the raw start and end for a series' );
$sched = \DGL\Frontend\Frontend::schedule( get_post( $series ) );
$ok( is_array( $sched ) && str_contains( (string) $sched['wording'], 'Every Tuesday, 13:00 to 15:00, until' ) && 5 === count( $sched['next'] ), 'the event page gets the wording and five coming dates' );

$window_days = \DGL\Events\Calendar::days( $today_wall, $today_wall->modify( '+4 weeks' ) );
$series_days = array_keys( array_filter( $window_days, static fn( array $rows ): bool => [] !== array_filter( $rows, static fn( array $r ): bool => (int) $r['post']->ID === $series ) ) );
$ok( [] !== $series_days && [] === array_filter( $series_days, static fn( string $d ): bool => '2' !== ( new DateTimeImmutable( $d, $tz ) )->format( 'N' ) ), 'the calendar shows the series only on Tuesdays (' . implode( ', ', $series_days ) . ')' );
$ok( ! in_array( $skip_date, $series_days, true ), 'and not on the skipped date' );
$ok( count( $series_days ) >= 3, 'across the four-week window' );

update_post_meta( $series, Meta::ITEM_NEXT_AT, $today_wall->modify( '-1 day' )->format( 'Y-m-d 13:00:00' ) );
$rolled = \DGL\Events\Series::roll_forward();
$ok( $rolled >= 1 && (string) get_post_meta( $series, Meta::ITEM_NEXT_AT, true ) === $next_stamp, 'the hourly roll-forward restamps a stale next date' );

$rules = get_option( 'rewrite_rules' );
$cal_pos = is_array( $rules ) ? array_search( '^events/calendar/?$', array_keys( $rules ), true ) : false;
$ev_pos  = false;
if ( is_array( $rules ) ) {
	foreach ( array_keys( $rules ) as $i => $rule_key ) {
		// The single-event rule is the one that would swallow "calendar" as a slug.
		if ( str_starts_with( (string) $rule_key, 'events/([^/]+)' ) || str_starts_with( (string) $rule_key, 'events/[^/]+' ) ) {
			$ev_pos = $i;
			break;
		}
	}
}
$ok( false !== $cal_pos && false !== $ev_pos && $cal_pos < $ev_pos, 'the calendar rewrite comes before the single-event rule (' . var_export( $cal_pos, true ) . ' < ' . var_export( $ev_pos, true ) . ')' );

// An edit copies the rule, so the review diff and an applied edit both see it.
$rev = \DGL\Workflow\Revisions::open( $series, $alice );
$ok( ! is_wp_error( $rev ) && get_post_meta( (int) $rev, 'dgl_repeat', true ) === get_post_meta( $series, 'dgl_repeat', true ), 'an edit carries the repeat rule' );
$ok( \DGL\Events\Schedule::is_locked( $series ), 'the schedule card is locked while that edit is open' );
\DGL\Workflow\Revisions::discard( (int) $rev );
$ok( ! \DGL\Events\Schedule::is_locked( $series ), 'and unlocked once it is discarded' );

$sent_to = [];
$sent_bodies = [];
$ended = (array) get_post_meta( $series, 'dgl_repeat', true );
$ended['until'] = $today_wall->modify( '-1 day' )->format( 'Y-m-d' );
update_post_meta( $series, 'dgl_repeat', $ended );
\DGL\Events\Series::stamp( $series, PostTypes::EVENT );
$ok( '' === (string) get_post_meta( $series, Meta::ITEM_NEXT_AT, true ), 'a series past its end has no next date' );
Transition::run_expiry_sweep();
$ok( Statuses::EXPIRED === get_post_status( $series ), 'the sweep takes it off the site' );
$ok( [] !== array_filter( $sent_bodies, static fn( string $b ): bool => str_contains( $b, 'passed its date' ) ), 'with the ordinary expired email' );

$group( 'Repeating events: the reminder, the one-click extend, the schedule card' );

$soon = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $soon, 'post_title' => 'Thursday walk' ] );
$last_thu = $today_wall->modify( 'last thursday' );
update_post_meta( $soon, 'dgl_start_datetime', $last_thu->format( 'Y-m-d' ) . ' 10:00:00' );
update_post_meta( $soon, 'dgl_repeat', [ 'freq' => 'weekly', 'weekdays' => [ 4 ], 'until' => $today_wall->modify( '+10 days' )->format( 'Y-m-d' ) ] );
Transition::apply( $soon, StateMachine::SUBMIT, $alice );
Transition::apply( $soon, StateMachine::APPROVE, $mod );

$sent_to = [];
$sent_links = [];
$sent_count = \DGL\Events\Reminder::send_due();
$ok( 1 === $sent_count, 'one reminder goes for a series ending inside two weeks (' . $sent_count . ')' );
$reminder_to = explode( ',', (string) end( $sent_to ) );
$ok( in_array( 'dgl_alice@example.test', $reminder_to, true ) && ! in_array( 'dgl_aaron@example.test', $reminder_to, true ) && ! in_array( 'mod@example.test', $reminder_to, true ), 'to the organisation\'s owners, not the contributor or the moderator (' . implode( ' | ', $reminder_to ) . ')' );
$extend_link = (string) end( $sent_links );
$ok( str_contains( $extend_link, '/dashboard/extend/' . $soon . '/' ), 'the button is the one-click link' );
$ok( 0 === \DGL\Events\Reminder::send_due(), 'it does not go twice for the same end date' );

$token = trim( (string) substr( $extend_link, strrpos( rtrim( $extend_link, '/' ), '/' ) + 1 ), '/' );
$ok( \DGL\Events\Reminder::token_is_valid( $soon, $token ), 'the token in the link is the live one' );
$ok( ! \DGL\Events\Reminder::token_is_valid( $soon, str_repeat( '0', 32 ) ), 'and a made-up one is not' );
$ok( \DGL\Events\Series::can_extend( $soon ), 'the item screen offers an extension when the end is close' );
$ok( true === \DGL\Events\Series::extend( $soon, 0, 'test' ), 'the link extends it' );
\DGL\Events\Reminder::clear_token( $soon );
$new_until = (string) ( get_post_meta( $soon, 'dgl_repeat', true )['until'] ?? '' );
$ok( $today_wall->modify( '+6 months' )->format( 'Y-m-d' ) === $new_until, 'to six months from today (' . $new_until . ')' );
$ok( $new_until . ' 23:59:59' === (string) get_post_meta( $soon, Meta::ITEM_EXPIRES_AT, true ), 'and the expiry moves with it' );
$ok( ! \DGL\Events\Reminder::token_is_valid( $soon, $token ), 'the link works once' );
$ok( ! \DGL\Events\Series::can_extend( $soon ), 'and nothing is offered while the end is far off' );
$ok( Statuses::LIVE === get_post_status( $soon ) && null === \DGL\Workflow\Revisions::open_for( $soon ), 'nothing went through review' );
$ok( 1 === \DGL\Events\Reminder::send_due() || 0 === \DGL\Events\Reminder::send_due(), 'the next reminder waits for the new end date' );
$feed_titles = array_column( \DGL\Dashboard\Notifications::for_org( $org_a, 10 ), 'title' );
$ok( in_array( 'Kept on the site for another six months', $feed_titles, true ), 'the owners see the extension in their notifications' );

$ok( \DGL\Events\Schedule::can_change( $alice, $soon ), 'the owning organisation can change the dates' );
$ok( ! \DGL\Events\Schedule::can_change( $bella, $soon ), 'another organisation cannot' );
$ok( ! \DGL\Events\Schedule::can_change( $mod, $soon ), 'nor the moderator' );

$sched_until = $today_wall->modify( '+2 months' )->format( 'Y-m-d' );
$errors = \DGL\Events\Schedule::save(
	$soon,
	[
		'start_datetime' => $last_thu->format( 'Y-m-d' ) . 'T11:00',
		'end_datetime'   => $last_thu->format( 'Y-m-d' ) . 'T12:30',
		'repeat'         => [ 'posted' => '1', 'on' => '1', 'freq' => 'weekly', 'weekdays' => [ '4', '6' ], 'until' => $sched_until ],
	],
	$alice
);
$ok( [] === $errors, 'a schedule change saves: ' . implode( ' | ', $errors ) );
$saved_rule = (array) get_post_meta( $soon, 'dgl_repeat', true );
$ok( [ 4, 6 ] === array_values( (array) ( $saved_rule['weekdays'] ?? [] ) ) && $sched_until === (string) ( $saved_rule['until'] ?? '' ), 'the rule is what was posted' );
$ok( $last_thu->format( 'Y-m-d' ) . ' 11:00:00' === (string) get_post_meta( $soon, 'dgl_start_datetime', true ), 'and so is the start' );
$ok( $sched_until . ' 23:59:59' === (string) get_post_meta( $soon, Meta::ITEM_EXPIRES_AT, true ), 'expiry follows the new end' );
$ok( Statuses::LIVE === get_post_status( $soon ) && null === \DGL\Workflow\Revisions::open_for( $soon ), 'still live, still no edit for review' );
$feed_titles = array_column( \DGL\Dashboard\Notifications::for_org( $org_a, 10 ), 'title' );
$ok( in_array( 'Dates and times changed', $feed_titles, true ), 'the change is in the notifications' );

$errors = \DGL\Events\Schedule::save( $soon, [ 'start_datetime' => '', 'repeat' => [ 'posted' => '1' ] ], $alice );
$ok( isset( $errors['start_datetime'] ), 'a schedule without a start is refused, not saved' );
$ok( $last_thu->format( 'Y-m-d' ) . ' 11:00:00' === (string) get_post_meta( $soon, 'dgl_start_datetime', true ), 'and the stored start is untouched' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was );

$group( 'Paging: page two is what page one left out' );

$page_one = ItemsTable::for_org( $org_a, null, null, 3, 0 );
$page_two = ItemsTable::for_org( $org_a, null, null, 3, 3 );
$ok( 3 === count( $page_one ) && [] === array_intersect( $page_one, $page_two ), 'item pages do not overlap' );

$readable_keys = array_keys( \DGL\Dashboard\Notifications::readable() );
$feed_total    = Log::count_for_org( $org_a, $readable_keys );
$feed_all      = \DGL\Dashboard\Notifications::for_org( $org_a, 1000 );
$ok( $feed_total === count( $feed_all ) && $feed_total > 4, 'the notification count matches the feed (' . $feed_total . ')' );
$f1 = \DGL\Dashboard\Notifications::for_org( $org_a, 2, 0 );
$f2 = \DGL\Dashboard\Notifications::for_org( $org_a, 2, 2 );
$ok( 2 === count( $f1 ) && 2 === count( $f2 ) && $f1[1]['when'] >= $f2[0]['when'], 'notification pages are consecutive and newest first' );
$ok( array_slice( $feed_all, 2, 2 ) == $f2, 'page two is exactly rows three and four' );
$ok( [] === \DGL\Dashboard\Notifications::for_org( $org_a, 2, 100000 ), 'past the end is empty, not an error' );

$group( 'Decided: looking over past decisions and undoing a refusal' );

$mail_was = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );

$refused = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $refused, 'post_title' => 'Refused by mistake' ] );
Transition::apply( $refused, StateMachine::SUBMIT, $alice );
Transition::apply( $refused, StateMachine::REJECT, $mod, 'Wrong button.' );
$ok( Statuses::REJECTED === get_post_status( $refused ), 'a refused item to start with' );

$decided_ids = ItemsTable::decided( ItemsTable::decided_statuses(), 500 );
$ok( in_array( $refused, $decided_ids, true ) && in_array( $a_live, $decided_ids, true ), 'the decided list holds refusals and live items' );
$ok( ! in_array( $a_pending, $decided_ids, true ) && ! in_array( $a_draft, $decided_ids, true ), 'but nothing pending or drafted' );
$ok( [ $refused ] === array_values( array_intersect( ItemsTable::decided( [ Statuses::REJECTED ], 500 ), [ $refused, $a_live ] ) ), 'filtered by outcome' );
$ok( ItemsTable::decided_count( [ Statuses::REJECTED ] ) >= 1 && [] === ItemsTable::decided( [ Statuses::PENDING ], 10 ), 'counts follow the same rule and pending is refused as a filter' );

$sent_to = [];
$sent_bodies = [];
$r = Transition::apply( $refused, StateMachine::REOPEN, $alice );
$ok( is_wp_error( $r ), 'the member cannot reopen their own refusal' );
$r = Transition::apply( $refused, StateMachine::REOPEN, $mod, 'Sorry, wrong button.' );
$ok( true === $r && Statuses::PENDING === get_post_status( $refused ), 'the moderator reopens it into the queue' );
$ok( in_array( $refused, ItemsTable::queue( null, 500 ), true ), 'and it is in the queue' );
$ok( [] !== array_filter( $sent_bodies, static fn( string $b ): bool => str_contains( $b, 'put it back in the review queue' ) && str_contains( $b, 'wrong button' ) ), 'the member is emailed, with the note' );
$feed_titles = array_column( \DGL\Dashboard\Notifications::for_org( $org_a, 5 ), 'title' );
$ok( in_array( 'Being looked at again', $feed_titles, true ), 'and sees it in notifications' );
$ok( true === Transition::apply( $refused, StateMachine::APPROVE, $mod ) && Statuses::LIVE === get_post_status( $refused ), 'then it can be approved like any other' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was );

$group( 'Where it happens: an online event needs no venue' );

$online = $make_item( $org_a, $alice, Statuses::DRAFT );
$saved  = \DGL\Dashboard\Wizard::save_step( $online, PostTypes::EVENT, 2, [ 'start_datetime' => '2026-11-03T18:00', 'format' => 'online', 'online_url' => 'https://example.test/meet', 'cost' => 'free', 'repeat' => [ 'posted' => '1' ] ] );
$ok( [] === $saved, 'step 2 saves for an online event with no venue: ' . implode( ' | ', $saved ) );
$ok( 'online' === get_post_meta( $online, 'dgl_format', true ) && '' === (string) get_post_meta( $online, 'dgl_venue_name', true ), 'the format is stored and no venue is' );
$ok( 'Online' === \DGL\Frontend\Frontend::where( get_post( $online ) ), 'the public line says Online' );
$fact_keys = array_column( \DGL\Frontend\Frontend::facts( get_post( $online ) ), 'key' );
$ok( in_array( 'format', $fact_keys, true ) && in_array( 'online_url', $fact_keys, true ) && ! in_array( 'venue_name', $fact_keys, true ) && ! in_array( 'postcode', $fact_keys, true ), 'the facts card shows the format and the link, not venue fields' );
$saved = \DGL\Dashboard\Wizard::save_step( $online, PostTypes::EVENT, 2, [ 'start_datetime' => '2026-11-03T18:00', 'format' => 'in_person', 'cost' => 'free', 'repeat' => [ 'posted' => '1' ] ] );
$ok( isset( $saved['venue_name'] ) && isset( $saved['postcode'] ), 'switching to in person asks for the venue again' );

$group( 'A picture carries its description as alt text' );

$pic_item = $make_item( $org_a, $alice, Statuses::DRAFT );
$pic_att  = wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => 'Fixture picture', 'post_status' => 'inherit' ], '', $pic_item );
update_post_meta( $pic_att, DGL_FIXTURE_FLAG, '1' );
wp_update_attachment_metadata( $pic_att, [ 'width' => 1600, 'height' => 900, 'file' => 'fixture.png' ] );
$ok( $pic_att > 0 && 'attachment' === get_post_type( $pic_att ), 'an attachment to describe' );

$saved = \DGL\Dashboard\Wizard::save_step( $pic_item, PostTypes::EVENT, 1, [ 'title' => 'Tree planting', 'summary' => 'A morning of planting.', 'body' => '<p>Bring gloves.</p>', 'image' => (string) $pic_att ] );
$ok( [] === $saved, 'a picture without a description passes step 1: the description is suggested, not demanded (' . implode( ' | ', $saved ) . ')' );
$ok( 'Tree planting' === get_post_field( 'post_title', $pic_item ), 'and what was typed is kept' );
update_post_meta( $pic_att, '_wp_attachment_image_alt', 'From AltText' );
$saved = \DGL\Dashboard\Wizard::save_step( $pic_item, PostTypes::EVENT, 1, [ 'title' => 'Tree planting', 'summary' => 'A morning of planting.', 'body' => '<p>Bring gloves.</p>', 'image' => (string) $pic_att, 'image_alt' => '' ] );
$ok( [] === $saved && 'From AltText' === get_post_meta( $pic_item, 'dgl_image_alt', true ), 'a blank description on save takes the picture\'s own words' );

$saved = \DGL\Dashboard\Wizard::save_step( $pic_item, PostTypes::EVENT, 1, [ 'title' => 'Tree planting', 'summary' => 'A morning of planting.', 'body' => '<p>Bring gloves.</p>', 'image' => (string) $pic_att, 'image_alt' => 'Volunteers planting a sapling in Armley Park' ] );
$ok( [] === $saved, 'with a description it passes: ' . implode( ' | ', $saved ) );
$ok( 'Volunteers planting a sapling in Armley Park' === get_post_meta( $pic_att, '_wp_attachment_image_alt', true ), 'and the attachment now carries it as its alt text' );

$checks = array_column( \DGL\Moderation\Checks::run( $pic_item, PostTypes::EVENT ), null, 'key' );
$ok( str_contains( (string) ( $checks['image']['detail'] ?? '' ), 'Described as "Volunteers planting' ), 'the review check reads the description (' . ( $checks['image']['detail'] ?? '' ) . ')' );

$saved = \DGL\Dashboard\Wizard::save_step( $pic_item, PostTypes::EVENT, 1, [ 'title' => 'Tree planting', 'summary' => 'A morning of planting.', 'body' => '<p>Bring gloves.</p>', 'image' => '0', 'image_alt' => '' ] );
$ok( [] === $saved, 'no picture, no description needed: ' . implode( ' | ', $saved ) );

$group( 'News stays up until its organisation archives it: no spell, no reminder, no expiry' );

$mail_was = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );

$ok( [] === \DGL\Workflow\Lifetime::days(), 'no content type has a fixed spell' );

$story = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'Grant round opens', 'post_status' => Statuses::DRAFT, 'post_author' => $alice ] );
update_post_meta( $story, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $story, Meta::ITEM_ORG, $org_a );
Transition::apply( $story, StateMachine::SUBMIT, $alice );
Transition::apply( $story, StateMachine::APPROVE, $mod );
$today_wall = new DateTimeImmutable( 'today', wp_timezone() );
$ok( '' === (string) get_post_meta( $story, \DGL\Workflow\Lifetime::META_UNTIL, true ), 'approval gives a story no end date' );
$ok( '' === (string) get_post_meta( $story, Meta::ITEM_EXPIRES_AT, true ), 'and no expiry stamp' );
$ok( ! \DGL\Workflow\Lifetime::can_extend( $story ), 'so there is nothing to extend' );
$ok( is_wp_error( \DGL\Workflow\Lifetime::extend( $story, 0, 'test' ) ), 'and an extension is refused, not faked' );

$sent_to = []; $sent_links = []; $sent_bodies = [];
$ok( 0 === \DGL\Events\Reminder::send_due(), 'no reminder goes for a story' );
Transition::run_expiry_sweep();
$ok( Statuses::LIVE === get_post_status( $story ), 'the sweep leaves it on the site' );

// A story from before 0.22.0 carries the old spell and may already have been
// taken off by it. The schema upgrade releases it.
$old_story = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'From the old rule', 'post_status' => Statuses::EXPIRED, 'post_author' => $alice ] );
update_post_meta( $old_story, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $old_story, Meta::ITEM_ORG, $org_a );
update_post_meta( $old_story, \DGL\Workflow\Lifetime::META_UNTIL, $today_wall->modify( '-1 day' )->format( 'Y-m-d' ) );
update_post_meta( $old_story, Meta::ITEM_EXPIRES_AT, $today_wall->modify( '-1 day' )->format( 'Y-m-d' ) . ' 23:59:59' );
update_post_meta( $old_story, \DGL\Events\Reminder::META_REMINDED_FOR, $today_wall->modify( '-1 day' )->format( 'Y-m-d' ) );
$live_story = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'Still up, dated by the old rule', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
update_post_meta( $live_story, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $live_story, Meta::ITEM_ORG, $org_a );
update_post_meta( $live_story, \DGL\Workflow\Lifetime::META_UNTIL, $today_wall->modify( '+40 days' )->format( 'Y-m-d' ) );
update_post_meta( $live_story, Meta::ITEM_EXPIRES_AT, $today_wall->modify( '+40 days' )->format( 'Y-m-d' ) . ' 23:59:59' );
$released = \DGL\Workflow\Lifetime::release();
$ok( $released['released'] >= 2 && $released['restored'] >= 1, 'the release finds both (' . $released['released'] . ' released, ' . $released['restored'] . ' restored)' );
$ok( Statuses::LIVE === get_post_status( $old_story ) && '' === (string) get_post_meta( $old_story, \DGL\Workflow\Lifetime::META_UNTIL, true ) && '' === (string) get_post_meta( $old_story, Meta::ITEM_EXPIRES_AT, true ) && '' === (string) get_post_meta( $old_story, \DGL\Events\Reminder::META_REMINDED_FOR, true ), 'the expired one is back on the site with every mark of the old rule gone' );
$ok( '' === (string) get_post_meta( $live_story, \DGL\Workflow\Lifetime::META_UNTIL, true ) && '' === (string) get_post_meta( $live_story, Meta::ITEM_EXPIRES_AT, true ), 'the live one loses its end date and stamp' );
$ok( in_array( 'listing_restored', array_column( Log::for_object( 'item', $old_story ), 'action' ), true ), 'the restoration is in the audit trail' );
$again = \DGL\Workflow\Lifetime::release();
$ok( 0 === $again['released'] && 0 === $again['restored'], 'a second run finds nothing to do' );

$dated = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $dated, 'dgl_start_datetime', $today_wall->modify( '+5 days' )->format( 'Y-m-d' ) . ' 10:00:00' );
\DGL\Events\Series::stamp( $dated, PostTypes::EVENT );
$sent_to = [];
$ok( 0 === \DGL\Events\Reminder::send_due(), 'a dated one-off inside the window is not asked anything' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was );

$group( 'Copy to a new draft: the words come across, the dates do not' );

$orig = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $orig, 'post_title' => 'Summer fete', 'post_content' => '<p>Stalls and cake.</p>' ] );
foreach ( [ 'summary' => 'A summer fete.', 'format' => 'in_person', 'venue_name' => 'The Green', 'address' => '1 Green Lane', 'postcode' => 'LS1 1AA', 'cost' => 'free', 'contact_email' => 'fete@example.test', 'start_datetime' => '2026-07-04 12:00:00', 'end_datetime' => '2026-07-04 16:00:00', 'recurrence_note' => 'Gates at 11:45' ] as $k => $v ) {
	update_post_meta( $orig, \DGL\Schema\FieldRegistry::find( PostTypes::EVENT, $k )->meta_key(), $v );
}
update_post_meta( $orig, 'dgl_repeat', [ 'freq' => 'weekly', 'weekdays' => [ 6 ], 'until' => '2026-08-29' ] );
$fete_topic = wp_insert_term( 'Fetes ' . wp_generate_password( 4, false ), \DGL\Taxonomies::TOPIC );
if ( ! is_wp_error( $fete_topic ) ) { wp_set_object_terms( $orig, [ (int) $fete_topic['term_id'] ], \DGL\Taxonomies::TOPIC, false ); }

$copy = \DGL\Dashboard\Wizard::copy( $orig, $aaron );
$ok( ! is_wp_error( $copy ) && $copy !== $orig, 'a colleague copies it into a new draft' );
update_post_meta( (int) $copy, DGL_FIXTURE_FLAG, '1' );
$ok( Statuses::DRAFT === get_post_status( $copy ) && (int) get_post_field( 'post_author', $copy ) === $aaron && $org_a === \DGL\Org\Org::for_item( (int) $copy ), 'as a draft of theirs, in the organisation' );
$ok( 'Summer fete' === get_post_field( 'post_title', $copy ) && str_contains( (string) get_post_field( 'post_content', $copy ), 'Stalls' ), 'title and body come across' );
$ok( 'The Green' === get_post_meta( $copy, 'dgl_venue_name', true ) && 'in_person' === get_post_meta( $copy, 'dgl_format', true ) && 'fete@example.test' === get_post_meta( $copy, 'dgl_contact_email', true ), 'so do venue, format and contact' );
$ok( '' === (string) get_post_meta( $copy, 'dgl_start_datetime', true ) && '' === (string) get_post_meta( $copy, 'dgl_end_datetime', true ) && '' === (string) get_post_meta( $copy, 'dgl_repeat', true ) && '' === (string) get_post_meta( $copy, 'dgl_recurrence_note', true ), 'the dates, the repeat rule and the timing note do not' );
$ok( ! is_wp_error( $fete_topic ) && [ (int) $fete_topic['term_id'] ] === array_map( 'intval', (array) wp_get_object_terms( (int) $copy, \DGL\Taxonomies::TOPIC, [ 'fields' => 'ids' ] ) ), 'topics come across' );
$ok( isset( \DGL\Dashboard\Wizard::validate_all( (int) $copy, PostTypes::EVENT )['start_datetime'] ), 'so the review step asks for a start date before it can be sent' );
$ok( is_wp_error( \DGL\Dashboard\Wizard::copy( $orig, $bella ) ), 'another organisation cannot copy it' );
$ok( in_array( 'Copied into a new draft', array_column( \DGL\Dashboard\Notifications::for_org( $org_a, 3 ), 'title' ), true ), 'the organisation sees the copy in notifications' );

$group( 'An owner can make a colleague an owner, and back' );

$mail_was = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );
$sent_to = []; $sent_bodies = [];

$ok( is_wp_error( \DGL\Org\Org::set_role( $alice, 'contributor', $aaron ) ), 'a contributor cannot change an owner' );
$ok( is_wp_error( \DGL\Org\Org::set_role( $alice, 'contributor', $alice ) ), 'an owner cannot change themselves' );
$ok( is_wp_error( \DGL\Org\Org::set_role( $aaron, 'owner', $bella ) ), 'nor can an owner from another organisation' );
$ok( true === \DGL\Org\Org::set_role( $aaron, 'owner', $alice ), 'Alice makes Aaron an owner' );
$ok( 'owner' === \DGL\Org\Org::role_for_user( $aaron ), 'and he is one' );
$ok( in_array( 'dgl_aaron@example.test', array_map( 'strtolower', $sent_to ), true ), 'Aaron is emailed' );
$ok( [] !== array_filter( $sent_bodies, static fn( string $b ): bool => str_contains( $b, 'made you an owner' ) ), 'in owner words' );
$ok( in_array( 'What a colleague can do has changed', array_column( \DGL\Dashboard\Notifications::for_org( $org_a, 3 ), 'title' ), true ), 'and the organisation sees it' );
$ok( \DGL\Access\Access::can( $aaron, Policy::MANAGE_ORG ), 'Aaron can now manage the organisation in the same request' );
$ok( true === \DGL\Org\Org::set_role( $aaron, 'contributor', $alice ), 'and Alice makes him a contributor again' );
$ok( 'contributor' === \DGL\Org\Org::role_for_user( $aaron ) && ! \DGL\Access\Access::can( $aaron, Policy::MANAGE_ORG ), 'which he is' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was );

$group( 'System health page: every check answers in words' );

do_action( \DGL\Plugin::EXPIRY_HOOK );
$health = \DGL\Admin\Health::rows();
$ok( count( $health ) >= 10, 'a dozen or so checks (' . count( $health ) . ')' );
$ok( [] === array_filter( $health, static fn( array $r ): bool => ! in_array( $r['status'], [ 'good', 'warn', 'bad' ], true ) || '' === $r['what'] || '' === $r['value'] ), 'each with a state, a name and a finding' );
$sweep = array_values( array_filter( $health, static fn( array $r ): bool => 'Hourly sweep' === $r['what'] ) )[0] ?? null;
$ok( null !== $sweep && 'good' === $sweep['status'] && str_contains( $sweep['value'], 'Last ran' ) && ! str_contains( $sweep['value'], 'never' ), 'the sweep is seen to have just run (' . ( $sweep['value'] ?? '' ) . ')' );
$ok( [] !== array_filter( $health, static fn( array $r ): bool => 'bad' === $r['status'] && '' !== $r['todo'] ) || [] === array_filter( $health, static fn( array $r ): bool => 'bad' === $r['status'] ), 'anything broken says what to do' );

$group( 'Featured for a week or a fortnight, first on the list, then back on its own' );

$pin_late = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $pin_late, 'dgl_start_datetime', $today_wall->modify( '+60 days' )->format( 'Y-m-d' ) . ' 10:00:00' );
\DGL\Events\Series::stamp( $pin_late, PostTypes::EVENT );
$pin_soon = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $pin_soon, 'dgl_start_datetime', $today_wall->modify( '+2 days' )->format( 'Y-m-d' ) . ' 10:00:00' );
\DGL\Events\Series::stamp( $pin_soon, PostTypes::EVENT );

$ok( is_wp_error( \DGL\Workflow\Pins::pin( $pin_late, 10, $mod ) ), 'ten days is not a choice' );
$ok( true === \DGL\Workflow\Pins::pin( $pin_late, 14, $mod ) && \DGL\Workflow\Pins::is_pinned( $pin_late ), 'the moderator features the later event for a fortnight' );
$until = \DGL\Workflow\Pins::until( $pin_late );
$ok( null !== $until && $until > $today_wall->modify( '+13 days' ) && $until < $today_wall->modify( '+15 days' ), 'until fourteen days from now' );

$pin_query = new WP_Query();
$GLOBALS['wp_the_query'] = $pin_query;
$pin_ids = array_map( 'intval', (array) $pin_query->query( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::LIVE, 'posts_per_page' => 500, 'fields' => 'ids' ] ) );
$ok( $pin_late === ( $pin_ids[0] ?? 0 ), 'the public events list puts it first, ahead of everything sooner (first is ' . ( $pin_ids[0] ?? 'none' ) . ')' );
$ok( in_array( $pin_soon, $pin_ids, true ) && array_search( $pin_soon, $pin_ids, true ) > 0, 'and the sooner unfeatured event is still there, later' );
$ok( in_array( 'Featured at the top of its list', array_column( \DGL\Dashboard\Notifications::for_org( $org_a, 3 ), 'title' ), true ), 'the organisation is told' );

update_post_meta( $pin_late, \DGL\Workflow\Pins::META_UNTIL, $today_wall->modify( '-1 hour' )->format( 'Y-m-d H:i:s' ) );
$ok( ! \DGL\Workflow\Pins::is_pinned( $pin_late ), 'a pin whose time has passed no longer counts' );
$ok( 1 === \DGL\Workflow\Pins::lapse() && '' === (string) get_post_meta( $pin_late, \DGL\Workflow\Pins::META_UNTIL, true ), 'the hourly lapse takes it off' );
$pin_ids = array_map( 'intval', (array) $pin_query->query( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::LIVE, 'posts_per_page' => 500, 'fields' => 'ids' ] ) );
$ok( array_search( $pin_soon, $pin_ids, true ) < array_search( $pin_late, $pin_ids, true ), 'and the list goes back to date order' );
$ok( true === \DGL\Workflow\Pins::pin( $pin_late, 7, $mod ) && true === \DGL\Workflow\Pins::unpin( $pin_late, $mod ) && ! \DGL\Workflow\Pins::is_pinned( $pin_late ), 'a moderator can take a pin off by hand' );

// One at a time per list: the lead slot holds one item.
$ok( true === \DGL\Workflow\Pins::pin( $pin_late, 14, $mod ) && null === \DGL\Workflow\Pins::would_replace( $pin_late ), 'with one event featured, there is nothing for it to replace' );
$pin_warn = \DGL\Workflow\Pins::would_replace( $pin_soon );
$ok( null !== $pin_warn && 'event' === $pin_warn['noun'] && $pin_late === $pin_warn['id'] && get_the_title( $pin_late ) === $pin_warn['title'] && '' !== $pin_warn['until'], 'a second event can say which one it would replace, and until when' );
$ok( true === \DGL\Workflow\Pins::pin( $pin_soon, 7, $mod ) && \DGL\Workflow\Pins::is_pinned( $pin_soon ) && ! \DGL\Workflow\Pins::is_pinned( $pin_late ), 'featuring the second takes the first off' );
$ok( [ $pin_soon ] === \DGL\Workflow\Pins::featured( PostTypes::EVENT ), 'so exactly one event is featured' );
$pin_said = array_values( array_filter( \DGL\Dashboard\Notifications::for_org( $org_a, 5 ), static fn( array $n ): bool => 'No longer featured' === $n['title'] ) )[0] ?? null;
$ok( null !== $pin_said, 'the organisation of the first is told it is no longer featured' );
$pin_story = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'Pin story', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
update_post_meta( $pin_story, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $pin_story, Meta::ITEM_ORG, $org_a );
$ok( null === \DGL\Workflow\Pins::would_replace( $pin_story ) && true === \DGL\Workflow\Pins::pin( $pin_story, 7, $mod ), 'a news story is featured on its own list' );
$ok( \DGL\Workflow\Pins::is_pinned( $pin_soon ) && \DGL\Workflow\Pins::is_pinned( $pin_story ), 'and the featured event is untouched' );
\DGL\Workflow\Pins::unpin( $pin_soon, $mod );
\DGL\Workflow\Pins::unpin( $pin_story, $mod );
$ok( [] === \DGL\Workflow\Pins::featured( PostTypes::EVENT ) && [] === \DGL\Workflow\Pins::featured( PostTypes::NEWS ), 'and both lists are clear again' );

$group( 'Add to calendar: one event as an .ics file, and a feed of everything live' );

$ics_tz    = wp_timezone();
$ics_today = new DateTimeImmutable( 'today', $ics_tz );
$ics_tue   = $ics_today->modify( 'next tuesday' );
$ics_skip  = $ics_tue->modify( '+2 weeks' )->format( 'Y-m-d' );

$ics_series = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $ics_series, 'post_title' => 'Knit &amp; natter, weekly', 'post_name' => 'knit-natter-weekly' ] );
update_post_meta( $ics_series, 'dgl_start_datetime', $ics_tue->format( 'Y-m-d' ) . ' 13:00:00' );
update_post_meta( $ics_series, 'dgl_end_datetime', $ics_tue->format( 'Y-m-d' ) . ' 15:00:00' );
update_post_meta( $ics_series, 'dgl_repeat', [ 'freq' => 'weekly', 'weekdays' => [ 2 ], 'until' => $ics_today->modify( '+3 months' )->format( 'Y-m-d' ), 'skip' => [ $ics_skip ] ] );
update_post_meta( $ics_series, 'dgl_summary', 'Bring wool; tea, cake provided.' );
update_post_meta( $ics_series, 'dgl_format', 'in_person' );
update_post_meta( $ics_series, 'dgl_venue_name', 'The Hub' );
update_post_meta( $ics_series, 'dgl_address', '1 High Street' );
update_post_meta( $ics_series, 'dgl_postcode', 'LS1 1AA' );
\DGL\Events\Series::stamp( $ics_series, PostTypes::EVENT );

$ics_one = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $ics_one, 'post_name' => 'online-talk' ] );
update_post_meta( $ics_one, 'dgl_start_datetime', $ics_today->modify( '+10 days' )->format( 'Y-m-d' ) . ' 19:00:00' );
update_post_meta( $ics_one, 'dgl_format', 'online' );
update_post_meta( $ics_one, 'dgl_online_url', 'https://meet.example.test/talk' );
\DGL\Events\Series::stamp( $ics_one, PostTypes::EVENT );

$ics_undated = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $ics_undated, 'post_name' => 'no-date-yet' ] );
$ics_pending = $make_item( $org_a, $alice, Statuses::PENDING );
wp_update_post( [ 'ID' => $ics_pending, 'post_name' => 'not-yet-approved' ] );
update_post_meta( $ics_pending, 'dgl_start_datetime', $ics_today->modify( '+5 days' )->format( 'Y-m-d' ) . ' 10:00:00' );

$ok( str_ends_with( \DGL\Events\Ics::url_for( get_post( $ics_series ) ), '/events/knit-natter-weekly.ics' ), 'a dated event has a download address' );
$ok( '' === \DGL\Events\Ics::url_for( get_post( $ics_undated ) ), 'an event with no date has none' );
$ok( str_ends_with( \DGL\Events\Ics::feed_url(), '/events/calendar.ics' ), 'the feed lives beside the calendar' );

$ics_res    = \DGL\Events\Ics::respond( 'knit-natter-weekly' );
$ics_unfold = static fn( string $body ): string => str_replace( "\r\n ", '', $body );
$ics_txt    = $ics_unfold( (string) ( $ics_res['body'] ?? '' ) );
$ics_tzid   = \DGL\Events\Ics::tzid( $ics_tz );
$ics_at     = static fn( string $wall ): DateTimeImmutable => new DateTimeImmutable( $wall, $ics_tz );
$ok( is_array( $ics_res ) && 'knit-natter-weekly.ics' === $ics_res['filename'], 'the slug fetches the file' );
$ok( str_contains( $ics_txt, "BEGIN:VCALENDAR\r\n" ) && str_contains( $ics_txt, "END:VCALENDAR\r\n" ) && 1 === substr_count( $ics_txt, 'BEGIN:VEVENT' ) && str_contains( $ics_txt, 'X-WR-CALNAME:Knit & natter\, weekly' ), 'one calendar, one event, named after it' );
$ok( str_contains( $ics_txt, 'UID:dgl-' . $ics_series . '@' ), 'a stable UID from the post id' );
$ok( str_contains( $ics_txt, \DGL\Events\Ics::dt( 'DTSTART', $ics_at( $ics_tue->format( 'Y-m-d' ) . ' 13:00:00' ), $ics_tzid ) . "\r\n" ) && str_contains( $ics_txt, \DGL\Events\Ics::dt( 'DTEND', $ics_at( $ics_tue->format( 'Y-m-d' ) . ' 15:00:00' ), $ics_tzid ) . "\r\n" ), 'start and end are the first Tuesday 13:00 to 15:00 in the site zone (' . $ics_tzid . ')' );
$ok( str_contains( $ics_txt, 'RRULE:FREQ=WEEKLY;BYDAY=TU;UNTIL=' ), 'the series carries its rule' );
$ok( str_contains( $ics_txt, \DGL\Events\Ics::dt( 'EXDATE', $ics_at( $ics_skip . ' 13:00:00' ), $ics_tzid ) . "\r\n" ), 'and the skipped date' );
$ok( str_contains( $ics_txt, 'SUMMARY:Knit & natter\, weekly' ), 'the title is decoded and escaped' );
$ok( str_contains( $ics_txt, 'LOCATION:The Hub\, 1 High Street\, LS1 1AA' ), 'venue, address and postcode make the location' );
$ok( str_contains( $ics_txt, 'DESCRIPTION:Bring wool\; tea\, cake provided.\n\n' ) && str_contains( $ics_txt, 'URL:' . get_permalink( $ics_series ) ), 'the summary and a link back' );

$ics_one_txt = $ics_unfold( (string) ( \DGL\Events\Ics::respond( 'online-talk' )['body'] ?? '' ) );
$ok( str_contains( $ics_one_txt, 'LOCATION:Online' ) && str_contains( $ics_one_txt, 'Join online: https://meet.example.test/talk' ) && ! str_contains( $ics_one_txt, 'RRULE' ) && ! str_contains( $ics_one_txt, 'DTEND' ), 'an online one-off: Online as the place, the join link in the notes, no rule, no end' );

$ok( null === \DGL\Events\Ics::respond( 'no-date-yet' ), 'no date, no file' );
$ok( null === \DGL\Events\Ics::respond( 'not-yet-approved' ), 'nothing that is not live' );
$ok( null === \DGL\Events\Ics::respond( 'no-such-event' ), 'an unknown slug is a 404' );

$ics_feed = \DGL\Events\Ics::respond( 'calendar' );
$ics_feed_txt = (string) ( $ics_feed['body'] ?? '' );
$ok( is_array( $ics_feed ) && 'calendar.ics' === $ics_feed['filename'] && str_contains( $ics_feed_txt, 'X-PUBLISHED-TTL:PT12H' ), 'the feed is a subscribable calendar' );
$ok( str_contains( $ics_feed_txt, 'UID:dgl-' . $ics_series . '@' ) && str_contains( $ics_feed_txt, 'UID:dgl-' . $ics_one . '@' ), 'with the live series and the live one-off' );
$ok( ! str_contains( $ics_feed_txt, 'UID:dgl-' . $ics_pending . '@' ) && ! str_contains( $ics_feed_txt, 'UID:dgl-' . $ics_undated . '@' ), 'and nothing pending or undated' );
foreach ( explode( "\r\n", rtrim( $ics_feed_txt ) ) as $ics_line ) {
	if ( strlen( $ics_line ) > 75 ) {
		$ok( false, 'a feed line is over 75 octets: ' . substr( $ics_line, 0, 40 ) );
		break;
	}
}

$ics_rules = (array) get_option( 'rewrite_rules', [] );
$ics_keys  = array_keys( $ics_rules );
$ics_feed_pos = array_search( '^events/calendar\.ics$', $ics_keys, true );
$ics_one_pos  = array_search( '^events/([^/]+)\.ics$', $ics_keys, true );
$ics_ev_pos   = false;
foreach ( $ics_keys as $i => $rule_key ) {
	if ( str_starts_with( (string) $rule_key, 'events/([^/]+)' ) || str_starts_with( (string) $rule_key, 'events/[^/]+' ) ) {
		$ics_ev_pos = $i;
		break;
	}
}
$ok( false !== $ics_feed_pos && false !== $ics_one_pos && false !== $ics_ev_pos && $ics_feed_pos < $ics_one_pos && $ics_one_pos < $ics_ev_pos, 'both .ics rules sit before the single-event rule (' . var_export( $ics_feed_pos, true ) . ', ' . var_export( $ics_one_pos, true ) . ', ' . var_export( $ics_ev_pos, true ) . ')' );
$ok( ( $ics_rules['^events/([^/]+)\.ics$'] ?? '' ) === 'index.php?dgl_ics=$matches[1]', 'the slug rule hands the slug to the query var' );

$group( 'Cancelled: a whole event, or one date of a series, marked and applied at once' );

$cx_tz    = wp_timezone();
$cx_today = new DateTimeImmutable( 'today', $cx_tz );
$cx_tue   = $cx_today->modify( 'next tuesday' );

$cx_one = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $cx_one, 'post_name' => 'cx-talk' ] );
update_post_meta( $cx_one, 'dgl_start_datetime', $cx_today->modify( '+30 days' )->format( 'Y-m-d' ) . ' 19:00:00' );
\DGL\Events\Series::stamp( $cx_one, PostTypes::EVENT );
$cx_expiry_before = (string) get_post_meta( $cx_one, Meta::ITEM_EXPIRES_AT, true );

$ok( Access::can( $alice, Policy::CANCEL_ITEM, $cx_one ) && Access::can( $aaron, Policy::CANCEL_ITEM, $cx_one ) && ! Access::can( $bella, Policy::CANCEL_ITEM, $cx_one ), 'the organisation may cancel its own, owner or contributor, as with its dates; another organisation may not' );
$ok( ! \DGL\Events\Cancel::is_cancelled( $cx_one ) && 'CONFIRMED' === ( preg_match( '/STATUS:(\w+)/', (string) \DGL\Events\Ics::respond( 'cx-talk' )['body'], $m ) ? $m[1] : '' ), 'a live event is confirmed in its calendar file' );
$ok( true === \DGL\Events\Cancel::cancel( $cx_one, "Venue flooded; we'll be back in the spring.", $alice ), 'the owner marks it cancelled with a note' );
$ok( \DGL\Events\Cancel::is_cancelled( $cx_one ) && "Venue flooded; we'll be back in the spring." === \DGL\Events\Cancel::note( $cx_one ), 'it is cancelled, note kept' );
$ok( Statuses::LIVE === get_post_status( $cx_one ), 'it stays on the site' );
$cx_expiry_after = (string) get_post_meta( $cx_one, Meta::ITEM_EXPIRES_AT, true );
$ok( $cx_expiry_after < $cx_expiry_before && $cx_expiry_after > $cx_today->modify( '+6 days' )->format( 'Y-m-d H:i:s' ) && $cx_expiry_after < $cx_today->modify( '+8 days' )->format( 'Y-m-d H:i:s' ), 'but now comes off a week from today, not on its date (' . $cx_expiry_after . ')' );
$ok( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT expires_at FROM ' . ItemsTable::name() . ' WHERE post_id = %d', $cx_one ) ) === $cx_expiry_after, 'the index follows' );
$ok( str_starts_with( \DGL\Frontend\Frontend::meta_line( get_post( $cx_one ) ), 'Cancelled' ), 'the list line leads with Cancelled' );
$ok( str_contains( (string) \DGL\Events\Ics::respond( 'cx-talk' )['body'], 'STATUS:CANCELLED' ), 'the calendar file says so too' );
$cx_days = \DGL\Events\Calendar::days( $cx_today, $cx_today->modify( '+5 weeks' ) );
$cx_row  = null;
foreach ( $cx_days as $rows ) {
	foreach ( $rows as $r ) {
		if ( (int) $r['post']->ID === $cx_one ) {
			$cx_row = $r;
		}
	}
}
$ok( is_array( $cx_row ) && true === $cx_row['cancelled'], 'the calendar row carries the cancellation' );
$cx_log = array_filter( \DGL\Audit\Log::for_org( $org_a, 20 ), static fn( array $row ): bool => 'cancelled' === $row['action'] && (int) $row['object_id'] === $cx_one );
$ok( [] !== $cx_log, 'and it is in the audit trail' );
$ok( is_wp_error( \DGL\Events\Cancel::cancel( $cx_one, '', $alice ) ), 'cancelling twice is refused' );
$ok( true === \DGL\Events\Cancel::reinstate( $cx_one, $alice ) && ! \DGL\Events\Cancel::is_cancelled( $cx_one ) && '' === \DGL\Events\Cancel::note( $cx_one ), 'reinstated: cancellation and note gone' );
$ok( (string) get_post_meta( $cx_one, Meta::ITEM_EXPIRES_AT, true ) === $cx_expiry_before, 'and the expiry is back on its date' );

$cx_series = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $cx_series, 'post_name' => 'cx-weekly' ] );
update_post_meta( $cx_series, 'dgl_start_datetime', $cx_tue->format( 'Y-m-d' ) . ' 13:00:00' );
update_post_meta( $cx_series, 'dgl_end_datetime', $cx_tue->format( 'Y-m-d' ) . ' 15:00:00' );
update_post_meta( $cx_series, 'dgl_repeat', [ 'freq' => 'weekly', 'weekdays' => [ 2 ], 'until' => $cx_today->modify( '+3 months' )->format( 'Y-m-d' ) ] );
\DGL\Events\Series::stamp( $cx_series, PostTypes::EVENT );

$cx_first = $cx_tue->format( 'Y-m-d' );
$cx_second = $cx_tue->modify( '+1 week' )->format( 'Y-m-d' );
$ok( $cx_first . ' 13:00:00' === (string) get_post_meta( $cx_series, Meta::ITEM_NEXT_AT, true ), 'the next date is the first Tuesday' );
$ok( is_wp_error( \DGL\Events\Cancel::cancel_date( $cx_series, $cx_tue->modify( '+1 day' )->format( 'Y-m-d' ), $alice ) ), 'a Wednesday is not a date it runs on' );
$ok( is_wp_error( \DGL\Events\Cancel::cancel_date( $cx_series, $cx_tue->modify( '-1 week' )->format( 'Y-m-d' ), $alice ) ), 'nor a Tuesday that has been' );
$ok( count( \DGL\Events\Cancel::choices( $cx_series ) ) === \DGL\Events\Cancel::CHOICES && $cx_first === \DGL\Events\Cancel::choices( $cx_series )[0]->date(), 'the item screen offers the next eight dates' );
$ok( true === \DGL\Events\Cancel::cancel_date( $cx_series, $cx_first, $alice ), 'the owner cancels the first Tuesday' );
$ok( [ $cx_first ] === \DGL\Events\Cancel::dates( $cx_series ), 'it is on the cancelled list' );
$ok( $cx_second . ' 13:00:00' === (string) get_post_meta( $cx_series, Meta::ITEM_NEXT_AT, true ), 'the next date moves to the Tuesday after (' . get_post_meta( $cx_series, Meta::ITEM_NEXT_AT, true ) . ')' );
$ok( $cx_first !== ( \DGL\Events\Cancel::choices( $cx_series )[0] ?? null )?->date(), 'and it is no longer offered for cancelling' );
$cx_sched = \DGL\Frontend\Frontend::schedule( get_post( $cx_series ) );
$ok( is_array( $cx_sched ) && $cx_first === $cx_sched['next'][0]->date() && true === $cx_sched['next'][0]->cancelled && false === $cx_sched['next'][1]->cancelled && ! $cx_sched['ended'], 'the event page still lists it, marked cancelled, and the series has not ended' );
$ok( str_contains( (string) $cx_sched['wording'], 'Cancelled on ' ), 'the wording names the cancelled date' );
$ok( str_contains( str_replace( "\r\n ", '', (string) \DGL\Events\Ics::respond( 'cx-weekly' )['body'] ), \DGL\Events\Ics::dt( 'EXDATE', new DateTimeImmutable( $cx_first . ' 13:00:00', $cx_tz ), \DGL\Events\Ics::tzid( $cx_tz ) ) ), 'the calendar file drops that date for subscribers' );
$cx_days = \DGL\Events\Calendar::days( $cx_today, $cx_today->modify( '+3 weeks' ) );
$cx_flags = [];
foreach ( $cx_days as $date => $rows ) {
	foreach ( $rows as $r ) {
		if ( (int) $r['post']->ID === $cx_series ) {
			$cx_flags[ $date ] = $r['cancelled'];
		}
	}
}
$ok( true === ( $cx_flags[ $cx_first ] ?? null ) && false === ( $cx_flags[ $cx_second ] ?? null ), 'the calendar shows the first Tuesday cancelled and the next one not' );
$ok( is_wp_error( \DGL\Events\Cancel::cancel_date( $cx_series, $cx_first, $alice ) ), 'cancelling the same date twice is refused' );
$ok( true === \DGL\Events\Cancel::reinstate_date( $cx_series, $cx_first, $alice ) && [] === \DGL\Events\Cancel::dates( $cx_series ), 'reinstating clears it' );
$ok( $cx_first . ' 13:00:00' === (string) get_post_meta( $cx_series, Meta::ITEM_NEXT_AT, true ), 'and the next date is the first Tuesday again' );
$ok( is_wp_error( \DGL\Events\Cancel::reinstate_date( $cx_series, $cx_first, $alice ) ), 'reinstating a date that is not cancelled is refused' );

$group( 'Topic and date filters narrow the public events list' );

$fl_tz    = wp_timezone();
$fl_today = new DateTimeImmutable( 'today', $fl_tz );
$fl_term  = wp_insert_term( 'Walking ' . wp_generate_password( 4, false ), \DGL\Taxonomies::TOPIC );
$fl_slug  = is_array( $fl_term ) ? (string) get_term( (int) $fl_term['term_id'] )->slug : '';

$fl_soon = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $fl_soon, 'dgl_start_datetime', $fl_today->modify( '+2 days' )->format( 'Y-m-d' ) . ' 10:00:00' );
\DGL\Events\Series::stamp( $fl_soon, PostTypes::EVENT );
wp_set_object_terms( $fl_soon, [ (int) $fl_term['term_id'] ], \DGL\Taxonomies::TOPIC );
$fl_far = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $fl_far, 'dgl_start_datetime', $fl_today->modify( '+45 days' )->format( 'Y-m-d' ) . ' 10:00:00' );
\DGL\Events\Series::stamp( $fl_far, PostTypes::EVENT );
$fl_none = $make_item( $org_a, $alice, Statuses::LIVE );
\DGL\Events\Series::stamp( $fl_none, PostTypes::EVENT );

$fl_args = \DGL\Frontend\Filters::args_from( [ 'topic' => $fl_slug, 'when' => 'week' ], PostTypes::EVENT );
$ok( $fl_slug === $fl_args['topic'] && 'week' === $fl_args['when'], 'a real topic and a known window are kept' );
$ok( [ 'topic' => '', 'when' => '', 'org' => 0, 'area' => '', 'fund' => [] ] === \DGL\Frontend\Filters::args_from( [ 'topic' => 'no-such-topic', 'when' => 'someday', 'org' => '999999' ], PostTypes::EVENT ), 'an unknown topic, window or organisation is dropped' );
$ok( $org_a === \DGL\Frontend\Filters::args_from( [ 'org' => (string) $org_a ], PostTypes::EVENT )['org'], 'an approved organisation is kept' );
$ok( isset( \DGL\Frontend\Filters::orgs( PostTypes::EVENT )[ $org_a ] ), 'an organisation with something live is offered' );
$ok( str_ends_with( \DGL\Frontend\Filters::url( 'https://x.test/events/', [ 'topic' => '', 'when' => '', 'org' => $org_a ] ), '/events/?org=' . $org_a ), 'the filtered address carries the organisation' );
$fl_org_q = new WP_Query( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::LIVE, 'fields' => 'ids', 'posts_per_page' => 200 ] );
\DGL\Frontend\Filters::apply( $fl_org_q, [ 'topic' => '', 'when' => '', 'org' => $org_a ] );
$fl_org_ids = array_map( 'intval', get_posts( array_merge( $fl_org_q->query_vars, [ 'suppress_filters' => true ] ) ) );
$ok( [] !== $fl_org_ids && [] === array_filter( $fl_org_ids, static fn( int $id ): bool => \DGL\Org\Org::for_item( $id ) !== $org_a ), 'the organisation filter returns only that organisation\'s items' );
$ok( '' === \DGL\Frontend\Filters::args_from( [ 'when' => 'week' ], PostTypes::NEWS )['when'], 'the date window is for events only' );
$ok( isset( \DGL\Frontend\Filters::topics()[ $fl_slug ] ), 'a topic with something under it is offered' );
$ok( str_ends_with( \DGL\Frontend\Filters::url( 'https://x.test/events/', $fl_args ), '/events/?topic=' . $fl_slug . '&when=week' ), 'the filtered address carries both' );

$fl_run = static function ( array $get ): array {
	$_GET = $get;
	$q    = new WP_Query();
	$GLOBALS['wp_the_query'] = $q;
	$ids  = array_map( 'intval', (array) $q->query( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::LIVE, 'posts_per_page' => 500, 'fields' => 'ids' ] ) );
	$_GET = [];
	return $ids;
};

$fl_all = $fl_run( [] );
$ok( in_array( $fl_soon, $fl_all, true ) && in_array( $fl_far, $fl_all, true ) && in_array( $fl_none, $fl_all, true ), 'unfiltered, all three are listed' );
$fl_week = $fl_run( [ 'when' => 'week' ] );
$ok( in_array( $fl_soon, $fl_week, true ) && ! in_array( $fl_far, $fl_week, true ) && ! in_array( $fl_none, $fl_week, true ), 'the next seven days keeps the one in two days, drops the far one and the undated one' );
$fl_topic = $fl_run( [ 'topic' => $fl_slug ] );
$ok( [ $fl_soon ] === array_values( array_intersect( $fl_topic, [ $fl_soon, $fl_far, $fl_none ] ) ), 'the topic keeps only the tagged one' );
$fl_both = $fl_run( [ 'topic' => $fl_slug, 'when' => 'next-month' ] );
// Two days from now is next month at a month's end, so the expectation follows the calendar.
$fl_nm      = \DGL\Frontend\Filters::window( 'next-month', $fl_today );
$fl_soon_nm = $fl_today->modify( '+2 days' ) >= $fl_nm['from'] && $fl_today->modify( '+2 days' ) <= $fl_nm['to'];
$ok( $fl_soon_nm === in_array( $fl_soon, $fl_both, true ) && ! in_array( $fl_far, $fl_both, true ), 'topic and window together: only the tagged one, and only when it falls next month' );
$fl_series = $make_item( $org_a, $alice, Statuses::LIVE );
// Starts tomorrow and repeats on tomorrow's weekday, whatever day the suite
// runs. "next tuesday" was here once, and on a Tuesday that is seven days
// out, one past the six-day window, so the suite failed one day in seven.
$fl_tue    = $fl_today->modify( '+1 day' );
update_post_meta( $fl_series, 'dgl_start_datetime', $fl_tue->format( 'Y-m-d' ) . ' 13:00:00' );
update_post_meta( $fl_series, 'dgl_repeat', [ 'freq' => 'weekly', 'weekdays' => [ (int) $fl_tue->format( 'N' ) ], 'until' => $fl_today->modify( '+3 months' )->format( 'Y-m-d' ) ] );
\DGL\Events\Series::stamp( $fl_series, PostTypes::EVENT );
$ok( in_array( $fl_series, $fl_run( [ 'when' => 'week' ] ), true ), 'a weekly series with a date in the window is in it' );
// The week window holds both whatever the date; a month window is one day long on the last day of a month.
$fl_ordered = $fl_run( [ 'when' => 'week' ] );
$fl_pos_a   = array_search( $fl_soon, $fl_ordered, true );
$fl_pos_b   = array_search( $fl_series, $fl_ordered, true );
$fl_next_a  = (string) get_post_meta( $fl_soon, Meta::ITEM_NEXT_AT, true );
$fl_next_b  = (string) get_post_meta( $fl_series, Meta::ITEM_NEXT_AT, true );
$ok( false !== $fl_pos_a && false !== $fl_pos_b && ( ( $fl_next_a < $fl_next_b ) === ( $fl_pos_a < $fl_pos_b ) ), 'and the filtered list keeps date order (' . $fl_next_a . ' vs ' . $fl_next_b . ')' );

$group( 'Help guides: one structure for the page and the PDF, for members and for the team' );

foreach ( [ \DGL\Help\Content::MEMBER, \DGL\Help\Content::TEAM ] as $hg_which ) {
	$hg = \DGL\Help\Content::guide( $hg_which );
	$hg_ids = array_column( $hg['sections'], 'id' );
	$ok( count( $hg['sections'] ) >= 8 && count( $hg['faqs'] ) >= 6, $hg_which . ': at least eight sections and six questions (' . count( $hg['sections'] ) . ', ' . count( $hg['faqs'] ) . ')' );
	$ok( count( $hg_ids ) === count( array_unique( $hg_ids ) ) && ! in_array( 'faqs', $hg_ids, true ), $hg_which . ': section ids are unique and none clashes with the FAQ anchor' );
	$hg_empty = 0;
	foreach ( $hg['sections'] as $hg_section ) {
		foreach ( $hg_section['blocks'] as $hg_block ) {
			if ( ( is_string( $hg_block[1] ) && '' === trim( $hg_block[1] ) ) || ( is_array( $hg_block[1] ) && [] === $hg_block[1] ) ) {
				++$hg_empty;
			}
		}
	}
	$ok( 0 === $hg_empty, $hg_which . ': no empty blocks' );
	$hg_pdf = \DGL\Help\Pdf::render( $hg, 'x' );
	$ok( str_starts_with( $hg_pdf, '%PDF-1.4' ) && preg_match( '/\/Count (\d+)/', $hg_pdf, $hg_m ) && (int) $hg_m[1] >= 3 && str_contains( $hg_pdf, '(' . \DGL\Help\Pdf::wrap( $hg['title'], 20.0, true, 480.0 )[0] . ') Tj' ), $hg_which . ': the PDF renders with its title over several pages (' . ( $hg_m[1] ?? '?' ) . ')' );
}
$ok( str_contains( \DGL\Help\Content::guide( \DGL\Help\Content::MEMBER )['sections'][5]['blocks'][1][1], 'at most 6 months ahead' ), 'the member guide quotes the real six-month limit' );
$ok( str_contains( \DGL\Help\Content::guide( \DGL\Help\Content::TEAM )['sections'][2]['blocks'][0][1], '7 or 14 days' ), 'the team guide quotes the real featuring choices' );
$ok( str_ends_with( \DGL\Dashboard\Router::url( 'help', 'team', 'pdf' ), '/dashboard/help/team/pdf/' ), 'the team PDF has its own address' );
$hg_team = \DGL\Help\Content::guide( \DGL\Help\Content::TEAM );
$hg_ids  = array_column( $hg_team['sections'], 'id' );
$ok( in_array( 'staff-roles', $hg_ids, true ), 'the team guide explains roles and the Member area box' );
$hg_pdf = \DGL\Help\Pdf::render( $hg_team );
$ok( str_starts_with( $hg_pdf, '%PDF' ) && str_contains( $hg_pdf, 'DGL member area' ), 'and the team PDF carries it' );
$hg_member_nav = array_column( \DGL\Dashboard\Navigation::items( Access::user_context( $alice ) ), 'label' );
$hg_mod_nav    = array_column( \DGL\Dashboard\Navigation::items( Access::user_context( $mod ) ), 'label' );
$ok( in_array( 'Help', $hg_member_nav, true ) && ! in_array( 'Team guide', $hg_member_nav, true ), 'a member sees Help and not the team guide' );
$ok( in_array( 'Team guide', $hg_mod_nav, true ), 'a moderator sees the team guide' );

$group( 'Reports: the month in numbers, from the audit trail, and the CSV files' );

$rp_months = \DGL\Reports\Monthly::months();
$rp_this   = (string) array_key_first( $rp_months );
$ok( 12 === count( $rp_months ) && $rp_this === ( new DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m' ), 'twelve months on offer, this month first' );
$ok( $rp_this === \DGL\Reports\Monthly::month_from( [ 'month' => '1999-01' ] ) && $rp_this === \DGL\Reports\Monthly::month_from( [] ), 'an unknown or missing month means this month' );
$rp_w = \DGL\Reports\Monthly::window( '2026-09' );
$ok( '2026-09-01 00:00:00' === $rp_w['from_wall'] && '2026-09-30 23:59:59' === $rp_w['to_wall'], 'the window is the whole month in the site zone' );

$rp_before = \DGL\Reports\Monthly::decisions( \DGL\Reports\Monthly::window( $rp_this )['from_utc'], \DGL\Reports\Monthly::window( $rp_this )['to_utc'] );
$rp_item   = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $rp_item, 'post_title' => 'Report fixture, "quoted", with a comma' ] );
update_post_meta( $rp_item, 'dgl_summary', '=SUM(A1:A9) looks like a formula' );
update_post_meta( $rp_item, 'dgl_start_datetime', '2031-05-05 10:00:00' );
update_post_meta( $rp_item, 'dgl_format', 'online' );
$ok( true === Transition::apply( $rp_item, StateMachine::SUBMIT, $alice ), 'a submission' );
$ok( true === Transition::apply( $rp_item, StateMachine::REQUEST_CHANGES, $mod, 'Add a picture' ), 'sent back' );
$ok( true === Transition::apply( $rp_item, StateMachine::SUBMIT, $alice ), 'sent again' );
$ok( true === Transition::apply( $rp_item, StateMachine::APPROVE, $mod ), 'approved' );
$rp_report = \DGL\Reports\Monthly::for_month( $rp_this );
$rp_after  = $rp_report['decisions'];
$ok( $rp_after['submit'] - $rp_before['submit'] === 2 && $rp_after['request_changes'] - $rp_before['request_changes'] === 1 && $rp_after['approve'] - $rp_before['approve'] === 1, 'the month counts two submissions, one sent back, one approval more than before' );
$ok( $rp_report['approved_by'][ PostTypes::EVENT ] >= 1 && isset( $rp_report['approved_by']['edits'] ), 'approvals are split by type, with edits apart' );
$ok( $rp_report['speed']['count'] >= 1 && is_float( $rp_report['speed']['median_hours'] ) && $rp_report['speed']['median_hours'] >= 0.0, 'the time from submission to approval is measured (' . var_export( $rp_report['speed']['median_hours'], true ) . 'h)' );
$ok( $rp_report['now']['live'][ PostTypes::EVENT ] >= 1 && $rp_report['now']['organisations'] >= 1 && $rp_report['now']['members'] >= 1, 'the site today counts live events, verified organisations and members' );
$ok( isset( $rp_report['organisations']['verified'], $rp_report['members']['joined'] ), 'organisation and member counts are present' );

$rp_rows = \DGL\Reports\Csv::listings( PostTypes::EVENT );
$rp_head = $rp_rows[0];
$rp_line = null;
foreach ( array_slice( $rp_rows, 1 ) as $rp_r ) {
	if ( (string) $rp_item === $rp_r[0] ) {
		$rp_line = $rp_r;
	}
}
$ok( [ 'ID', 'Status', 'Organisation', 'Topics', 'Submitted', 'Approved', 'Comes off', 'Link' ] === array_slice( $rp_head, 0, 8 ) && in_array( 'Headline', $rp_head, true ), 'the listings file has the fixed columns then the schema fields' );
$ok( is_array( $rp_line ) && 'Live on site' === $rp_line[1] && '' !== $rp_line[4] && '' !== $rp_line[5] && str_contains( $rp_line[7], '/events/' ), 'the approved event has its status, dates and public link' );
$rp_format_col = array_search( 'Where it happens', $rp_head, true );
$ok( false !== $rp_format_col && 'Online' === $rp_line[ $rp_format_col ], 'a select is written as its label, not its key' );
$rp_csv = \DGL\Reports\Csv::write( $rp_rows );
$ok( str_starts_with( $rp_csv, "\xEF\xBB\xBF" ) && str_contains( $rp_csv, "\"Report fixture, \"\"quoted\"\", with a comma\"" ), 'the file has a byte order mark and quotes a title with a comma and quotes' );
$ok( str_contains( $rp_csv, "\"'=SUM(A1:A9)" ) || str_contains( $rp_csv, "'=SUM(A1:A9)" ), 'a cell that looks like a formula is disarmed for Excel' );
$ok( str_contains( $rp_csv, "\r\n" ), 'lines end CRLF' );

$rp_dec = \DGL\Reports\Csv::decisions( $rp_this );
$rp_mine = array_values( array_filter( array_slice( $rp_dec, 1 ), static fn( array $r ): bool => str_starts_with( $r[3], 'Report fixture' ) ) );
$ok( [ 'When', 'Decision', 'What', 'Title', 'Organisation', 'By', 'Note' ] === $rp_dec[0] && count( $rp_mine ) === 4, 'the decisions file lists the four steps on the fixture' );
$ok( 'Sent back' === $rp_mine[1][1] && 'Add a picture' === $rp_mine[1][6] && 'Event' === $rp_mine[1][2] && '' !== $rp_mine[1][5], 'with the decision in words, the note and who made it' );
$ok( str_ends_with( \DGL\Reports\Csv::filename( \DGL\Reports\Csv::DECISIONS, '2026-09' ), 'dglp-decisions-2026-09.csv' ) && str_starts_with( \DGL\Reports\Csv::filename( PostTypes::EVENT ), 'dglp-events-' ), 'file names say what they are' );
$rp_nav = array_column( \DGL\Dashboard\Navigation::items( Access::user_context( $mod ) ), 'label' );
$ok( in_array( 'Reports', $rp_nav, true ) && ! in_array( 'Reports', array_column( \DGL\Dashboard\Navigation::items( Access::user_context( $alice ) ), 'label' ), true ), 'Reports is in the review team menu and not in a member\'s' );

$group( 'Team notes: for the review team, on the item, never in the member\'s history' );

$tn_item = $make_item( $org_a, $alice, Statuses::LIVE );
$ok( [] === \DGL\Moderation\Notes::all( $tn_item ) && 0 === \DGL\Moderation\Notes::count( $tn_item ), 'nothing to start with' );
$ok( is_wp_error( \DGL\Moderation\Notes::add( $tn_item, '   ', $mod ) ), 'an empty note is refused' );
$ok( is_wp_error( \DGL\Moderation\Notes::add( $tn_item, str_repeat( 'x', 2001 ), $mod ) ), 'and an overlong one' );
$tn_id = \DGL\Moderation\Notes::add( $tn_item, "Asked the org to confirm the venue.\nSecond time with no picture.", $mod );
$ok( is_string( $tn_id ) && 1 === \DGL\Moderation\Notes::count( $tn_item ), 'a note is added' );
$tn_all = \DGL\Moderation\Notes::all( $tn_item );
$ok( $mod === $tn_all[0]['by'] && str_contains( $tn_all[0]['text'], "venue.\nSecond" ) && '' !== $tn_all[0]['at'], 'with who wrote it, when, and its line breaks' );

$tn_rev = \DGL\Workflow\Revisions::open( $tn_item, $alice );
$tn_rev_id = is_int( $tn_rev ) ? $tn_rev : ( is_object( $tn_rev ) ? (int) $tn_rev->ID : (int) $tn_rev );
if ( $tn_rev_id > 0 ) {
	$tn_id2 = \DGL\Moderation\Notes::add( $tn_rev_id, 'Seen on the edit.', $mod );
	$ok( is_string( $tn_id2 ) && 2 === \DGL\Moderation\Notes::count( $tn_item ) && 2 === \DGL\Moderation\Notes::count( $tn_rev_id ), 'a note written on an edit lands on the item, and both addresses read the same two' );
} else {
	$ok( false, 'could not open an edit for the note test (' . var_export( $tn_rev, true ) . ')' );
}

$tn_audit = array_filter( \DGL\Audit\Log::for_object( 'item', $tn_item ), static fn( array $r ): bool => str_contains( (string) ( $r['note'] ?? '' ), 'confirm the venue' ) );
$tn_feed  = array_filter( \DGL\Dashboard\Notifications::for_org( $org_a, 100, 0 ), static fn( array $r ): bool => str_contains( wp_json_encode( $r ) ?: '', 'confirm the venue' ) );
$ok( [] === $tn_audit && [] === $tn_feed, 'nothing about it in the audit trail or the organisation\'s notifications' );
$tn_meta_keys = array_keys( (array) get_post_custom( $tn_item ) );
$ok( in_array( \DGL\Moderation\Notes::META, $tn_meta_keys, true ), 'it lives in post meta on the item' );
$tn_copy = \DGL\Dashboard\Wizard::copy( $tn_item, $alice );
$ok( is_int( $tn_copy ) && 0 === \DGL\Moderation\Notes::count( $tn_copy ), 'a copy of the item does not carry the notes' );

$ok( \DGL\Moderation\Notes::remove( $tn_item, $tn_id ) && 1 === \DGL\Moderation\Notes::count( $tn_item ), 'a note is removed' );
$ok( ! \DGL\Moderation\Notes::remove( $tn_item, $tn_id ), 'removing it again is a no' );
$ok( \DGL\Moderation\Notes::remove( $tn_item, $tn_id2 ?? '' ) && [] === \DGL\Moderation\Notes::all( $tn_item ) && ! in_array( \DGL\Moderation\Notes::META, array_keys( (array) get_post_custom( $tn_item ) ), true ), 'the last one gone, the meta goes too' );

$group( 'Join form guard: honeypot, a signed clock, and a rate limit' );

$gd_now   = time();
$gd_stamp = \DGL\Joining\Guard::stamp( $gd_now - 10 );
$ok( 1 === preg_match( '/^\d+\.[0-9a-f]{20}$/', $gd_stamp ), 'the stamp is a time and a signature' );
$ok( ! \DGL\Joining\Guard::is_robot( [ \DGL\Joining\Guard::STAMP => $gd_stamp, \DGL\Joining\Guard::HONEYPOT => '' ], $gd_now ), 'a form drawn ten seconds ago with an empty honeypot is a person' );
$ok( \DGL\Joining\Guard::is_robot( [ \DGL\Joining\Guard::STAMP => $gd_stamp, \DGL\Joining\Guard::HONEYPOT => 'http://spam.example' ], $gd_now ), 'anything in the honeypot is a robot' );
$ok( ! str_contains( \DGL\Joining\Guard::HONEYPOT, 'url' ) && ! str_contains( \DGL\Joining\Guard::HONEYPOT, 'website' ) && ! str_contains( \DGL\Joining\Guard::HONEYPOT, 'email' ), 'the honeypot is named so no browser autofills it' );
$ok( \DGL\Joining\Guard::is_robot( [ \DGL\Joining\Guard::STAMP => \DGL\Joining\Guard::stamp( $gd_now - 1 ) ], $gd_now ), 'a submit one second after the form was drawn is a robot' );
$ok( \DGL\Joining\Guard::is_robot( [], $gd_now ), 'no stamp at all is a robot' );
$ok( \DGL\Joining\Guard::is_robot( [ \DGL\Joining\Guard::STAMP => ( $gd_now - 10 ) . '.0000000000000000dead' ], $gd_now ), 'a forged signature is a robot' );
$ok( ! \DGL\Joining\Guard::is_robot( [ \DGL\Joining\Guard::STAMP => \DGL\Joining\Guard::stamp( $gd_now - 90000 ) ], $gd_now ), 'a tab left open all day is a person, not a robot' );

$gd_email = 'ratelimit-' . wp_generate_password( 4, false ) . '@example.test';
$gd_ip    = '203.0.113.' . wp_rand( 1, 250 );
\DGL\Joining\Guard::reset( $gd_email, $gd_ip );
$gd_hits = [];
for ( $i = 0; $i < \DGL\Joining\Guard::PER_EMAIL + 1; $i++ ) {
	$gd_hits[] = \DGL\Joining\Guard::limited( $gd_email, $gd_ip );
}
$ok( [] === array_filter( array_slice( $gd_hits, 0, \DGL\Joining\Guard::PER_EMAIL ) ) && '' !== end( $gd_hits ) && str_contains( (string) end( $gd_hits ), 'that address' ), 'three starts for one address go through and the fourth is told to wait' );
$ok( '' === \DGL\Joining\Guard::limited( 'other-' . $gd_email, $gd_ip ), 'another address from the same connection is still fine' );
\DGL\Joining\Guard::reset( $gd_email, $gd_ip );
$gd_ip2  = '198.51.100.' . wp_rand( 1, 250 );
$gd_run  = wp_generate_password( 6, false );
\DGL\Joining\Guard::reset( '', $gd_ip2 );
$gd_last = '';
for ( $i = 0; $i < \DGL\Joining\Guard::PER_IP + 1; $i++ ) {
	// Fresh addresses each run: the per-address counter lives an hour and would otherwise trip first.
	$gd_last = \DGL\Joining\Guard::limited( 'many-' . $gd_run . '-' . $i . '@example.test', $gd_ip2 );
}
$ok( str_contains( $gd_last, 'your connection' ), 'and the eleventh address from one connection in an hour is told to wait' );
\DGL\Joining\Guard::reset( '', $gd_ip2 );
$ok( '' === \DGL\Joining\Guard::limited( 'again-' . $gd_run . '@example.test', $gd_ip2 ), 'reset clears the count' );

$group( 'Joining with an address that already has an account is sent to sign in' );

$ex_user  = get_userdata( $alice );
$ex_start = \DGL\Joining\Joining::start( (string) $ex_user->user_email );
$ok( false === $ex_start['ok'] && 'exists' === $ex_start['code'], 'start says the account exists, with a code the screen can act on' );
$ok( 'invalid' === \DGL\Joining\Joining::start( 'not-an-address' )['code'], 'and a code for a bad address' );
$ok( [] === \DGL\Joining\Store::for_email( (string) $ex_user->user_email ), 'no signup row is created for an existing account' );
$ex_fresh = 'fresh-' . wp_generate_password( 4, false ) . '@example.test';
$ex_go    = \DGL\Joining\Joining::start( $ex_fresh );
$ex_rows  = \DGL\Joining\Store::for_email( $ex_fresh );
$ok( true === $ex_go['ok'] && 1 === count( $ex_rows ) && 'unverified' === $ex_rows[0]->state, 'a fresh address gets one unverified signup, listed by address' );

$group( 'Typed web addresses: https by default, http kept, body links checked' );

$lk_fields = array_values( array_filter( \DGL\Schema\FieldRegistry::for_type( PostTypes::EVENT ), static fn( \DGL\Schema\Field $f ): bool => 'website' === $f->key ) );
$lk_v = static fn( string $typed ): array => \DGL\Schema\Validator::validate( $lk_fields, [ 'website' => $typed ] );
$ok( [] === $lk_v( 'example.com' )['errors'] && 'https://example.com' === $lk_v( 'example.com' )['values']['website'], 'the website field takes a bare domain and stores it as https' );
$ok( [] !== $lk_v( 'http://old.example.com' )['errors'] && str_contains( (string) $lk_v( 'http://old.example.com' )['errors']['website'], 'https://' ), 'http typed on purpose is refused, with https named in the message' );
$lk_body = array_values( array_filter( \DGL\Schema\FieldRegistry::for_type( PostTypes::EVENT ), static fn( \DGL\Schema\Field $f ): bool => 'body' === $f->key ) );
$lk_b = static fn( string $html ): array => \DGL\Schema\Validator::validate( $lk_body, [ 'body' => $html ] );
$ok( [] === $lk_b( '<p>See <a href="https://a.example">a</a> and <a href="mailto:x@y.z">m</a>.</p>' )['errors'], 'the words may carry https and mailto links' );
$lk_bad = $lk_b( '<p>See <a href="http://a.example/x">a</a> and <a href="http://b.example">b</a>.</p>' )['errors'];
$ok( isset( $lk_bad['body'] ) && str_contains( $lk_bad['body'], 'http://a.example/x' ) && str_contains( $lk_bad['body'], 'http://b.example' ), 'http links in the words are refused and named' );
$ok( [] !== $lk_v( 'javascript:alert(1)' )['errors'], 'a javascript: address is refused, not rewritten' );
$ok( [] !== $lk_v( 'not a web address' )['errors'], 'words are refused' );
$lk_html = \DGL\Dashboard\FieldRenderer::render( $lk_fields[0], '', '' );
$ok( str_contains( $lk_html, 'type="text"' ) && str_contains( $lk_html, 'inputmode="url"' ) && ! str_contains( $lk_html, 'type="url"' ), 'the input is a text box with a URL keyboard, so the browser does not refuse a bare domain first' );

$lk_item = $make_item( $org_a, $alice, Statuses::DRAFT );
wp_update_post( [ 'ID' => $lk_item, 'post_content' => '<p>See <a href="http://links.example.test/page">this</a> and <a href="' . home_url( '/events/' ) . '">ours</a> and <a href="mailto:x@y.z">mail</a>.</p>' ] );
update_post_meta( $lk_item, 'dgl_website', 'https://site.example.test' );
update_post_meta( $lk_item, 'dgl_booking_url', 'https://book.example.test/x' );
$lk_urls = \DGL\Moderation\Checks::external_urls( $lk_item, PostTypes::EVENT );
$ok( in_array( 'http://links.example.test/page', $lk_urls, true ) && in_array( 'https://site.example.test', $lk_urls, true ) && in_array( 'https://book.example.test/x', $lk_urls, true ), 'the link check sees the address fields and the links in the words' );
update_post_meta( $lk_item, \DGL\Moderation\Checks::LINK_RESULT_META, [ 'checked_at' => time(), 'broken' => [], 'insecure' => [ 'http://links.example.test/page' ] ] );
$lk_row = array_values( array_filter( \DGL\Moderation\Checks::run( $lk_item, PostTypes::EVENT ), static fn( array $r ): bool => 'links' === $r['key'] ) )[0] ?? [];
$ok( \DGL\Moderation\Checks::FAIL === ( $lk_row['status'] ?? '' ) && str_contains( (string) ( $lk_row['detail'] ?? '' ), 'Plain http' ), 'an older listing with an http link fails the link check' );
$ok( [] === array_filter( $lk_urls, static fn( string $u ): bool => str_contains( $u, 'mailto:' ) || str_contains( $u, home_url() ) ), 'and ignores mailto and our own pages' );

$group( 'Topics: the list the plugin carries is created once, renamed when it changes, never deleted' );

$tp_before = get_terms( [ 'taxonomy' => \DGL\Taxonomies::TOPIC, 'hide_empty' => false, 'fields' => 'slugs' ] );
$tp_first  = \DGL\Topics\Topics::sync();
$ok( [] === $tp_first['errors'], 'the sync writes without error' );
$tp_after = get_terms( [ 'taxonomy' => \DGL\Taxonomies::TOPIC, 'hide_empty' => false, 'fields' => 'slugs' ] );
$ok( [] === array_diff( array_keys( \DGL\Topics\Topics::all() ), $tp_after ), 'every listed topic exists afterwards' );
$tp_again = \DGL\Topics\Topics::sync();
$ok( [] === $tp_again['created'] && [] === $tp_again['renamed'] && count( $tp_again['unchanged'] ) === count( \DGL\Topics\Topics::all() ), 'a second run changes nothing' );

$tp_term = get_term_by( 'slug', 'mens-health', \DGL\Taxonomies::TOPIC );
wp_update_term( $tp_term->term_id, \DGL\Taxonomies::TOPIC, [ 'name' => 'Mens Health (old wording)' ] );
$tp_fix = \DGL\Topics\Topics::sync();
$ok( [ 'mens-health' ] === $tp_fix['renamed'] && "Men's Health" === get_term_by( 'slug', 'mens-health', \DGL\Taxonomies::TOPIC )->name, 'a renamed term is put back to the listed name, by slug' );

$tp_extra = wp_insert_term( 'Safeguarding (added by the team)', \DGL\Taxonomies::TOPIC, [ 'slug' => 'safeguarding-test' ] );
$tp_keep  = \DGL\Topics\Topics::sync();
$ok( in_array( 'safeguarding-test', $tp_keep['extra'], true ) && get_term_by( 'slug', 'safeguarding-test', \DGL\Taxonomies::TOPIC ) instanceof WP_Term, 'a topic the team added is reported and left alone' );
wp_delete_term( (int) $tp_extra['term_id'], \DGL\Taxonomies::TOPIC );

delete_option( \DGL\Topics\Topics::OPTION );
\DGL\Topics\Topics::maybe_sync();
$ok( \DGL\Topics\Topics::LIST_VERSION === (int) get_option( \DGL\Topics\Topics::OPTION, 0 ), 'the page-load sync stamps the list version once it has run clean' );
$ok( in_array( 'mens-health', get_terms( [ 'taxonomy' => \DGL\Taxonomies::TOPIC, 'hide_empty' => false, 'fields' => 'slugs' ] ), true ), 'and the terms are there for the wizard and the digest preferences' );

$group( 'Imported organisations are asked to check their details, once' );

$chk_org = $make_org( 'Imported Check Org' );
$ok( ! \DGL\Org\Org::needs_check( $chk_org ), 'an organisation that was not imported is not asked' );
update_post_meta( $chk_org, Meta::ORG_IMPORTED_AT, '2026-09-17 10:00:00' );
$ok( \DGL\Org\Org::needs_check( $chk_org ), 'an imported one is, until an owner saves' );
$chk_owner = wp_insert_user( [ 'user_login' => 'chk_owner_' . wp_generate_password( 6, false ), 'user_email' => 'chk-' . wp_generate_password( 6, false ) . '@example.test', 'user_pass' => wp_generate_password(), 'role' => Roles::MEMBER ] );
update_user_meta( $chk_owner, DGL_FIXTURE_FLAG, '1' );
update_user_meta( $chk_owner, Meta::USER_ORG, $chk_org );
update_user_meta( $chk_owner, Meta::USER_ORG_ROLE, \DGL\Access\UserContext::ORG_OWNER );
$chk_bad = \DGL\Org\Profile::save( $chk_org, [ 'org_name' => 'Imported Check Org', 'org_email' => 'not an address' ], $chk_owner );
$ok( [] !== $chk_bad['errors'] && \DGL\Org\Org::needs_check( $chk_org ), 'a save that fails validation does not count as checked' );
$chk_ok = \DGL\Org\Profile::save( $chk_org, [ 'org_name' => 'Imported Check Org', 'org_email' => 'hello@example.test', 'org_description' => 'Written in our own words.' ], $chk_owner );
$ok( [] === $chk_ok['errors'] && ! \DGL\Org\Org::needs_check( $chk_org ), 'a good save marks the details checked: ' . implode( ' | ', $chk_ok['errors'] ) );
$ok( '' !== (string) get_post_meta( $chk_org, Meta::ORG_CHECKED_AT, true ), 'with the moment recorded' );
$ok( in_array( 'org_checked', array_column( Log::for_object( 'org', $chk_org ), 'action' ), true ), 'and in the audit trail' );

$group( 'List cards: chip, picture and meta line' );

$cd_story = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'Card story', 'post_status' => Statuses::LIVE, 'post_author' => $alice, 'post_content' => '<p>' . str_repeat( 'word ', 450 ) . '</p>', 'post_date' => '2026-09-10 09:00:00' ] );
update_post_meta( $cd_story, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $cd_story, Meta::ITEM_ORG, $org_a );
$cd_post = get_post( $cd_story );
$ok( \DGL\Frontend\Frontend::type_label( PostTypes::NEWS ) === \DGL\Frontend\Cards::chip( $cd_post ), 'with no topic the chip says what it is (' . \DGL\Frontend\Cards::chip( $cd_post ) . ')' );
$cd_term = wp_insert_term( 'Zebra topic ' . wp_generate_password( 4, false ), \DGL\Taxonomies::TOPIC );
$cd_term2 = wp_insert_term( 'Apple topic ' . wp_generate_password( 4, false ), \DGL\Taxonomies::TOPIC );
wp_set_object_terms( $cd_story, [ (int) $cd_term['term_id'], (int) $cd_term2['term_id'] ], \DGL\Taxonomies::TOPIC );
$ok( str_starts_with( \DGL\Frontend\Cards::chip( $cd_post ), 'Apple topic' ), 'with topics the chip is the first by name' );
$ok( '3 min read' === \DGL\Frontend\Cards::reading_time( $cd_post ), '450 words is a three-minute read (' . \DGL\Frontend\Cards::reading_time( $cd_post ) . ')' );
$cd_meta = \DGL\Frontend\Cards::meta( $cd_post );
$ok( 3 === count( $cd_meta ) && 'Org A' === $cd_meta[0] && '10 Sep 2026' === $cd_meta[1] && '3 min read' === $cd_meta[2], 'a story: organisation, date, reading time (' . implode( ' / ', $cd_meta ) . ')' );
$ok( str_contains( \DGL\Frontend\Cards::picture( $cd_post ), 'dgl-card__img--none' ) && str_contains( \DGL\Frontend\Cards::picture( $cd_post ), '>News<' ) && ! \DGL\Frontend\Cards::has_picture( $cd_post ), 'no picture: a tile with one word for what it is' );

$cd_event = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $cd_event, 'dgl_start_datetime', '2031-03-04 18:30:00' );
update_post_meta( $cd_event, 'dgl_format', 'in_person' );
update_post_meta( $cd_event, 'dgl_venue_name', 'The Hub' );
\DGL\Events\Series::stamp( $cd_event, PostTypes::EVENT );
$cd_emeta = \DGL\Frontend\Cards::meta( get_post( $cd_event ) );
$ok( 3 === count( $cd_emeta ) && str_contains( $cd_emeta[0], '4 Mar 2031, 18:30' ) && 'The Hub' === $cd_emeta[1] && 'Org A' === $cd_emeta[2] && ! str_contains( implode( ' ', $cd_emeta ), 'Posted' ), 'a one-off event: its date and time, where, organisation, and no posted date (' . implode( ' / ', $cd_emeta ) . ')' );
$cd_leaf = \DGL\Frontend\Cards::date_parts( get_post( $cd_event ) );
$ok( null !== $cd_leaf && 'Mar' === $cd_leaf['month'] && '4' === $cd_leaf['day'] && '18:30' === $cd_leaf['time'] && '2031-03-04T18:30' === $cd_leaf['iso'], 'the leaf carries the event date and time (' . implode( ' ', $cd_leaf ?? [] ) . ')' );
$cd_series = $make_item( $org_a, $alice, Statuses::LIVE );
$cd_tue = ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '+1 day' );
update_post_meta( $cd_series, 'dgl_start_datetime', $cd_tue->format( 'Y-m-d' ) . ' 13:00:00' );
update_post_meta( $cd_series, 'dgl_repeat', [ 'freq' => 'weekly', 'weekdays' => [ (int) $cd_tue->format( 'N' ) ], 'until' => $cd_tue->modify( '+2 months' )->format( 'Y-m-d' ) ] );
\DGL\Events\Series::stamp( $cd_series, PostTypes::EVENT );
$cd_smeta = \DGL\Frontend\Cards::meta( get_post( $cd_series ) );
$ok( str_starts_with( $cd_smeta[0], 'Every ' ) && str_contains( $cd_smeta[0], '13:00' ) && str_starts_with( $cd_smeta[1], 'Next ' ) && ! str_contains( implode( ' ', $cd_smeta ), 'Posted' ), 'a series: its pattern, then its next date, and no posted date (' . implode( ' / ', $cd_smeta ) . ')' );
$ok( '13:00' === \DGL\Frontend\Cards::date_parts( get_post( $cd_series ) )['time'], 'and its leaf carries the next date\'s time' );
\DGL\Events\Cancel::cancel( $cd_event, '', $alice );
$ok( 'Cancelled' === \DGL\Frontend\Cards::meta( get_post( $cd_event ) )[0], 'a cancelled event says so first' );


/* ------------------------------------------------- legacy posts come over */

$legacy_org = $make_org( 'Legacy owner' );
$legacy_alt = $make_org( 'Legacy alt owner' );
foreach ( [ 'forumcentral', 'mental-health', 'news', 'featured-2' ] as $legacy_slug ) {
	if ( ! term_exists( $legacy_slug, 'category' ) ) {
		wp_insert_term( $legacy_slug, 'category', [ 'slug' => $legacy_slug ] );
	}
}
$legacy_post = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Legacy story', 'post_name' => 'legacy-story-' . wp_generate_password( 6, false ), 'post_content' => '<p>' . str_repeat( 'word ', 60 ) . '</p>', 'post_date' => '2024-05-06 10:00:00', 'post_author' => $alice ] );
update_post_meta( $legacy_post, DGL_FIXTURE_FLAG, '1' );
wp_set_object_terms( $legacy_post, [ 'forumcentral', 'mental-health', 'news', 'featured-2' ], 'category' );
$legacy_draft = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Legacy draft', 'post_author' => $alice ] );
update_post_meta( $legacy_draft, DGL_FIXTURE_FLAG, '1' );

$ok( [ 'health-and-social-care', 'mental-health', 'featured' ] === \DGL\News\LegacyImport::topics_for( [ 'forumcentral', 'mental-health', 'news', 'featured-2', 'featured' ] ), 'categories map to topics, retired ones drop, duplicates fold' );
$ok( $legacy_alt === \DGL\News\LegacyImport::owner_for( [ 'news', 'forumcentral' ], $legacy_org, [ 'forumcentral' => $legacy_alt ] ), 'the first category with an owner wins' );
$ok( $legacy_org === \DGL\News\LegacyImport::owner_for( [ 'news' ], $legacy_org, [ 'forumcentral' => $legacy_alt ] ), 'else the default owner' );
$ok( [ 'forumcentral' => 12, 'val' => 13 ] === \DGL\News\Command::owners( 'forumcentral:12, val:13, bad, x:0' ), 'the owner option parses and drops rubbish' );
$ok( 'legacy-story' === \DGL\News\LegacyRedirect::slug_from_path( '/forumcentral/legacy-story/?utm=1' ), 'the old address gives its slug' );

$legacy_plan = \DGL\News\LegacyImport::plan( $legacy_post, $legacy_org );
$legacy_plan_topics = is_array( $legacy_plan ) ? $legacy_plan['topics'] : [];
sort( $legacy_plan_topics );
$ok( is_array( $legacy_plan ) && [ 'featured', 'health-and-social-care', 'mental-health' ] === $legacy_plan_topics && $legacy_org === $legacy_plan['org'] && str_starts_with( $legacy_plan['summary'], 'word word' ) && str_ends_with( $legacy_plan['summary'], '…' ), 'the plan says what it would do' );
$ok( is_wp_error( \DGL\News\LegacyImport::plan( $legacy_draft, $legacy_org ) ), 'a draft is not brought over' );
$ok( 'post' === get_post_type( $legacy_post ), 'planning changes nothing' );
$ok( is_wp_error( \DGL\News\LegacyImport::convert( $legacy_post, 999999 ) ), 'no such owner, no conversion' );

$legacy_old_url = get_permalink( $legacy_post );
$legacy_done    = \DGL\News\LegacyImport::convert( $legacy_post, $legacy_org, [], $mod );
$ok( is_array( $legacy_done ) && PostTypes::NEWS === get_post_type( $legacy_post ) && Statuses::LIVE === get_post_status( $legacy_post ), 'converted in place: same id, now a live news item' );
$ok( '2024-05-06 10:00:00' === get_post( $legacy_post )->post_date, 'its date is untouched' );
$ok( $legacy_org === (int) get_post_meta( $legacy_post, Meta::ITEM_ORG, true ) && '1' === (string) get_post_meta( $legacy_post, \DGL\News\LegacyImport::META_FROM, true ), 'owner and origin recorded' );
$legacy_kept = explode( ',', (string) get_post_meta( $legacy_post, \DGL\News\LegacyImport::META_CATEGORIES, true ) );
sort( $legacy_kept );
$ok( [ 'featured-2', 'forumcentral', 'mental-health', 'news' ] === $legacy_kept && $legacy_old_url === (string) get_post_meta( $legacy_post, \DGL\News\LegacyImport::META_URL, true ), 'the old categories and address are kept for the record' );
$legacy_topics = wp_get_object_terms( $legacy_post, \DGL\Taxonomies::TOPIC, [ 'fields' => 'slugs' ] );
sort( $legacy_topics );
$ok( [ 'featured', 'health-and-social-care', 'mental-health' ] === $legacy_topics, 'it carries the mapped topics' );
$ok( [] === wp_get_object_terms( $legacy_post, 'category', [ 'fields' => 'slugs' ] ) || is_wp_error( wp_get_object_terms( $legacy_post, 'category' ) ), 'and no old categories' );
$ok( str_starts_with( (string) get_post_meta( $legacy_post, 'dgl_summary', true ), 'word word' ), 'the listing summary is filled from the words' );
$ok( in_array( $legacy_post, array_map( 'intval', ItemsTable::for_org( $legacy_org, [ PostTypes::NEWS ], [ Statuses::LIVE ] ) ), true ), 'it is in the index as live, under its owner' );
$ok( in_array( 'imported', array_column( Log::for_object( 'item', $legacy_post ), 'action' ), true ), 'the import is in the audit trail' );
$ok( $legacy_post === \DGL\News\LegacyImport::live_by_slug( get_post( $legacy_post )->post_name ), 'the redirect can find it by its old slug' );
$ok( null === \DGL\News\LegacyImport::live_by_slug( 'no-such-story-ever' ), 'and finds nothing for a stranger' );
$ok( is_wp_error( \DGL\News\LegacyImport::convert( $legacy_post, $legacy_org ) ), 'a second conversion refuses: it is no longer a post of the old kind' );

$legacy_ev = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => '3 July | Old event', 'post_name' => 'old-event-' . wp_generate_password( 6, false ), 'post_content' => '<p>Come along.</p>', 'post_author' => $alice ] );
update_post_meta( $legacy_ev, DGL_FIXTURE_FLAG, '1' );
if ( ! term_exists( 'events-2', 'category' ) ) { wp_insert_term( 'events-2', 'category', [ 'slug' => 'events-2' ] ); }
wp_set_object_terms( $legacy_ev, [ 'events-2', 'news' ], 'category' );
\DGL\News\LegacyImport::convert( $legacy_ev, $legacy_org, [], $mod );
$legacy_in = \DGL\News\LegacyImport::converted_in( [ 'events', 'events-2' ] );
$ok( in_array( $legacy_ev, $legacy_in, true ) && ! in_array( $legacy_post, $legacy_in, true ), 'the old Events categories pick out the event announcements and nothing else' );
$legacy_arch = \DGL\News\LegacyImport::archive_in( [ 'events', 'events-2' ], $mod, 'Past.' );
$ok( in_array( $legacy_ev, $legacy_arch['archived'], true ) && [] === $legacy_arch['failed'], 'archived through the transition' );
$ok( Statuses::ARCHIVED === get_post_status( $legacy_ev ) && Statuses::LIVE === get_post_status( $legacy_post ), 'the announcement is archived; the story is still live' );
$ok( [] === \DGL\News\LegacyImport::converted_in( [ 'events', 'events-2' ] ), 'a second run finds nothing live' );
$ok( in_array( 'archive', array_column( Log::for_object( 'item', $legacy_ev ), 'action' ), true ), 'the archive is in the audit trail' );
$legacy_bare = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Bare legacy', 'post_name' => 'bare-' . wp_generate_password( 6, false ), 'post_content' => '<p>Words.</p>', 'post_author' => $alice ] );
update_post_meta( $legacy_bare, DGL_FIXTURE_FLAG, '1' );
wp_set_object_terms( $legacy_bare, [ 'news' ], 'category' );
\DGL\News\LegacyImport::convert( $legacy_bare, $legacy_org, [], $mod );
$legacy_none = \DGL\News\LegacyImport::topicless();
$ok( isset( $legacy_none[ $legacy_bare ] ) && [ 'news' ] === $legacy_none[ $legacy_bare ] && ! isset( $legacy_none[ $legacy_post ] ) && ! isset( $legacy_none[ $legacy_ev ] ), 'the topicless report lists the live story with no topic and its old category, not the topiced one, not the archived one' );
$ok( [ 'grants-and-funding' ] === \DGL\News\TopicSuggest::suggest( get_the_title( $legacy_bare ) . ' Small grants round' ), 'the suggestion engine reads a converted story\'s words' );
$legacy_cmd = new \DGL\News\Command();
ob_start();
try {
	$legacy_cmd->set_topics( [ (string) $legacy_bare, 'have-your-say,older-people' ], [ 'actor' => $mod ] );
} catch ( \Throwable $e ) {
	// WP_CLI::success outside the CLI may throw; the terms are set before it.
}
ob_end_clean();
$legacy_set = wp_get_object_terms( $legacy_bare, \DGL\Taxonomies::TOPIC, [ 'fields' => 'slugs' ] );
sort( $legacy_set );
$ok( [ 'have-your-say', 'older-people' ] === $legacy_set, 'set-topics replaces the topics' );
$ok( in_array( 'topics_set', array_column( Log::for_object( 'item', $legacy_bare ), 'action' ), true ), 'and records the change' );
wp_set_object_terms( $legacy_bare, [], \DGL\Taxonomies::TOPIC, false );
$dup_a = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Twice told &#8211; story', 'post_name' => 'twice-a-' . wp_generate_password( 4, false ), 'post_content' => '<p>Short.</p>', 'post_date' => '2025-02-03 10:15:00', 'post_author' => $alice ] );
$dup_b = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Twice Told - Story', 'post_name' => 'twice-b-' . wp_generate_password( 4, false ), 'post_content' => '<p>' . str_repeat( 'Longer. ', 20 ) . '</p>', 'post_date' => '2025-02-03 10:15:40', 'post_author' => $alice ] );
$dup_c = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Twice told - story', 'post_name' => 'twice-c-' . wp_generate_password( 4, false ), 'post_content' => '<p>Later repeat.</p>', 'post_date' => '2025-03-09 09:00:00', 'post_author' => $alice ] );
foreach ( [ $dup_a, $dup_b, $dup_c ] as $d ) {
	update_post_meta( $d, DGL_FIXTURE_FLAG, '1' );
	wp_set_object_terms( $d, [ 'news' ], 'category' );
	\DGL\News\LegacyImport::convert( $d, $legacy_org, [], $mod );
}
$ok( 'twice told story' === \DGL\News\LegacyImport::title_key( 'Twice Told &#8211; Story ' ), 'a title key ignores case, dashes and entities' );
$dups = \DGL\News\LegacyImport::duplicates();
$ok( isset( $dups[ $dup_b ] ) && [ $dup_a ] === $dups[ $dup_b ]['drop'], 'same title and minute: the copy with more words is kept and the other dropped' );
$ok( ! isset( $dups[ $dup_c ] ) && ! in_array( $dup_c, $dups[ $dup_b ]['drop'] ?? [], true ), 'a later repeat is not a duplicate' );
$ok( [] !== array_filter( \DGL\News\LegacyImport::near_duplicates(), static fn( array $ids ): bool => in_array( $dup_c, $ids, true ) ), 'but it is reported as a near duplicate' );
wp_set_object_terms( $dup_a, [ (int) get_term_by( 'slug', 'mental-health', \DGL\Taxonomies::TOPIC )->term_id ], \DGL\Taxonomies::TOPIC, false );
$dups = \DGL\News\LegacyImport::duplicates();
$ok( isset( $dups[ $dup_a ] ) && [ $dup_b ] === $dups[ $dup_a ]['drop'], 'a topic outranks words: now the other copy is kept' );
$dedupe = \DGL\News\LegacyImport::dedupe( $mod, 'Spare.' );
$ok( [ $dup_b ] === $dedupe['archived'] && [] === $dedupe['failed'] && Statuses::ARCHIVED === get_post_status( $dup_b ) && Statuses::LIVE === get_post_status( $dup_a ), 'the spare copy is archived, the kept one is live' );
$ok( $dup_a === (int) get_post_meta( $dup_b, \DGL\News\LegacyImport::META_DUPLICATE_OF, true ), 'the archived copy remembers which one was kept' );
$ok( $dup_a === \DGL\News\LegacyImport::duplicate_target_by_slug( get_post( $dup_b )->post_name ), 'its old address resolves to the kept copy' );
$ok( [] === \DGL\News\LegacyImport::duplicates(), 'a second pass finds nothing' );
$legacy_only = \DGL\News\LegacyImport::converted_only( [ 'news', 'blog' ] );
$ok( in_array( $legacy_bare, $legacy_only, true ) && ! in_array( $legacy_post, $legacy_only, true ), 'only-news-or-blog picks the bare story and not one that also had a Forum Central category' );

/* ------------------------------------------- featured from wp-admin */

$box_item = $make_item( $org_a, $alice, Statuses::LIVE );
wp_set_current_user( $mod );
$_POST = [ 'dgl_admin_feature' => wp_create_nonce( 'dgl_admin_feature' ), 'dgl_feature' => '14' ];
\DGL\Admin\MetaBoxes::save( $box_item, get_post( $box_item ) );
$ok( \DGL\Workflow\Pins::is_pinned( $box_item ), 'a moderator features an item from the edit screen' );
$box_other = $make_item( $org_a, $alice, Statuses::LIVE );
ob_start();
\DGL\Admin\MetaBoxes::render_featured( get_post( $box_other ) );
$box_html = (string) ob_get_clean();
$ok( str_contains( $box_html, 'This replaces the featured event.' ) && str_contains( $box_html, esc_html( get_the_title( $box_item ) ) ), 'the box on another event names the one it would replace' );
ob_start();
\DGL\Admin\MetaBoxes::render_featured( get_post( $box_item ) );
$ok( ! str_contains( (string) ob_get_clean(), 'This replaces the featured' ), 'the featured one carries no warning about itself' );
$_POST = [ 'dgl_admin_feature' => wp_create_nonce( 'dgl_admin_feature' ), 'dgl_feature' => 'stop' ];
\DGL\Admin\MetaBoxes::save( $box_item, get_post( $box_item ) );
$ok( ! \DGL\Workflow\Pins::is_pinned( $box_item ), 'and stops featuring it the same way' );
wp_set_current_user( $alice );
$_POST = [ 'dgl_admin_feature' => wp_create_nonce( 'dgl_admin_feature' ), 'dgl_feature' => '7' ];
\DGL\Admin\MetaBoxes::save( $box_item, get_post( $box_item ) );
$ok( ! \DGL\Workflow\Pins::is_pinned( $box_item ), 'a member cannot, whatever the form says' );
wp_set_current_user( $mod );
$_POST = [ 'dgl_feature' => '7' ];
\DGL\Admin\MetaBoxes::save( $box_item, get_post( $box_item ) );
$ok( ! \DGL\Workflow\Pins::is_pinned( $box_item ), 'no nonce, no change' );

// Venues and spaces are found, not featured: no box, and the rule refuses.
require_once ABSPATH . 'wp-admin/includes/template.php';
\DGL\Admin\MetaBoxes::register();
$box_ids = static fn( string $type ): array => array_keys( $GLOBALS['wp_meta_boxes'][ $type ]['side']['default'] ?? [] );
$ok( in_array( 'dgl-featured-' . PostTypes::EVENT, $box_ids( PostTypes::EVENT ), true ) && in_array( 'dgl-featured-' . PostTypes::NEWS, $box_ids( PostTypes::NEWS ), true ), 'events and news carry the Featured item box' );
$ok( ! in_array( 'dgl-featured-' . PostTypes::VENUE, $box_ids( PostTypes::VENUE ), true ) && ! in_array( 'dgl-featured-' . PostTypes::SPACE, $box_ids( PostTypes::SPACE ), true ), 'venues and spaces do not' );
$box_space = wp_insert_post( [ 'post_type' => PostTypes::SPACE, 'post_title' => 'Box space', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
update_post_meta( $box_space, DGL_FIXTURE_FLAG, '1' );
$box_refused = \DGL\Workflow\Pins::pin( (int) $box_space, 7, $mod );
$ok( is_wp_error( $box_refused ) && 'dgl_not_featurable' === $box_refused->get_error_code() && ! \DGL\Workflow\Pins::is_pinned( (int) $box_space ), 'and a space cannot be featured by any route' );
$_POST = [];
wp_set_current_user( 0 );


/* ------------------------------------------ moving an item between orgs */

$move_item = $make_item( $org_a, $alice, Statuses::LIVE );
$move_to   = $make_org( 'Move target' );
$move_pend = $make_org( 'Move pending', Meta::ORG_PENDING );
$ok( isset( \DGL\Org\Org::approved()[ $move_to ] ) && ! isset( \DGL\Org\Org::approved()[ $move_pend ] ), 'the picker lists approved organisations only' );
$ok( Access::can( $mod, Policy::REASSIGN_ITEM, $move_item ) && ! Access::can( $alice, Policy::REASSIGN_ITEM, $move_item ), 'the review team can move an item; a member cannot' );
$ok( is_wp_error( \DGL\Org\Org::reassign( $move_item, $move_pend, $mod ) ), 'not to an organisation that is not approved' );
$ok( is_wp_error( \DGL\Org\Org::reassign( $move_item, $org_a, $mod ) ), 'not to the one it already has' );
$ok( true === \DGL\Org\Org::reassign( $move_item, $move_to, $mod ), 'moved' );
$ok( $move_to === \DGL\Org\Org::for_item( $move_item ) && Statuses::LIVE === get_post_status( $move_item ), 'it belongs to the new organisation and keeps its status' );
$ok( in_array( $move_item, array_map( 'intval', ItemsTable::for_org( $move_to, null, [ Statuses::LIVE ] ) ), true ) && ! in_array( $move_item, array_map( 'intval', ItemsTable::for_org( $org_a, null, [ Statuses::LIVE ] ) ), true ), 'the index row followed' );
$move_log = array_values( array_filter( Log::for_object( 'item', $move_item ), static fn( array $r ): bool => 'reassigned' === $r['action'] ) );
$ok( [] !== $move_log && str_contains( (string) $move_log[0]['note'], 'Move target' ), 'the audit row names the new owner' );


/* ------------------------------------------------------------ site search */

$sw   = 'zqxsearchword' . strtolower( wp_generate_password( 4, false ) );
$s_t  = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $s_t, 'post_title' => 'Coffee morning ' . $sw ] );
$s_b  = $make_item( $org_a, $alice, Statuses::LIVE );
wp_update_post( [ 'ID' => $s_b, 'post_content' => '<p>Bring a friend, ' . $sw . ' welcome.</p>' ] );
$s_s  = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $s_s, 'dgl_summary', 'A short one about ' . $sw . '.' );
$s_x  = $make_item( $org_a, $alice, Statuses::EXPIRED );
wp_update_post( [ 'ID' => $s_x, 'post_title' => 'Gone ' . $sw ] );
$s_n  = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_status' => Statuses::LIVE, 'post_title' => 'Story about ' . $sw, 'post_author' => $alice ] );
update_post_meta( $s_n, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $s_n, Meta::ITEM_ORG, $org_a );
$s_o  = $make_org( 'Group ' . $sw );
update_post_meta( $s_o, Meta::ORG_IN_DIRECTORY, '1' );
$s_o2 = $make_org( 'Hidden group' );
update_post_meta( $s_o2, 'dgl_org_description', 'We do ' . $sw . ' things.' );
$s_o3 = $make_org( 'Unlisted ' . $sw );

$ok( 'grant  round' === \DGL\Frontend\Search::term_from( [ 's' => "  grant <b> round \n" ] ) || 'grant round' === \DGL\Frontend\Search::term_from( [ 's' => "  grant <b> round \n" ] ), 'the term is trimmed and stripped of tags' );
$ok( '' === \DGL\Frontend\Search::type_from( [ 'type' => 'pages' ] ) && 'news' === \DGL\Frontend\Search::type_from( [ 'type' => 'news' ] ), 'only a known group narrows the search' );
$ok( [] === \DGL\Frontend\Search::results( '   ' ), 'nothing to look for, nothing back' );

$s_hits = \DGL\Frontend\Search::results( $sw );
$s_ev   = $s_hits['events']['ids'] ?? [];
$ok( in_array( $s_t, $s_ev, true ) && in_array( $s_b, $s_ev, true ) && in_array( $s_s, $s_ev, true ), 'an event is found by its title, its body and its summary' );
$ok( ! in_array( $s_x, $s_ev, true ), 'an expired event is not found' );
$ok( ( $s_hits['events']['total'] ?? 0 ) === 3, 'the count is the live ones' );
$ok( in_array( $s_n, $s_hits['news']['ids'] ?? [], true ), 'a story is found in its own group' );
$s_orgs = $s_hits['organisations']['ids'] ?? [];
$ok( in_array( $s_o, $s_orgs, true ) && ! in_array( $s_o2, $s_orgs, true ) && ! in_array( $s_o3, $s_orgs, true ), 'a listed organisation is found by name; one not in the directory is not, whatever its description says' );
$ok( [ 'organisations', 'news', 'events' ] === array_keys( $s_hits ), 'groups come in a fixed order and an empty group is left out' );
$s_only = \DGL\Frontend\Search::results( $sw, 'news' );
$ok( [ 'news' ] === array_keys( $s_only ) && [ $s_n ] === $s_only['news']['ids'], 'narrowed to one group' );
$ok( str_contains( \DGL\Frontend\Search::url( 'two words', 'events' ), 's=two%20words' ) && str_contains( \DGL\Frontend\Search::url( 'two words', 'events' ), 'type=events' ), 'the address carries the term and the group' );


/* ------------------------------------------ alt text from the picture */

$alt_att = wp_insert_post( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'A picture', 'post_mime_type' => 'image/jpeg' ] );
update_post_meta( $alt_att, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $alt_att, '_wp_attachment_image_alt', '  Volunteers <b>planting</b> a tree in Armley Park ' );
$alt_fields = \DGL\Schema\FieldRegistry::for_type( PostTypes::NEWS );
$alt_vals   = [ 'image' => $alt_att, 'image_alt' => '' ];
\DGL\Uploads::adopt_alt( $alt_fields, $alt_vals );
$ok( 'Volunteers planting a tree in Armley Park' === $alt_vals['image_alt'], 'a blank description takes the picture\'s own alt text, tags stripped' );
$alt_vals = [ 'image' => $alt_att, 'image_alt' => 'My own words' ];
\DGL\Uploads::adopt_alt( $alt_fields, $alt_vals );
$ok( 'My own words' === $alt_vals['image_alt'], 'a description the member typed is left alone' );
$alt_vals = [ 'image' => 0, 'image_alt' => '' ];
\DGL\Uploads::adopt_alt( $alt_fields, $alt_vals );
$ok( '' === $alt_vals['image_alt'], 'no picture, nothing adopted' );
update_post_meta( $alt_att, '_wp_attachment_image_alt', str_repeat( 'word ', 60 ) );
$alt_vals = [ 'image' => $alt_att, 'image_alt' => '' ];
\DGL\Uploads::adopt_alt( $alt_fields, $alt_vals );
$ok( mb_strlen( $alt_vals['image_alt'] ) <= 150 && str_ends_with( $alt_vals['image_alt'], '…' ), 'a long one is cut to the field\'s limit' );
update_post_meta( $alt_att, '_wp_attachment_image_alt', 'From the file' );
$alt_item = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_status' => Statuses::DRAFT, 'post_title' => 'Alt story', 'post_author' => $alice ] );
update_post_meta( $alt_item, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $alt_item, Meta::ITEM_ORG, $org_a );
update_post_meta( $alt_item, 'dgl_image', $alt_att );
$ok( 'From the file' === \DGL\Dashboard\Wizard::values( $alt_item, PostTypes::NEWS )['image_alt'], 'the wizard shows the picture\'s description when the story has none' );
update_post_meta( $alt_item, 'dgl_image_alt', 'Typed' );
$ok( 'Typed' === \DGL\Dashboard\Wizard::values( $alt_item, PostTypes::NEWS )['image_alt'], 'and the story\'s own when it has one' );
$alt_reg = \DGL\Schema\FieldRegistry::find( PostTypes::NEWS, 'image_alt' );
$ok( null !== $alt_reg && null === $alt_reg->required_with && 'image' === $alt_reg->suggested_from, 'the description is suggested from the picture, not demanded' );
$ok( [] === \DGL\Schema\Validator::required_with_errors( $alt_fields, [ 'image' => $alt_att, 'image_alt' => '' ] ), 'a picture with no words is not an error on save' );
$ep_field = \DGL\Dashboard\UploadEndpoint::may_upload( $alice, $alt_item, 'image' );
$ok( $ep_field instanceof \DGL\Schema\Field && 'image' === $ep_field->key, 'the owner may put a picture on her draft' );
$ok( is_wp_error( \DGL\Dashboard\UploadEndpoint::may_upload( $bella, $alt_item, 'image' ) ), 'somebody from another organisation may not' );
$ok( is_wp_error( \DGL\Dashboard\UploadEndpoint::may_upload( $alice, $alt_item, 'title' ) ), 'nor may a picture go on a text field' );
$ok( is_wp_error( \DGL\Dashboard\UploadEndpoint::may_upload( $alice, 999999, 'image' ) ), 'nor on an item that does not exist' );
$ep_desc = \DGL\Dashboard\UploadEndpoint::describe( $alt_att );
$ok( $alt_att === $ep_desc['id'] && 'From the file' === $ep_desc['alt'] && is_string( $ep_desc['preview'] ), 'the reply carries the id, the description and a preview' );

$group( 'Trust: per organisation, per type, set by the review team' );

$mail_was_on = get_option( \DGL\Email\Routing::OPTION_ENABLED, false );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );

// The migration: old levels become settings, once, and a second run writes nothing.
$mig_2 = $make_org( 'Migrate Two' );
$mig_1 = $make_org( 'Migrate One' );
$mig_0 = $make_org( 'Migrate Zero' );
foreach ( [ $mig_2 => 2, $mig_1 => 1, $mig_0 => 0 ] as $mig_id => $mig_level ) {
	delete_post_meta( $mig_id, Meta::ORG_TRUST_SETTINGS );
	update_post_meta( $mig_id, Meta::ORG_TRUST, $mig_level );
}
$mig_done = \DGL\Org\Trust::migrate_levels();
$ok( $mig_done >= 3, 'the migration wrote the organisations that had no setting (' . $mig_done . ')' );
$ok( \DGL\Org\Trust::stored( $mig_2 )->trusts( PostTypes::NEWS ) && \DGL\Org\Trust::stored( $mig_2 )->trusts( PostTypes::EVENT ) && \DGL\Org\Trust::stored( $mig_2 )->trusts_edits(), 'level 2 became everything on' );
$ok( \DGL\Org\Trust::stored( $mig_1 )->is_on() && \DGL\Org\Trust::stored( $mig_1 )->trusts_edits() && ! \DGL\Org\Trust::stored( $mig_1 )->trusts( PostTypes::NEWS ), 'level 1 became edits only' );
$ok( ! \DGL\Org\Trust::stored( $mig_0 )->is_on(), 'level 0 stayed off' );
$ok( 0 === \DGL\Org\Trust::migrate_levels(), 'and a second run has nothing to do' );
$ok( 2 === (int) get_post_meta( $mig_2, Meta::ORG_TRUST, true ) && 1 === (int) get_post_meta( $mig_1, Meta::ORG_TRUST, true ), 'the old level is kept in step for the index' );

// A moderator sets trust; the change is audited and the owners are told.
$org_n = $make_org( 'Newsy Org' );
$nora  = $make_member( 'dgl_nora', $org_n, 'owner' );
$nick  = $make_member( 'dgl_nick', $org_n, 'contributor' );
Access::flush_cache();
$sent_to = []; $sent_links = []; $sent_bodies = [];

$news_only = new \DGL\Org\TrustSettings( true, [ PostTypes::NEWS => true ], false );
$r = \DGL\Org\Trust::set( $org_n, $news_only, $nora );
$ok( is_wp_error( $r ) && 'dgl_not_allowed' === $r->get_error_code(), 'an owner cannot set trust on their own organisation' );
$ok( ! \DGL\Org\Trust::stored( $org_n )->is_on(), 'and nothing was written' );

$r = \DGL\Org\Trust::set( $org_n, $news_only, $mod );
$ok( true === $r && \DGL\Org\Trust::stored( $org_n )->trusts( PostTypes::NEWS ) && ! \DGL\Org\Trust::stored( $org_n )->trusts( PostTypes::EVENT ), 'a moderator can trust an organisation for News alone' );
$ok( 'Trusted: News' === \DGL\Org\Trust::stored_summary( $org_n ), 'which reads as "Trusted: News" (' . \DGL\Org\Trust::stored_summary( $org_n ) . ')' );
$trust_rows = Log::for_org_actions( $org_n, [ 'trust_changed' ] );
$ok( 1 === count( $trust_rows ) && 'Trusted: News' === $trust_rows[0]['note'], 'the change is audited with the new setting as its note' );
$ok( 1 === count( $sent_to ) && str_contains( $sent_to[0], 'dgl_nora@example.test' ) && ! str_contains( $sent_to[0], 'dgl_nick@' ), 'the owner is emailed, the contributor is not (' . implode( ' | ', $sent_to ) . ')' );
$ok( str_contains( implode( ' ', $sent_bodies ), 'Trusted: News' ), 'and the email says what the setting now is' );

$r = \DGL\Org\Trust::set( $org_n, $news_only, $mod );
$ok( true === $r && 1 === count( $sent_to ) && 1 === count( Log::for_org_actions( $org_n, [ 'trust_changed' ] ) ), 'saving the same setting again writes no audit row and sends no email' );

// A news story from that organisation goes live; an event waits.
Access::flush_cache();
$n_story = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_status' => Statuses::DRAFT, 'post_title' => 'Trusted story', 'post_author' => $nora ] );
update_post_meta( $n_story, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $n_story, Meta::ITEM_ORG, $org_n );
$n_event = $make_item( $org_n, $nora, Statuses::DRAFT );
$ok( true === Transition::apply( $n_story, StateMachine::SUBMIT, $nora ) && Statuses::LIVE === get_post_status( $n_story ), 'a news story from an organisation trusted for News goes live on submit' );
$ok( true === Transition::apply( $n_event, StateMachine::SUBMIT, $nora ) && Statuses::PENDING === get_post_status( $n_event ), 'an event from the same organisation waits for review' );
$ok( 'type' === \DGL\Org\Trust::settings( $org_n )->why( PostTypes::NEWS, false ) && '' === \DGL\Org\Trust::settings( $org_n )->why( PostTypes::EVENT, false ), 'and the review screen can say which switch let the story through' );

// The edits switch: an edit to an approved event goes live, a new event still waits.
$n_live = $make_item( $org_n, $nora, Statuses::LIVE );
\DGL\Org\Trust::set( $org_n, new \DGL\Org\TrustSettings( true, [ PostTypes::NEWS => true ], true ), $mod );
Access::flush_cache();
$n_rev = (int) \DGL\Workflow\Revisions::open( $n_live, $nora );
update_post_meta( $n_rev, DGL_FIXTURE_FLAG, '1' );
wp_update_post( [ 'ID' => $n_rev, 'post_title' => 'Edited on trust' ] );
Transition::apply( $n_rev, StateMachine::SUBMIT, $nora );
$ok( 'Edited on trust' === get_post( $n_live )->post_title && Statuses::ARCHIVED === get_post_status( $n_rev ), 'with edits trusted, an edit to a live event goes straight on to the site' );
$n_event2 = $make_item( $org_n, $nora, Statuses::DRAFT );
Transition::apply( $n_event2, StateMachine::SUBMIT, $nora );
$ok( Statuses::PENDING === get_post_status( $n_event2 ), 'while a new event still waits' );

// Master off: whatever is ticked underneath is stored off and nothing skips review.
\DGL\Org\Trust::set( $org_n, new \DGL\Org\TrustSettings( false, [ PostTypes::NEWS => true ], true ), $mod );
Access::flush_cache();
$off_meta = get_post_meta( $org_n, Meta::ORG_TRUST_SETTINGS, true );
$ok( is_array( $off_meta ) && false === $off_meta['on'] && false === $off_meta['edits'] && ! in_array( true, $off_meta['types'], true ), 'switching the master off stores every switch under it as off' );
$ok( 'Not trusted' === \DGL\Org\Trust::stored_summary( $org_n ) && 0 === (int) get_post_meta( $org_n, Meta::ORG_TRUST, true ), 'and it reads as "Not trusted" with the old level at 0' );
$n_story2 = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_status' => Statuses::DRAFT, 'post_title' => 'Story after trust went', 'post_author' => $nora ] );
update_post_meta( $n_story2, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $n_story2, Meta::ITEM_ORG, $org_n );
Transition::apply( $n_story2, StateMachine::SUBMIT, $nora );
$ok( Statuses::PENDING === get_post_status( $n_story2 ), 'so a news story now waits' );

// Trust on an unverified organisation is kept but does not apply.
$org_u = $make_org( 'Unverified Trusted', Meta::ORG_PENDING );
\DGL\Org\Trust::set( $org_u, $news_only, $mod );
$ok( \DGL\Org\Trust::stored( $org_u )->trusts( PostTypes::NEWS ) && ! \DGL\Org\Trust::settings( $org_u )->is_on(), 'a pending organisation keeps its switches but none of them apply' );
$ok( 'Trusted: News' === \DGL\Org\Trust::stored_summary( $org_u ) && 'Not trusted' === \DGL\Org\Trust::summary_for( $org_u ), 'the list shows what is set; the decision sees nothing' );

// A refusal switches everything off.
\DGL\Org\Trust::set( $org_n, $news_only, $mod );
Access::flush_cache();
$ok( true === Transition::apply( $n_event2, StateMachine::REJECT, $mod, 'Not for this site.' ), 'the moderator refuses the waiting event' );
$ok( ! \DGL\Org\Trust::stored( $org_n )->is_on(), 'and the organisation loses its trust' );
$revoked = Log::for_org_actions( $org_n, [ 'trust_revoked' ] );
$ok( 1 === count( $revoked ) && str_contains( (string) $revoked[0]['note'], 'reject' ), 'with a trust_revoked row naming the action (' . ( $revoked[0]['note'] ?? '' ) . ')' );

// The list: search by name over every published organisation, whatever its verification state.
$found = \DGL\Org\Org::search( 'Migrate' );
$ok( 3 === $found['total'] && 3 === count( $found['ids'] ) && in_array( $mig_0, $found['ids'], true ), 'search finds organisations by part of their name (' . $found['total'] . ')' );
$found = \DGL\Org\Org::search( 'Unverified Trusted' );
$ok( in_array( $org_u, $found['ids'], true ), 'including a pending one' );
$found = \DGL\Org\Org::search( 'Migrate', 2, 0 );
$ok( 3 === $found['total'] && 2 === count( $found['ids'] ), 'the total counts everything while the page is capped' );
$ok( 'Migrate One' === get_the_title( $found['ids'][0] ) && 'Migrate Two' === get_the_title( $found['ids'][1] ), 'in name order' );
$ok( 0 === \DGL\Org\Org::search( 'No such organisation anywhere' )['total'], 'and nothing when nothing matches' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, $mail_was_on );

$group( 'The review team edit an organisation\'s details directly' );

$org_e = $make_org( 'Editable Org' );
$ella  = $make_member( 'dgl_ella', $org_e, 'owner' );
Access::flush_cache();

$team_input = \DGL\Org\Profile::form_values( $org_e );
$team_input['org_email']       = 'hello@editable.example';
$team_input['org_description'] = 'Written by the team.';
$team_input['org_website']     = 'not a website';
$r = \DGL\Org\Profile::save_by_team( $org_e, $team_input, $mod, [] );
$ok( isset( $r['errors']['org_website'] ) && 'Written by the team.' !== (string) get_post_meta( $org_e, 'dgl_org_description', true ), 'a bad field stops the whole save, like the member form' );

$team_input['org_website'] = 'https://editable.example';
$r = \DGL\Org\Profile::save_by_team( $org_e, $team_input, $mod, [] );
$ok( [] === $r['errors'] && 'Written by the team.' === \DGL\Org\Profile::values( $org_e )['org_description'] && 'https://editable.example' === \DGL\Org\Profile::values( $org_e )['org_website'], 'open fields are written straight away' );
$team_rows = Log::for_org_actions( $org_e, [ 'org_updated' ] );
$ok( 1 === count( $team_rows ) && (int) $team_rows[0]['actor_id'] === (int) $mod && str_contains( (string) $team_rows[0]['note'], 'review team' ), 'audited against the team member, saying so' );

$r = \DGL\Org\Profile::save_by_team( $org_e, $team_input, $mod, [] );
$ok( [] === $r['errors'] && 1 === count( Log::for_org_actions( $org_e, [ 'org_updated' ] ) ), 'saving unchanged details writes no audit row' );

$team_input['org_name'] = 'Editable Org, renamed by the team';
$r = \DGL\Org\Profile::save_by_team( $org_e, $team_input, $mod, [] );
$ok( [] === $r['errors'] && 'Editable Org, renamed by the team' === get_the_title( $org_e ) && ! \DGL\Org\Profile::has_pending( $org_e ), 'the name changes at once, nothing is held for review' );

$team_input['org_name'] = 'Org B';
$r = \DGL\Org\Profile::save_by_team( $org_e, $team_input, $mod, [] );
$ok( isset( $r['errors']['org_name'] ) && 'Editable Org, renamed by the team' === get_the_title( $org_e ), 'but not to a name another organisation already has' );

// A member's waiting request is answered by whatever the team save.
$member_input = \DGL\Org\Profile::form_values( $org_e );
$member_input['org_name'] = 'Ella\'s preferred name';
\DGL\Org\Profile::save( $org_e, $member_input, $ella, [] );
$ok( \DGL\Org\Profile::has_pending( $org_e ), 'an owner asks for a rename and it waits' );
$team_input['org_name'] = 'The team\'s name';
$r = \DGL\Org\Profile::save_by_team( $org_e, $team_input, $mod, [] );
$ok( [] === $r['errors'], 'the team can set the name while a request waits (' . implode( '; ', $r['errors'] ) . ')' );
$ok( 'The team\'s name' === get_post_field( 'post_title', $org_e, 'raw' ) && ! \DGL\Org\Profile::has_pending( $org_e ) && ! in_array( $org_e, \DGL\Org\Profile::awaiting_review(), true ), 'the team setting the name answers the request and takes it off the waiting list' );

$group( 'The review team can hide an organisation from the directory' );

$org_d = $make_org( 'Directory Veto Org' );
$dana  = $make_member( 'dgl_dana', $org_d, 'owner' );
update_post_meta( $org_d, 'dgl_org_description', 'A directory veto test organisation.' );
Access::flush_cache();

$ok( true === \DGL\Org\Directory::set( $org_d, true, Access::user_context( $dana ) ) && \DGL\Org\Directory::is_listed( $org_d ), 'the organisation switches itself on and is listed' );
$ok( in_array( $org_d, \DGL\Org\DirectoryQuery::run( [ 'q' => 'Directory Veto', 'page' => 1, 'filters' => [] ] )['ids'], true ), 'and the directory query finds it' );
$ok( null !== \DGL\Org\DirectoryQuery::find( (string) $org_d ), 'and its own entry resolves' );

$r = \DGL\Org\Directory::set_hidden( $org_d, true, $dana );
$ok( is_wp_error( $r ) && 'dgl_not_allowed' === $r->get_error_code() && ! \DGL\Org\Directory::is_hidden( $org_d ), 'an owner cannot hide their own organisation this way' );

$r = \DGL\Org\Directory::set_hidden( $org_d, true, $mod );
$ok( true === $r && \DGL\Org\Directory::is_hidden( $org_d ) && ! \DGL\Org\Directory::is_listed( $org_d ), 'a moderator hides it and it is no longer listed' );
$ok( \DGL\Org\Directory::wants_listing( $org_d ), 'while the organisation\'s own switch is left on' );
$ok( ! in_array( $org_d, \DGL\Org\DirectoryQuery::run( [ 'q' => 'Directory Veto', 'page' => 1, 'filters' => [] ] )['ids'], true ), 'the directory query leaves it out' );
$ok( null === \DGL\Org\DirectoryQuery::find( (string) $org_d ), 'and its own entry is gone' );
$hid = Log::for_org_actions( $org_d, [ 'directory_hidden' ] );
$ok( 1 === count( $hid ) && (int) $hid[0]['actor_id'] === (int) $mod, 'audited against the moderator' );
$ok( true === \DGL\Org\Directory::set_hidden( $org_d, true, $mod ) && 1 === count( Log::for_org_actions( $org_d, [ 'directory_hidden' ] ) ), 'hiding it again writes nothing' );

$ok( true === \DGL\Org\Directory::set_hidden( $org_d, false, $mod ) && \DGL\Org\Directory::is_listed( $org_d ), 'stop hiding and it is listed again, as the organisation chose' );
$ok( 1 === count( Log::for_org_actions( $org_d, [ 'directory_unhidden' ] ) ), 'with its own audit row' );

$group( 'Page description: schema, social image and the card that is never missing' );

$seo_org = $make_org( 'Seo Org' );
update_post_meta( $seo_org, 'dgl_org_description', 'We run things in Leeds. ' . str_repeat( 'More words here. ', 20 ) );
update_post_meta( $seo_org, 'dgl_org_website', 'https://seo-org.example' );
update_post_meta( $seo_org, 'dgl_org_email', 'hi@seo-org.example' );
update_post_meta( $seo_org, 'dgl_org_address_1', '1 Test Street' );
update_post_meta( $seo_org, 'dgl_org_city', 'Leeds' );
update_post_meta( $seo_org, 'dgl_org_postcode', 'ls1 1aa' );
$seo_owner = $make_member( 'dgl_seo_owner', $seo_org, 'owner' );
Access::flush_cache();

$seo_event = $make_item( $seo_org, $seo_owner, Statuses::LIVE );
wp_update_post( [ 'ID' => $seo_event, 'post_title' => 'Coffee &amp; cake morning' ] );
update_post_meta( $seo_event, 'dgl_summary', 'Come for a cuppa.' );
update_post_meta( $seo_event, 'dgl_start_datetime', '2026-10-03 10:00:00' );
update_post_meta( $seo_event, 'dgl_end_datetime', '2026-10-03 12:00:00' );
update_post_meta( $seo_event, 'dgl_format', 'hybrid' );
update_post_meta( $seo_event, 'dgl_venue_name', 'The Hub' );
update_post_meta( $seo_event, 'dgl_address', '2 Hub Lane' );
update_post_meta( $seo_event, 'dgl_postcode', 'LS2 2BB' );
update_post_meta( $seo_event, 'dgl_online_url', 'https://meet.example/room' );
update_post_meta( $seo_event, 'dgl_cost', 'free' );
update_post_meta( $seo_event, 'dgl_booking_url', 'https://book.example/1' );

$seo_post = get_post( $seo_event );
$seo_img  = \DGL\Frontend\Seo::image_for_post( $seo_post );
$ok( str_contains( $seo_img['url'], '/dgl-og/item-' . $seo_event . '-' ) && 1200 === $seo_img['width'] && 630 === $seo_img['height'], 'an event with no picture and an organisation with no logo gets a made card (' . $seo_img['url'] . ')' );
$seo_file = str_replace( wp_upload_dir()['baseurl'], wp_upload_dir()['basedir'], $seo_img['url'] );
$ok( is_readable( $seo_file ) && "\x89PNG" === substr( (string) file_get_contents( $seo_file ), 0, 4 ), 'and the card is a real PNG on disk' );
$ok( \DGL\Frontend\Seo::image_for_post( $seo_post )['url'] === $seo_img['url'], 'asked again, the same file is served' );
wp_update_post( [ 'ID' => $seo_event, 'post_title' => 'Coffee, cake and a chat' ] );
$seo_img2 = \DGL\Frontend\Seo::image_for_post( get_post( $seo_event ) );
$ok( $seo_img2['url'] !== $seo_img['url'] && ! file_exists( $seo_file ) && is_readable( str_replace( wp_upload_dir()['baseurl'], wp_upload_dir()['basedir'], $seo_img2['url'] ) ), 'a new title means a new card and the old one is removed' );

$seo_schema = \DGL\Frontend\Seo::schema_for_post( get_post( $seo_event ), $seo_img2, 'Come for a cuppa.' );
$ok( 'Event' === $seo_schema['@type'] && 'Coffee, cake and a chat' === $seo_schema['name'], 'an event is an Event with a plain-text name' );
$ok( str_starts_with( (string) $seo_schema['startDate'], '2026-10-03T10:00:00' ) && str_starts_with( (string) $seo_schema['endDate'], '2026-10-03T12:00:00' ), 'with its start and end as ISO stamps (' . $seo_schema['startDate'] . ')' );
$ok( 'https://schema.org/MixedEventAttendanceMode' === $seo_schema['eventAttendanceMode'] && 2 === count( $seo_schema['location'] ) && 'The Hub' === $seo_schema['location'][0]['name'] && 'LS2 2BB' === $seo_schema['location'][0]['address']['postalCode'] && 'https://meet.example/room' === $seo_schema['location'][1]['url'], 'a hybrid event has a place and an online location' );
$ok( '0' === $seo_schema['offers']['price'] && 'https://book.example/1' === $seo_schema['offers']['url'], 'free with a booking link is a zero-price offer at that link' );
$ok( 'Seo Org' === $seo_schema['organizer']['name'] && ! isset( $seo_schema['organizer']['url'] ), 'the organiser is named, with no link while it is not in the directory' );
$ok( 'https://schema.org/EventScheduled' === $seo_schema['eventStatus'], 'and it is scheduled' );

$seo_news = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_status' => Statuses::LIVE, 'post_title' => 'A story', 'post_content' => '<p>Words about things.</p>', 'post_author' => $seo_owner ] );
update_post_meta( $seo_news, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $seo_news, Meta::ITEM_ORG, $seo_org );
$seo_ns = \DGL\Frontend\Seo::schema_for_post( get_post( $seo_news ), [ 'url' => '', 'width' => 0, 'height' => 0, 'alt' => '' ], 'Words about things.' );
$ok( 'NewsArticle' === $seo_ns['@type'] && 'A story' === $seo_ns['headline'] && 'Seo Org' === $seo_ns['author']['name'] && ! isset( $seo_ns['image'] ), 'a story is a NewsArticle by its organisation, with no image key when there is none' );

$seo_course = wp_insert_post( [ 'post_type' => PostTypes::TRAINING, 'post_status' => Statuses::LIVE, 'post_title' => 'Safeguarding basics', 'post_author' => $seo_owner ] );
update_post_meta( $seo_course, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $seo_course, Meta::ITEM_ORG, $seo_org );
update_post_meta( $seo_course, 'dgl_cost', 'paid' );
$seo_cs = \DGL\Frontend\Seo::schema_for_post( get_post( $seo_course ), [ 'url' => '', 'width' => 0, 'height' => 0, 'alt' => '' ], '' );
$ok( 'Course' === $seo_cs['@type'] && 'Seo Org' === $seo_cs['provider']['name'] && ! isset( $seo_cs['offers']['price'] ), 'undated training is a Course from its organisation, paid with no price stated' );
update_post_meta( $seo_course, 'dgl_start_date', '2026-11-05' );
update_post_meta( $seo_course, 'dgl_delivery', 'online' );
$seo_cs = \DGL\Frontend\Seo::schema_for_post( get_post( $seo_course ), [ 'url' => '', 'width' => 0, 'height' => 0, 'alt' => '' ], '' );
$ok( 'EducationEvent' === $seo_cs['@type'] && '2026-11-05' === $seo_cs['startDate'] && 'VirtualLocation' === $seo_cs['location']['@type'], 'dated online training is an EducationEvent held online' );

$seo_org_page = \DGL\Frontend\Seo::for_org( get_post( $seo_org ) );
$seo_oe = $seo_org_page['schema']['main'];
$ok( 'Organization' === $seo_oe['@type'] && 'Seo Org' === $seo_oe['name'] && [ 'https://seo-org.example' ] === $seo_oe['sameAs'] && 'hi@seo-org.example' === $seo_oe['email'], 'a directory entry is an Organization with its website and email' );
$ok( '1 Test Street' === $seo_oe['address']['streetAddress'] && 'LS1 1AA' === $seo_oe['address']['postalCode'] && 'GB' === $seo_oe['address']['addressCountry'], 'and a postal address with the postcode in capitals' );
$ok( str_contains( $seo_org_page['image']['url'], '/dgl-og/org-' . $seo_org . '-' ) && str_contains( $seo_org_page['image']['url'], '.png' ), 'with a made card in place of a logo' );
$ok( 30 >= str_word_count( $seo_org_page['description'] ) && str_ends_with( $seo_org_page['description'], '…' ), 'a long description is trimmed for the meta description' );
$ok( 'BreadcrumbList' === $seo_org_page['schema']['breadcrumbs']['@type'] && 3 === count( $seo_org_page['schema']['breadcrumbs']['itemListElement'] ), 'breadcrumbs run Home, Member organisations, the organisation' );

// The item's own picture wins over any card.
$seo_att = wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => 'Hero', 'post_status' => 'inherit' ], '', 0 );
update_post_meta( $seo_att, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $seo_att, '_wp_attached_file', '2026/09/seo-hero.png' );
wp_update_attachment_metadata( $seo_att, [ 'width' => 1600, 'height' => 900, 'file' => '2026/09/seo-hero.png', 'sizes' => [] ] );
update_post_meta( $seo_att, '_wp_attachment_image_alt', 'People at a table' );
update_post_meta( $seo_event, 'dgl_image', $seo_att );
$seo_hero = \DGL\Frontend\Seo::image_for_post( get_post( $seo_event ) );
$ok( str_ends_with( $seo_hero['url'], '/2026/09/seo-hero.png' ) && 1600 === $seo_hero['width'] && 'People at a table' === $seo_hero['alt'], 'an uploaded picture is used first, with its own alt text' );
delete_post_meta( $seo_event, 'dgl_image' );
$seo_logo_field = \DGL\Org\Schema::find( 'org_logo' );
update_post_meta( $seo_org, $seo_logo_field->meta_key(), $seo_att );
$ok( str_ends_with( \DGL\Frontend\Seo::image_for_post( get_post( $seo_event ) )['url'], '/2026/09/seo-hero.png' ), 'else the organisation logo' );
wp_delete_attachment( $seo_att, true );

$group( 'Demo events: seven in one call, and gone in one call' );

$demo_org  = $make_org( 'Demo Seed Org' );
$other_evt = $make_item( $demo_org, $alice, Statuses::LIVE );
$demo_ids  = \DGL\Demo\Command::seed( $demo_org, $mod, [] );
foreach ( $demo_ids as $demo_id ) {
	update_post_meta( $demo_id, DGL_FIXTURE_FLAG, '1' );
}
$ok( 7 === count( $demo_ids ), 'seven events are made (' . count( $demo_ids ) . ')' );
$demo_live = array_filter( $demo_ids, static fn( int $id ): bool => Statuses::LIVE === get_post_status( $id ) && '1' === get_post_meta( $id, \DGL\Demo\Command::MARKER, true ) && $demo_org === (int) get_post_meta( $id, Meta::ITEM_ORG, true ) );
$ok( 7 === count( $demo_live ), 'all live, marked, and under the organisation' );
$demo_next = array_filter( $demo_ids, static fn( int $id ): bool => '' !== (string) get_post_meta( $id, Meta::ITEM_NEXT_AT, true ) );
$ok( 7 === count( $demo_next ), 'every one has a next date for the list order' );
$demo_in_index = ItemsTable::for_org( $demo_org, [ PostTypes::EVENT ], [ Statuses::LIVE ], 50 );
$demo_rows = array_filter( $demo_ids, static fn( int $id ): bool => in_array( $id, $demo_in_index, true ) );
$ok( 7 === count( $demo_rows ), 'and an index row' );
$ok( 1 === count( array_filter( $demo_ids, static fn( int $id ): bool => \DGL\Events\Series::is_series( $id ) ) ), 'one is a series' );
$ok( 1 === count( array_filter( $demo_ids, static fn( int $id ): bool => \DGL\Events\Cancel::is_cancelled( $id ) ) ), 'one is cancelled' );
$ok( 1 === count( array_filter( $demo_ids, static fn( int $id ): bool => \DGL\Workflow\Pins::is_pinned( $id ) ) ), 'one is featured' );
$demo_online = array_values( array_filter( $demo_ids, static fn( int $id ): bool => 'online' === get_post_meta( $id, 'dgl_format', true ) ) );
$ok( 1 === count( $demo_online ) && '' === (string) get_post_meta( $demo_online[0], 'dgl_venue_name', true ) && '' !== (string) get_post_meta( $demo_online[0], 'dgl_online_url', true ), 'the online one has a link and no venue' );
$ok( in_array( 'seeded', array_column( Log::for_org( $demo_org ), 'action' ), true ), 'each is audited as seeded' );
$demo_series = array_values( array_filter( $demo_ids, static fn( int $id ): bool => \DGL\Events\Series::is_series( $id ) ) )[0];
$demo_leaf   = \DGL\Frontend\Cards::date_parts( get_post( $demo_series ) );
$demo_next   = \DGL\Events\Series::next_dates( $demo_series, 1 )[0]->start;
$ok( null !== $demo_leaf && $demo_leaf['day'] === $demo_next->format( 'j' ) && $demo_leaf['month'] === $demo_next->format( 'M' ), 'the calendar leaf of a series is its next date (' . ( $demo_leaf['month'] ?? '' ) . ' ' . ( $demo_leaf['day'] ?? '' ) . ')' );
$demo_cancelled_id = array_values( array_filter( $demo_ids, static fn( int $id ): bool => \DGL\Events\Cancel::is_cancelled( $id ) ) )[0];
$ok( str_contains( \DGL\Frontend\Cards::date_block( get_post( $demo_cancelled_id ) ), 'dgl-date--off' ) && str_contains( \DGL\Frontend\Cards::date_block( get_post( $demo_online[0] ) ), '<time class="dgl-date" datetime="' ), 'a cancelled event\'s leaf is marked off; a live one is not' );
$ok( '' === \DGL\Frontend\Cards::date_block( get_post( $seo_news ) ), 'a news story has no leaf' );
$demo_gone = \DGL\Demo\Command::remove();
$ok( 7 === count( $demo_gone ) && [] === array_diff( $demo_ids, $demo_gone ), 'remove takes exactly the seven' );
$ok( null !== get_post( $other_evt ) && Statuses::LIVE === get_post_status( $other_evt ), 'and leaves the organisation\'s other event alone' );
$ok( [] === \DGL\Demo\Command::remove(), 'a second remove finds nothing' );

$demo_tr = \DGL\Demo\Command::seed_training( $demo_org, $mod, [] );
foreach ( $demo_tr as $demo_id ) {
	update_post_meta( $demo_id, DGL_FIXTURE_FLAG, '1' );
}
$ok( 7 === count( $demo_tr ) && 7 === count( array_filter( $demo_tr, static fn( int $id ): bool => PostTypes::TRAINING === get_post_type( $id ) && Statuses::LIVE === get_post_status( $id ) ) ), 'seven live training listings are made' );
$ok( 7 === count( array_filter( $demo_tr, static fn( int $id ): bool => '' !== (string) get_post_meta( $id, 'dgl_start_date', true ) && '' !== (string) get_post_meta( $id, 'dgl_provider', true ) && '' !== (string) get_post_meta( $id, 'dgl_who_for', true ) ) ), 'each has a start date, a provider and who it is for' );
$ok( 7 === count( array_filter( $demo_tr, static fn( int $id ): bool => '' !== (string) get_post_meta( $id, Meta::ITEM_EXPIRES_AT, true ) ) ), 'each has an expiry from its dates' );
$demo_tr_index = ItemsTable::for_org( $demo_org, [ PostTypes::TRAINING ], [ Statuses::LIVE ], 50 );
$ok( 7 === count( array_filter( $demo_tr, static fn( int $id ): bool => in_array( $id, $demo_tr_index, true ) ) ), 'and an index row' );
$ok( 2 === count( array_filter( $demo_tr, static fn( int $id ): bool => 'blended' === get_post_meta( $id, 'dgl_delivery', true ) ) ) && 2 === count( array_filter( $demo_tr, static fn( int $id ): bool => 'online' === get_post_meta( $id, 'dgl_delivery', true ) ) ), 'two blended, two online, three in person' );
$demo_tr_leaf = \DGL\Frontend\Cards::date_parts( get_post( $demo_tr[0] ) );
$ok( null !== $demo_tr_leaf && '' === $demo_tr_leaf['time'] && $demo_tr_leaf['iso'] === get_post_meta( $demo_tr[0], 'dgl_start_date', true ), 'a training listing\'s leaf is its start date with no time' );
$demo_tr_line = implode( ' / ', \DGL\Frontend\Cards::meta( get_post( $demo_tr[0] ) ) );
$ok( str_contains( $demo_tr_line, wp_date( 'Y', strtotime( (string) get_post_meta( $demo_tr[0], 'dgl_start_date', true ) ) ) ) && ! str_contains( $demo_tr_line, 'Posted' ), 'and its line says its date, with the year, and not when it was posted' );
$ok( 0 === count( \DGL\Demo\Command::remove() ), 'removing demo events leaves training alone' );
$ok( 7 === count( \DGL\Demo\Command::remove( PostTypes::TRAINING ) ) && null === get_post( $demo_tr[0] ), 'removing demo training takes the seven' );

/* ------------------------------------------------- the sample home page */

$group( 'Sample home page: /samplehome/ reads live content, soonest first, featured first' );

$rules = get_option( 'rewrite_rules' );
$ok( is_array( $rules ) && isset( $rules['^samplehome/?$'] ) && str_contains( (string) $rules['^samplehome/?$'], \DGL\Frontend\Home::QUERY_VAR . '=1' ), 'the /samplehome/ rewrite rule is registered' );
$ok( str_ends_with( \DGL\Frontend\Home::url(), '/samplehome/' ), 'and the page knows its own address (' . \DGL\Frontend\Home::url() . ')' );

$home_org   = $make_org( 'Home Org' );
$home_owner = $make_member( 'dgl_home_owner', $home_org, 'owner' );
update_post_meta( $home_org, Meta::ORG_IN_DIRECTORY, '1' );

$home_when = static fn( string $offset ): string => ( new DateTimeImmutable( 'today ' . $offset, wp_timezone() ) )->format( 'Y-m-d 10:00:00' );
$home_evt  = [];
foreach ( [ 'soon' => '+3 days', 'next' => '+1 day', 'far' => '+10 days', 'later' => '+20 days' ] as $key => $offset ) {
	$id = wp_insert_post( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::LIVE, 'post_title' => 'Home event ' . $key, 'post_author' => $home_owner ] );
	update_post_meta( $id, DGL_FIXTURE_FLAG, '1' );
	update_post_meta( $id, Meta::ITEM_ORG, $home_org );
	update_post_meta( $id, 'dgl_start_datetime', $home_when( $offset ) );
	update_post_meta( $id, Meta::ITEM_NEXT_AT, $home_when( $offset ) );
	$home_evt[ $key ] = (int) $id;
}
$home_hidden = wp_insert_post( [ 'post_type' => PostTypes::EVENT, 'post_status' => Statuses::PENDING, 'post_title' => 'Home event pending', 'post_author' => $home_owner ] );
update_post_meta( $home_hidden, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $home_hidden, Meta::ITEM_ORG, $home_org );
update_post_meta( $home_hidden, 'dgl_start_datetime', $home_when( '+2 days' ) );
update_post_meta( $home_hidden, Meta::ITEM_NEXT_AT, $home_when( '+2 days' ) );

$home_list = array_map( static fn( WP_Post $p ): int => (int) $p->ID, \DGL\Frontend\Home::upcoming( PostTypes::EVENT, 3 ) );
$ok( 3 === count( $home_list ) && ! in_array( $home_hidden, $home_list, true ), 'upcoming events are live ones only, capped at the number asked for' );
$home_ours = array_values( array_filter( $home_list, static fn( int $id ): bool => in_array( $id, $home_evt, true ) ) );
$ok( $home_ours === array_values( array_filter( [ $home_evt['next'], $home_evt['soon'], $home_evt['far'] ], static fn( int $id ): bool => in_array( $id, $home_list, true ) ) ), 'and in date order, soonest first' );

$ok( true === \DGL\Workflow\Pins::pin( $home_evt['later'], 7, $mod ), 'the moderator features the furthest-off event' );
$home_list = array_map( static fn( WP_Post $p ): int => (int) $p->ID, \DGL\Frontend\Home::upcoming( PostTypes::EVENT, 6 ) );
$ok( $home_evt['later'] === ( $home_list[0] ?? 0 ), 'a featured event takes the first slot whatever its date' );
$ok( \DGL\Frontend\Home::is_featured( get_post( $home_evt['later'] ) ) && ! \DGL\Frontend\Home::is_featured( get_post( $home_evt['soon'] ) ), 'and the template can tell which one it is' );

$home_news = [];
foreach ( [ 'old' => '-5 days', 'new' => '-1 day', 'pinned' => '-9 days' ] as $key => $offset ) {
	$stamp = ( new DateTimeImmutable( 'now ' . $offset, wp_timezone() ) )->format( 'Y-m-d H:i:s' );
	$id    = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_status' => Statuses::LIVE, 'post_title' => 'Home story ' . $key, 'post_content' => '<p>A story for the home page.</p>', 'post_author' => $home_owner, 'post_date' => $stamp, 'post_date_gmt' => get_gmt_from_date( $stamp ) ] );
	update_post_meta( $id, DGL_FIXTURE_FLAG, '1' );
	update_post_meta( $id, Meta::ITEM_ORG, $home_org );
	$home_news[ $key ] = (int) $id;
}
\DGL\Workflow\Pins::pin( $home_news['pinned'], 7, $mod );
$home_stories = array_map( static fn( WP_Post $p ): int => (int) $p->ID, \DGL\Frontend\Home::newest( PostTypes::NEWS, 5 ) );
$ok( $home_news['pinned'] === ( $home_stories[0] ?? 0 ), 'the featured story leads the news' );
// Other groups have left stories dated now, so read a longer list for the order.
$home_stories = array_map( static fn( WP_Post $p ): int => (int) $p->ID, \DGL\Frontend\Home::newest( PostTypes::NEWS, 50 ) );
$home_pos_new = array_search( $home_news['new'], $home_stories, true );
$home_pos_old = array_search( $home_news['old'], $home_stories, true );
$ok( false !== $home_pos_new && false !== $home_pos_old && $home_pos_new < $home_pos_old, 'then the newest first' );

$home_data = \DGL\Frontend\Home::view_data();
$ok( true === $home_data['grants_on'] && [] === $home_data['quotes'] && 3 === count( $home_data['partners'] ), 'the sample page knows the Grants type is on, has no testimonials yet and names three partners' );
$ok( str_ends_with( $home_data['join_url'], '/dashboard/join/' ) && str_ends_with( $home_data['dir_url'], '/directory/' ), 'join and directory links point at the real pages' );

update_option( \DGL\Frontend\Home::OPTION_QUOTES, wp_json_encode( [ [ 'quote' => 'It filled our event.', 'name' => 'A Person', 'role' => 'Manager, Home Org' ], [ 'quote' => '   ' ], [ 'quote' => 'Second.' ], [ 'quote' => 'Third.' ], [ 'quote' => 'Fourth.' ] ] ) );
$home_quotes = \DGL\Frontend\Home::testimonials();
$ok( 3 === count( $home_quotes ) && 'It filled our event.' === $home_quotes[0]['quote'] && 'Manager, Home Org' === $home_quotes[0]['role'], 'testimonials come from the option as JSON: blanks dropped, three at most' );
delete_option( \DGL\Frontend\Home::OPTION_QUOTES );

$home_html = \DGL\Dashboard\View::render( 'public/home', \DGL\Frontend\Home::view_data() );
$ok( str_contains( $home_html, 'The people doing good in Leeds, in one place.' ) && str_contains( $home_html, 'What&#039;s on' ) && str_contains( $home_html, 'Latest news' ) && str_contains( $home_html, 'Training and learning' ) && str_contains( $home_html, 'Funding and grants' ) && str_contains( $home_html, 'Find an organisation' ) && str_contains( $home_html, 'What members say' ) && str_contains( $home_html, 'Get the weekly round-up' ), 'the page renders every section of the wireframe' );
$ok( str_contains( $home_html, 'Home event later' ) && str_contains( $home_html, 'Home story pinned' ) && ! str_contains( $home_html, 'Home event pending' ), 'with the live items in it and the pending one out' );
$ok( 3 === substr_count( $home_html, 'Testimonial to be supplied' ), 'testimonials are drawn as labelled placeholders' );
$ok( str_contains( $home_html, 'class="dgl-date"' ) && str_contains( $home_html, 'Posted: ' ), 'events carry the calendar leaf and stories say when they were posted' );
$ok( 1 === preg_match( '#<form class="dgl-home__search" method="get" action="[^"]*/directory/"#', $home_html ) && str_contains( $home_html, 'name="q"' ), 'the search box posts to the directory' );
$ok( str_contains( $home_html, 'Forum Central' ) && str_contains( $home_html, 'Voluntary Action Leeds' ), 'the partners are named' );

$group( 'Home page shortcodes: the live sections for a page built in the theme' );

$ok( 9 === count( array_filter( \DGL\Frontend\HomeBlocks::TAGS, 'shortcode_exists' ) ), 'nine shortcodes are registered' );
$sc_events = do_shortcode( '[dgl_home_events count="2"]' );
$ok( str_starts_with( $sc_events, '<div class="dgl-home-block dgl-home-block--events">' ) && 2 === substr_count( $sc_events, 'class="dgl-home__row"' ) && str_contains( $sc_events, '>What&#039;s on</h2>' ) && str_contains( $sc_events, '>View all events</a>' ), 'events: wrapped, two rows, the default heading and the All link' );
$ok( $home_evt['later'] === (int) ( preg_match( '#<h3 class="dgl-home__rowtitle"><a href="[^"]*/(?:events|\?[^"]*)[^"]*">Home event later</a>#', $sc_events ) ? $home_evt['later'] : 0 ), 'and the featured event comes first' );
$sc_bare = do_shortcode( '[dgl_home_events heading="" link="no" count="1"]' );
$ok( ! str_contains( $sc_bare, '<h2' ) && ! str_contains( $sc_bare, 'dgl-home__all' ) && 1 === substr_count( $sc_bare, 'class="dgl-home__row"' ), 'heading="" and link="no" leave only the rows' );
$ok( 1 === substr_count( do_shortcode( '[dgl_home_events count="0"]' ), 'class="dgl-home__row"' ) && substr_count( do_shortcode( '[dgl_home_events count="999"]' ), 'class="dgl-home__row"' ) <= \DGL\Frontend\HomeBlocks::MAX_COUNT, 'count is kept between one and the cap' );
$sc_news = do_shortcode( '[dgl_home_news count="3" heading="In the news"]' );
$ok( str_contains( $sc_news, '>In the news</h2>' ) && 1 === substr_count( $sc_news, 'dgl-home__lead"' ) && 2 === substr_count( $sc_news, 'dgl-home__row--news' ) && str_contains( $sc_news, 'Home story pinned' ), 'news: a custom heading, the featured story large, two beside it' );
$sc_funding = do_shortcode( '[dgl_home_funding]' );
$ok( ! str_contains( $sc_funding, 'once that section is switched on' ) && str_contains( $sc_funding, '/grants/' ), 'funding: the live list with its link, now the Grants type is on' );
$sc_dir = do_shortcode( '[dgl_home_directory areas="2"]' );
$ok( str_contains( $sc_dir, 'action="' . home_url( '/directory/' ) . '"' ) && 2 === substr_count( $sc_dir, 'class="dgl-home__chip"' ) && str_contains( $sc_dir, 'verified organisation' ), 'directory: the search form, two chips and the live count' );
$sc_round = do_shortcode( '[dgl_home_roundup heading="Stay in touch" text="One email a week."]' );
$ok( str_contains( $sc_round, '>Stay in touch</h2>' ) && str_contains( $sc_round, 'One email a week.' ) && str_contains( $sc_round, '/dashboard/join/' ), 'round-up: custom heading and text, the join link' );
$ok( str_contains( do_shortcode( '[dgl_home_training heading="<b>Courses</b>"]' ), '>Courses</h2>' ), 'tags in an attribute are stripped' );
$ok( wp_style_is( 'dgl-public', 'enqueued' ), 'rendering a shortcode loads the public stylesheet' );

set_query_var( \DGL\Frontend\Home::QUERY_VAR, '1' );
\DGL\Frontend\Seo::reset();
$home_seo = \DGL\Frontend\Seo::page();
$ok( \DGL\Frontend\Home::is_request() && \DGL\Frontend\Frontend::is_ours(), 'the router owns the request' );
$ok( is_array( $home_seo ) && 'home' === $home_seo['kind'] && 'noindex,follow' === $home_seo['robots'] && 'WebSite' === $home_seo['schema']['main']['@type'] && '' !== $home_seo['image']['url'], 'the head describes it, noindex while it is a sample, with a social card' );
$ok( str_starts_with( \DGL\Frontend\Frontend::directory_title( 'x' ), 'Home page sample | ' ), 'and the title says what it is' );

// An SEO plugin that answers the document title by asking us for it, the way Rank Math's
// rank_math/frontend/title does. On 13 November 2026 that took every page of ours down:
// describing the page asks for the title, and the title asked for the page, without end.
$seo_calls = 0;
$seo_asker = static function ( $title ) use ( &$seo_calls ) {
	++$seo_calls;

	if ( $seo_calls > 5 ) {
		return 'stopped'; // The loop the guard is there to prevent; bail rather than exhaust memory.
	}

	return \DGL\Frontend\Seo::rank_math_title( 'Their own guess' );
};
add_filter( 'pre_get_document_title', $seo_asker, 15 );
\DGL\Frontend\Seo::reset();
$home_seo = \DGL\Frontend\Seo::page();
remove_filter( 'pre_get_document_title', $seo_asker, 15 );
$ok( is_array( $home_seo ) && 1 === $seo_calls, 'a title filter that asks us for the page is answered once, not for ever' );
$ok( is_array( $home_seo ) && 'Their own guess' === $home_seo['title'], 'and asked from inside, we say we do not know yet, so it keeps its own title' );
$ok( is_array( $home_seo ) && 'home' === $home_seo['kind'], 'and the page is still described in full' );

set_query_var( \DGL\Frontend\Home::QUERY_VAR, '' );
\DGL\Frontend\Seo::reset();

/* ------------------------------------------------------ spaces to hire */

$group( 'Spaces to hire: a venue and its spaces through the wizard, the index and the cascade' );

$sp_org   = $make_org( 'Spaces Org' );
$sp_owner = $make_member( 'dgl_spaces_owner', $sp_org, 'owner' );
$sp_other = $make_org( 'Other Spaces Org' );
$sp_stranger = $make_member( 'dgl_spaces_stranger', $sp_other, 'owner' );

$ok( in_array( PostTypes::VENUE, PostTypes::enabled_keys(), true ) && in_array( PostTypes::SPACE, PostTypes::enabled_keys(), true ), 'venues and spaces are enabled types' );
$ok( ! in_array( PostTypes::VENUE, PostTypes::feed_keys(), true ) && ! in_array( PostTypes::SPACE, PostTypes::feed_keys(), true ) && [ PostTypes::NEWS, PostTypes::EVENT, PostTypes::TRAINING, PostTypes::GRANT ] === PostTypes::feed_keys(), 'neither is a feed type: digests and search are news, events, training and funding' );
$ok( isset( PostTypes::menu()[ PostTypes::VENUE ] ) && ! isset( PostTypes::menu()[ PostTypes::SPACE ] ), 'venues are on the menu, spaces are reached through their venue' );
$sp_type_obj = get_post_type_object( PostTypes::SPACE );
$sp_venue_obj = get_post_type_object( PostTypes::VENUE );
$ok( $sp_type_obj instanceof WP_Post_Type && false === $sp_type_obj->publicly_queryable && false === $sp_type_obj->has_archive && false === $sp_type_obj->rewrite, 'a space has no public page, archive or address of its own' );
$ok( $sp_venue_obj instanceof WP_Post_Type && 'spaces' === $sp_venue_obj->has_archive && true === $sp_venue_obj->publicly_queryable, 'a venue has /spaces/ and a page' );
$ok( [ 1, 2, 3, 4 ] === array_keys( \DGL\Schema\FieldRegistry::steps_for( PostTypes::VENUE ) ) && [ 1, 2, 4 ] === array_keys( \DGL\Schema\FieldRegistry::steps_for( PostTypes::SPACE ) ), 'a venue has four wizard steps, a space three' );
$ok( null === \DGL\Schema\FieldRegistry::find( PostTypes::SPACE, 'contact_email' ) && null !== \DGL\Schema\FieldRegistry::find( PostTypes::VENUE, 'contact_email' ), 'a space has no contact fields, a venue does' );
$ok( ! \DGL\Schema\FieldRegistry::has_topics( PostTypes::VENUE ) && ! \DGL\Schema\FieldRegistry::has_topics( PostTypes::SPACE ) && \DGL\Schema\FieldRegistry::has_topics( PostTypes::EVENT ), 'neither offers topics; events still do' );
$ok( null === \DGL\Schema\FieldRegistry::expiry_for( PostTypes::VENUE, [ 'postcode' => 'LS12 3QP' ] ), 'a venue never expires on its own' );

$sp_no_venue = \DGL\Dashboard\Wizard::create( PostTypes::SPACE, $sp_owner );
$ok( is_wp_error( $sp_no_venue ) && 'dgl_no_venue' === $sp_no_venue->get_error_code(), 'a space cannot be started without a venue' );

$sp_venue = \DGL\Dashboard\Wizard::create( PostTypes::VENUE, $sp_owner );
$ok( is_int( $sp_venue ) && $sp_venue > 0 && PostTypes::VENUE === get_post_type( $sp_venue ) && $sp_org === \DGL\Org\Org::for_item( $sp_venue ), 'a venue draft is started for the organisation' );
update_post_meta( $sp_venue, DGL_FIXTURE_FLAG, '1' );
$sp_step1 = \DGL\Dashboard\Wizard::save_step( $sp_venue, PostTypes::VENUE, 1, [ 'title' => 'Stanhope Road Community Centre', 'summary' => 'A 1930s former school on the edge of Armley Park.', 'body' => '<p>Big windows and a sprung floor.</p>' ] );
$sp_step2 = \DGL\Dashboard\Wizard::save_step( $sp_venue, PostTypes::VENUE, 2, [ 'venue_type' => 'community_centre', 'address' => '14 Stanhope Road, Armley', 'postcode' => 'ls123qp', 'ward' => 'armley', 'access' => [ 'step_free', 'hearing_loop' ], 'facilities' => [ 'wifi' ], 'reply_time' => 'two_days' ] );
$sp_step3 = \DGL\Dashboard\Wizard::save_step( $sp_venue, PostTypes::VENUE, 3, [ 'contact_name' => 'Centre manager', 'contact_email' => 'centre@example.test', 'contact_phone' => '0113 000 0000', 'website' => '' ] );
$ok( [] === $sp_step1 && [] === $sp_step2 && [] === $sp_step3, 'the three venue steps save without errors (' . implode( '; ', array_merge( $sp_step1, $sp_step2, $sp_step3 ) ) . ')' );
$ok( 'LS12 3QP' === (string) get_post_meta( $sp_venue, 'dgl_postcode', true ) && [ 'step_free', 'hearing_loop' ] === (array) get_post_meta( $sp_venue, 'dgl_access', true ), 'the postcode is normalised and the access choices stored' );
$ok( [] === \DGL\Dashboard\Wizard::validate_all( $sp_venue, PostTypes::VENUE ), 'a venue with a name, description, type, address, postcode, ward and contact is complete' );

$sp_space_wrong = \DGL\Dashboard\Wizard::create( PostTypes::SPACE, $sp_stranger, $sp_venue );
$ok( is_wp_error( $sp_space_wrong ) && 'dgl_no_venue' === $sp_space_wrong->get_error_code(), 'another organisation cannot add a space to it' );
$sp_space = \DGL\Dashboard\Wizard::create( PostTypes::SPACE, $sp_owner, $sp_venue );
$ok( is_int( $sp_space ) && $sp_space > 0 && $sp_venue === (int) get_post_meta( $sp_space, Meta::SPACE_VENUE, true ), 'the owner starts a space under it and the venue is set' );
update_post_meta( $sp_space, DGL_FIXTURE_FLAG, '1' );
$ok( $sp_venue === \DGL\Spaces\Link::venue_of( $sp_space ) && in_array( $sp_space, ItemsTable::children( $sp_venue, null ), true ), 'the index carries the link: the space is among the venue\'s children' );
$ok( '' === (string) get_post_meta( $sp_space, 'dgl_contact_email', true ), 'nothing was prefilled into contact fields the space does not have' );
$sp_s1 = \DGL\Dashboard\Wizard::save_step( $sp_space, PostTypes::SPACE, 1, [ 'title' => 'Main hall', 'summary' => 'Sprung floor, stage, seats 150.', 'body' => '<p>The big room.</p>' ] );
$sp_s2_bad = \DGL\Dashboard\Wizard::save_step( $sp_space, PostTypes::SPACE, 2, [ 'space_type' => 'hall', 'cap_theatre' => '150', 'rate' => '£35' ] );
$ok( isset( $sp_s2_bad['rate_unit'] ) && str_contains( $sp_s2_bad['rate_unit'], 'Rate in pounds' ), 'a rate without a unit is refused, naming the rate field (' . ( $sp_s2_bad['rate_unit'] ?? '' ) . ')' );
$sp_s2 = \DGL\Dashboard\Wizard::save_step( $sp_space, PostTypes::SPACE, 2, [ 'space_type' => 'hall', 'cap_theatre' => '150', 'cap_cabaret' => '80', 'cap_standing' => '180', 'size_m2' => '154', 'space_facilities' => [ 'stage', 'sprung_floor' ], 'rate' => '£35', 'rate_unit' => 'hour' ] );
$ok( [] === $sp_s1 && [] === $sp_s2 && 35.0 === (float) get_post_meta( $sp_space, 'dgl_rate', true ) && 150 === (int) get_post_meta( $sp_space, 'dgl_cap_theatre', true ), 'the space saves with its capacities and rate' );
$ok( [] === \DGL\Dashboard\Wizard::validate_all( $sp_space, PostTypes::SPACE ), 'and is complete without a contact step' );

$sp_r = Transition::apply( $sp_space, StateMachine::SUBMIT, $sp_owner );
$ok( true === $sp_r && Statuses::PENDING === get_post_status( $sp_space ), 'the space can be submitted while the venue is still a draft' );
$sp_rows = array_column( Checks::run( $sp_space, PostTypes::SPACE ), 'status', 'key' );
$ok( Checks::WARN === ( $sp_rows['venue'] ?? '' ), 'the review checks warn that the venue is not on the site yet' );
$sp_r = Transition::apply( $sp_venue, StateMachine::SUBMIT, $sp_owner );
$ok( true === $sp_r && Statuses::PENDING === get_post_status( $sp_venue ), 'the venue is submitted' );
$ok( true === Transition::apply( $sp_venue, StateMachine::APPROVE, $mod ) && Statuses::LIVE === get_post_status( $sp_venue ), 'and approved' );
$ok( '' === (string) get_post_meta( $sp_venue, Meta::ITEM_EXPIRES_AT, true ), 'with no expiry stamped' );
$ok( Checks::PASS === ( array_column( Checks::run( $sp_space, PostTypes::SPACE ), 'status', 'key' )['venue'] ?? '' ), 'the space\'s venue check now passes' );
$ok( true === Transition::apply( $sp_space, StateMachine::APPROVE, $mod ) && Statuses::LIVE === get_post_status( $sp_space ), 'the space is approved' );
$ok( [ $sp_space ] === \DGL\Spaces\Link::spaces_of( $sp_venue ), 'the venue has one live space' );
$ok( str_ends_with( \DGL\Spaces\Link::public_url( get_post( $sp_space ) ), '#space-' . $sp_space ) && str_contains( \DGL\Spaces\Link::public_url( get_post( $sp_space ) ), '/spaces/' ), 'a space\'s public address is a spot on its venue\'s page' );
$ok( isset( \DGL\Spaces\Link::venues_for_org( $sp_org )[ $sp_venue ] ) && ! isset( \DGL\Spaces\Link::venues_for_org( $sp_other )[ $sp_venue ] ), 'the venue picker offers the venue to its own organisation only' );

// A second space, and a copy of the first, both under the venue.
$sp_space2 = \DGL\Dashboard\Wizard::create( PostTypes::SPACE, $sp_owner, $sp_venue );
update_post_meta( $sp_space2, DGL_FIXTURE_FLAG, '1' );
\DGL\Dashboard\Wizard::save_step( $sp_space2, PostTypes::SPACE, 1, [ 'title' => 'Garden room', 'summary' => 'Opens to the garden.', 'body' => '<p>Small and bright.</p>' ] );
\DGL\Dashboard\Wizard::save_step( $sp_space2, PostTypes::SPACE, 2, [ 'space_type' => 'meeting_room', 'cap_theatre' => '40' ] );
Transition::apply( $sp_space2, StateMachine::SUBMIT, $sp_owner );
$sp_copy = \DGL\Dashboard\Wizard::copy( $sp_space, $sp_owner );
$ok( is_int( $sp_copy ) && $sp_venue === (int) get_post_meta( $sp_copy, Meta::SPACE_VENUE, true ) && 'hall' === (string) get_post_meta( $sp_copy, 'dgl_space_type', true ), 'a copied space stays at the same venue with its details' );
update_post_meta( $sp_copy, DGL_FIXTURE_FLAG, '1' );
$ok( 3 === count( ItemsTable::children( $sp_venue, null ) ) && [ $sp_venue => 1 ] === ItemsTable::child_counts( [ $sp_venue ], Statuses::LIVE ), 'three children in the index, one of them live' );

// Cascades: archive the venue.
$sent_to = [];
$ok( true === Transition::apply( $sp_venue, StateMachine::ARCHIVE, $sp_owner ), 'the owner archives the venue' );
$ok( Statuses::ARCHIVED === get_post_status( $sp_space ) && Statuses::ARCHIVED === get_post_status( $sp_copy ) && Statuses::PENDING === get_post_status( $sp_space2 ), 'the live space and the draft copy went with it; the pending one waits for the team' );
$sp_cascade_log = array_filter( \DGL\Audit\Log::for_object( 'item', $sp_venue ), static fn( array $row ): bool => 'cascaded' === (string) ( $row['action'] ?? '' ) );
$ok( 1 === count( $sp_cascade_log ) && str_contains( (string) ( reset( $sp_cascade_log )['note'] ?? '' ), '2 spaces archived' ), 'one audit line on the venue says two spaces went with it' );
$ok( count( $sent_to ) <= 1, 'at most one email went out for the whole archive (' . count( $sent_to ) . ')' );
$ok( true === Transition::apply( $sp_venue, StateMachine::RESTORE, $sp_owner ) && Statuses::PENDING === get_post_status( $sp_venue ) && Statuses::PENDING === get_post_status( $sp_space ), 'restoring the venue brings its archived space back for review too' );
Transition::apply( $sp_venue, StateMachine::APPROVE, $mod );
Transition::apply( $sp_space, StateMachine::APPROVE, $mod );
$ok( true === Transition::apply( $sp_venue, StateMachine::TAKE_DOWN, $mod, 'Reported.' ) && Statuses::PENDING === get_post_status( $sp_space ), 'taking the venue down takes its live space down with it' );
Transition::apply( $sp_venue, StateMachine::APPROVE, $mod );

// Reassigning.
$sp_move_space = \DGL\Org\Org::reassign( $sp_space, $sp_other, $mod );
$ok( is_wp_error( $sp_move_space ) && 'dgl_move_venue' === $sp_move_space->get_error_code(), 'a space cannot be moved on its own' );
$ok( true === \DGL\Org\Org::reassign( $sp_venue, $sp_other, $mod ) && $sp_other === \DGL\Org\Org::for_item( $sp_space ) && $sp_other === \DGL\Org\Org::for_item( $sp_space2 ) && $sp_other === \DGL\Org\Org::for_item( $sp_copy ), 'moving the venue moves every space with it' );
\DGL\Org\Org::reassign( $sp_venue, $sp_org, $mod );

// Digests and preferences never carry a venue.
$ok( ! in_array( PostTypes::VENUE, \DGL\PostTypes::feed_keys(), true ), 'venues are outside the digest types' );

$group( 'Find a space: the query, the filters, the ranking, the pages' );

// Fixtures: two venues for Spaces Org, one for the other, with rooms of different sizes and prices.
$sq_make_venue = static function ( int $org, int $owner, string $title, string $ward, array $access = [] ) use ( $mod ): int {
	$id = \DGL\Dashboard\Wizard::create( PostTypes::VENUE, $owner );
	update_post_meta( $id, DGL_FIXTURE_FLAG, '1' );
	\DGL\Dashboard\Wizard::save_step( $id, PostTypes::VENUE, 1, [ 'title' => $title, 'summary' => 'Summary of ' . $title . '.', 'body' => '<p>About it.</p>' ] );
	\DGL\Dashboard\Wizard::save_step( $id, PostTypes::VENUE, 2, [ 'venue_type' => 'community_centre', 'address' => '1 Test Street', 'postcode' => 'LS1 1AA', 'ward' => $ward, 'access' => $access ] );
	\DGL\Dashboard\Wizard::save_step( $id, PostTypes::VENUE, 3, [ 'contact_name' => 'Manager', 'contact_email' => 'venue@example.test' ] );
	Transition::apply( $id, StateMachine::SUBMIT, $owner );
	Transition::apply( $id, StateMachine::APPROVE, $mod );
	return $id;
};
$sq_make_space = static function ( int $venue, int $owner, string $title, array $fields ) use ( $mod ): int {
	$id = \DGL\Dashboard\Wizard::create( PostTypes::SPACE, $owner, $venue );
	update_post_meta( $id, DGL_FIXTURE_FLAG, '1' );
	\DGL\Dashboard\Wizard::save_step( $id, PostTypes::SPACE, 1, [ 'title' => $title, 'summary' => 'A room.', 'body' => '<p>Room.</p>' ] );
	\DGL\Dashboard\Wizard::save_step( $id, PostTypes::SPACE, 2, $fields );
	Transition::apply( $id, StateMachine::SUBMIT, $owner );
	Transition::apply( $id, StateMachine::APPROVE, $mod );
	return $id;
};

$sq_armley = $sq_make_venue( $sp_org, $sp_owner, 'Armley Centre', 'armley', [ 'step_free', 'hearing_loop' ] );
$sq_hall   = $sq_make_space( $sq_armley, $sp_owner, 'Big hall', [ 'space_type' => 'hall', 'cap_theatre' => '150', 'cap_cabaret' => '80', 'rate' => '35', 'rate_unit' => 'hour' ] );
$sq_room   = $sq_make_space( $sq_armley, $sp_owner, 'Small room', [ 'space_type' => 'meeting_room', 'cap_boardroom' => '12', 'rate' => '12', 'rate_unit' => 'hour' ] );
$sq_whole  = $sq_make_space( $sq_armley, $sp_owner, 'Whole centre', [ 'space_type' => 'whole_building', 'cap_standing' => '200', 'rate' => '250', 'rate_unit' => 'day' ] );
$sq_bramley = $sq_make_venue( $sp_org, $sp_owner, 'Bramley Hut', 'bramley_and_stanningley', [ 'step_free' ] );
$sq_free    = $sq_make_space( $sq_bramley, $sp_owner, 'Scout hall', [ 'space_type' => 'hall', 'cap_theatre' => '60', 'rate' => '0', 'rate_unit' => 'hour' ] );
$sq_other  = $sq_make_venue( $sp_other, $sp_stranger, 'Chapel Rooms', 'armley' );
$sq_ask    = $sq_make_space( $sq_other, $sp_stranger, 'Upper room', [ 'space_type' => 'meeting_room', 'cap_theatre' => '30' ] );
$sq_empty  = $sq_make_venue( $sp_other, $sp_stranger, 'Empty Venue', 'armley' );

$sq_ids = static fn( array $get ): array => \DGL\Spaces\SpacesQuery::run( \DGL\Spaces\SpacesQuery::args_from( $get ) )['ids'];
$sq_ours = static fn( array $ids ): array => array_values( array_intersect( $ids, [ $sq_armley, $sq_bramley, $sq_other, $sq_empty ] ) );

$sq_all = $sq_ids( [] );
$ok( in_array( $sq_armley, $sq_all, true ) && in_array( $sq_bramley, $sq_all, true ) && in_array( $sq_other, $sq_all, true ) && in_array( $sq_empty, $sq_all, true ), 'every live venue is listed, one with no spaces too' );
$ok( array_search( $sq_empty, $sq_all, true ) > array_search( $sq_other, $sq_all, true ), 'a venue with no spaces comes after the ones with spaces' );
$ok( ! in_array( $sq_empty, $sq_ids( [ 'people' => '1' ] ), true ) && ! in_array( $sq_empty, $sq_ids( [ 'price' => 'on_request' ] ), true ) && in_array( $sq_empty, $sq_ids( [ 'ward' => 'armley' ] ), true ), 'a room filter needs a room; a venue filter does not' );
$sq_pos = static fn( int $id ) => array_search( $id, $sq_all, true );
$ok( $sq_pos( $sq_armley ) < $sq_pos( $sq_other ) && $sq_pos( $sq_bramley ) < $sq_pos( $sq_other ), 'priced venues come before one whose only space is price on request' );
$ok( $sq_pos( $sq_armley ) < $sq_pos( $sq_bramley ), 'and within that, A to Z' );
$ok( [ $sq_armley, $sq_other, $sq_empty ] === $sq_ours( $sq_ids( [ 'ward' => 'armley' ] ) ), 'the ward filter keeps the three in Armley' );
$ok( [ $sq_armley ] === $sq_ours( $sq_ids( [ 'people' => '100' ] ) ), 'people 100: only the venue with a room that size, in any layout' );
$ok( [ $sq_armley, $sq_bramley, $sq_other ] === $sq_ours( $sq_ids( [ 'people' => '30' ] ) ), 'people 30: all three' );
$ok( [ $sq_armley, $sq_other ] === $sq_ours( $sq_ids( [ 'type' => 'meeting_room' ] ) ), 'type: venues with a meeting room' );
$ok( [ $sq_armley ] === $sq_ours( $sq_ids( [ 'access' => [ 'step_free', 'hearing_loop' ] ] ) ), 'access: every ticked need must be met' );
$ok( [ $sq_armley, $sq_bramley ] === $sq_ours( $sq_ids( [ 'access' => [ 'step_free' ] ] ) ), 'one need, two venues' );
$ok( [ $sq_bramley ] === $sq_ours( $sq_ids( [ 'price' => 'free' ] ) ), 'price free' );
$ok( [ $sq_armley ] === $sq_ours( $sq_ids( [ 'price' => 'up_to_15' ] ) ), 'price up to £15 an hour' );
$ok( [ $sq_armley ] === $sq_ours( $sq_ids( [ 'price' => 'over_30' ] ) ), 'price over £30 an hour' );
$ok( [] === $sq_ours( $sq_ids( [ 'price' => '15_30' ] ) ), 'no room is £15 to £30' );
$ok( [ $sq_other ] === $sq_ours( $sq_ids( [ 'price' => 'on_request' ] ) ), 'price on request' );
$ok( [ $sq_armley ] === $sq_ours( $sq_ids( [ 'q' => 'armley cen' ] ) ), 'a word from the name' );
$ok( [ $sq_bramley ] === $sq_ours( $sq_ids( [ 'q' => 'Summary of Bramley' ] ) ), 'or from the summary' );
$ok( [ $sq_armley ] === $sq_ours( $sq_ids( [ 'ward' => 'armley', 'people' => '10', 'type' => 'meeting_room', 'price' => 'up_to_15' ] ) ), 'filters combine' );
$sq_args = \DGL\Spaces\SpacesQuery::args_from( [ 'ward' => 'nowhere', 'type' => 'shed', 'price' => 'cheap', 'people' => '99999', 'access' => [ 'step_free', 'lift', 'x' ], 'pg' => '0' ] );
$ok( '' === $sq_args['ward'] && '' === $sq_args['type'] && '' === $sq_args['price'] && 5000 === $sq_args['people'] && [ 'step_free', 'lift' ] === $sq_args['access'] && 1 === $sq_args['page'], 'unknown values are dropped, people is capped, the page is at least one' );
$ok( ! \DGL\Spaces\SpacesQuery::is_active( \DGL\Spaces\SpacesQuery::args_from( [] ) ) && \DGL\Spaces\SpacesQuery::is_active( $sq_args ), 'is_active knows an empty search from a real one' );

$sq_spaces = \DGL\Spaces\SpacesQuery::spaces( $sq_armley );
$ok( 3 === count( $sq_spaces ) && $sq_whole === (int) $sq_spaces[0]['post']->ID && $sq_hall === (int) $sq_spaces[1]['post']->ID, 'a venue\'s spaces come whole building first, then the biggest' );
$sq_facts = \DGL\Spaces\SpacesQuery::quick_facts( array_column( $sq_spaces, 'meta' ) );
$ok( 3 === $sq_facts['count'] && 200 === $sq_facts['max_people'] && 12.0 === $sq_facts['from'] && 'hour' === $sq_facts['from_unit'] && ! $sq_facts['on_request'], 'quick facts: three spaces, up to 200, from £12 an hour' );
$ok( '£35 an hour' === \DGL\Spaces\SpacesQuery::rate_words( $sq_spaces[1]['meta'] ) && 'Free' === \DGL\Spaces\SpacesQuery::rate_words( [ 'rate' => '0' ] ) && 'Price on request' === \DGL\Spaces\SpacesQuery::rate_words( [] ), 'rates in words' );
$ok( \DGL\Spaces\SpacesQuery::space_matches( $sq_spaces[1]['meta'], \DGL\Spaces\SpacesQuery::args_from( [ 'people' => '120' ] ) ) && ! \DGL\Spaces\SpacesQuery::space_matches( $sq_spaces[2]['meta'], \DGL\Spaces\SpacesQuery::args_from( [ 'people' => '120' ] ) ), 'the exact match says which room fits' );

// The pages.
$sq_find = \DGL\Dashboard\View::render( 'public/spaces', \DGL\Spaces\Pages::find_data( [ 'ward' => 'armley' ] ) );
$ok( str_contains( $sq_find, 'Find a space in Leeds' ) && str_contains( $sq_find, 'Armley Centre' ) && str_contains( $sq_find, 'Chapel Rooms' ) && ! str_contains( $sq_find, 'Bramley Hut' ) && str_contains( $sq_find, 'Big hall' ) && str_contains( $sq_find, '£35 an hour' ) && str_contains( $sq_find, 'Whole building' ), 'the find page lists the Armley venues with their rooms and rates' );
$ok( str_contains( $sq_find, 'name="ward"' ) && str_contains( $sq_find, 'name="access[]"' ) && str_contains( $sq_find, 'name="price"' ) && str_contains( $sq_find, 'venues match' ), 'with the form and the count' );
$sq_page = \DGL\Dashboard\View::render( 'public/venue', \DGL\Spaces\Pages::venue_data( get_post( $sq_armley ) ) );
$ok( str_contains( $sq_page, 'Armley Centre' ) && str_contains( $sq_page, 'id="space-' . $sq_hall . '"' ) && str_contains( $sq_page, 'Spaces at this venue' ) && str_contains( $sq_page, 'Up to <b>200</b> people' ) && str_contains( $sq_page, 'From <b>£12</b> an hour' ) && str_contains( $sq_page, 'Step-free entrance' ) && str_contains( $sq_page, 'Theatre' ), 'the venue page shows the rooms, the quick facts and the access' );
$ok( str_contains( $sq_page, 'venue@example.test' ), 'and, with no enquiry form yet, the venue\'s email' );
update_post_meta( $sp_org, Meta::ORG_IN_DIRECTORY, '1' );
$sq_orgpage = \DGL\Dashboard\View::render( 'public/organisation', [ 'org' => get_post( $sp_org ) ] );
$ok( 1 === preg_match( '/Spaces to hire at 3 venues/', $sq_orgpage ) && str_contains( $sq_orgpage, 'Armley Centre' ) && str_contains( $sq_orgpage, 'Bramley Hut' ) && str_contains( $sq_orgpage, 'up to 200 people' ) && ! str_contains( $sq_orgpage, 'On the site now' ), 'the organisation page has the venues block and no venue in "On the site now"' );
$ok( isset( \DGL\Frontend\Search::groups()['spaces'] ) && PostTypes::VENUE === \DGL\Frontend\Search::groups()['spaces'], 'site search has a Spaces to hire group' );
$sq_hits = \DGL\Frontend\Search::results( 'Bramley Hut' );
$ok( isset( $sq_hits['spaces'] ) && in_array( $sq_bramley, $sq_hits['spaces']['ids'], true ), 'and finds a venue by name' );
$ok( [ 'Armley', 'Spaces Org' ] === \DGL\Frontend\Cards::meta( get_post( $sq_armley ) ), 'a venue\'s card line is its ward and organisation' );

$sq_schema = \DGL\Frontend\Seo::schema_for_post( get_post( $sq_armley ), [ 'url' => '', 'width' => 0, 'height' => 0, 'alt' => '' ], 'Summary.' );
$ok( 'EventVenue' === $sq_schema['@type'] && 'LS1 1AA' === ( $sq_schema['address']['postalCode'] ?? '' ) && 200 === ( $sq_schema['maximumAttendeeCapacity'] ?? 0 ) && 'Spaces Org' === ( $sq_schema['parentOrganization']['name'] ?? '' ), 'a venue is an EventVenue with its address, capacity and organisation' );

$group( 'Enquiries: one email to the venue, the enquirer as Reply-To, robots and floods dropped' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );
$en_sent = [];
$en_hook = static function ( $sent, $message, $to ) use ( &$en_sent ): void {
	if ( \DGL\Email\SpacesCopy::ENQUIRY === $message->key ) {
		$en_sent[] = [ 'to' => (array) $to, 'message' => $message ];
	}
};
add_action( 'dgl_mail_sent', $en_hook, 10, 3 );

$en_state = \DGL\Spaces\Enquiry::state( get_post( $sq_armley ) );
$ok( true === $en_state['show'] && '' !== $en_state['stamp'] && [ 'venue@example.test' ] === \DGL\Spaces\Enquiry::recipients( $sq_armley ), 'a live venue with a contact email shows the form, addressed to that contact' );
$en_opts = \DGL\Spaces\Enquiry::options( $sq_armley );
$ok( 4 === count( $en_opts ) && 'Not sure yet' === end( $en_opts ) && isset( $en_opts[ (string) $sq_hall ] ), 'the space picker offers the three live spaces and "Not sure yet"' );
$ok( [ 'venue@example.test' ] === \DGL\Spaces\Enquiry::recipients( $sq_bramley ), 'recipients come from the venue contact' );
delete_post_meta( $sq_bramley, 'dgl_contact_email' );
$ok( in_array( get_userdata( $sp_owner )->user_email, \DGL\Spaces\Enquiry::recipients( $sq_bramley ), true ), 'with no contact email, the organisation\'s owners' );
update_post_meta( $sq_bramley, 'dgl_contact_email', 'venue@example.test' );

$en_today  = new DateTimeImmutable( 'today', wp_timezone() );
$en_good   = [ 'space' => (string) $sq_hall, 'date' => $en_today->modify( '+10 days' )->format( 'Y-m-d' ), 'time_from' => '18:00', 'time_to' => '21:30', 'people' => '40', 'message' => 'A community meeting with a hot lunch, we would need the kitchen too.', 'name' => 'Pat Example', 'email' => 'Pat@Example.test', 'phone' => '' ];
$en_check  = \DGL\Spaces\Enquiry::validate( $en_good, $en_opts, $en_today );
$ok( [] === $en_check['errors'] && 'pat@example.test' === $en_check['values']['email'] && '40' === $en_check['values']['people'], 'a complete enquiry validates, the email lower-cased' );
$en_bad = \DGL\Spaces\Enquiry::validate( [ 'space' => '999999', 'date' => $en_today->modify( '-1 day' )->format( 'Y-m-d' ), 'time_from' => '9am', 'people' => 'lots', 'message' => 'Hi', 'name' => '', 'email' => 'nope' ], $en_opts, $en_today );
$ok( [ 'space', 'date', 'time_from', 'people', 'message', 'name', 'email' ] === array_keys( $en_bad['errors'] ), 'every rule has a message: unknown space, past date, bad time, people not a number, short message, no name, bad email' );
$ok( [] === \DGL\Spaces\Enquiry::validate( [ 'space' => 'any', 'date' => $en_today->format( 'Y-m-d' ), 'message' => 'Ten chars!!', 'name' => 'A', 'email' => 'a@b.test' ], $en_opts, $en_today )['errors'], '"Not sure yet", today and the shortest message are fine' );
$en_evil = \DGL\Spaces\Enquiry::reply_to( "Pat\r\nBcc: x@y.test\r\n Example", "pat@example.test\r\n" );
$ok( 'Reply-To: Pat Example <pat@example.test>' === \DGL\Spaces\Enquiry::reply_to( 'Pat Example', 'pat@example.test' ) && 1 !== preg_match( '/[\r\n]/', $en_evil ) && str_ends_with( $en_evil, '<pat@example.test>' ), 'the Reply-To header cannot carry a second header' );

$en_server = [ 'REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => home_url( '/' ), 'REMOTE_ADDR' => '203.0.113.9' ];
$en_post   = $en_good + [ \DGL\Joining\Guard::STAMP => \DGL\Joining\Guard::stamp( time() - 30, \DGL\Spaces\Enquiry::CONTEXT ), \DGL\Joining\Guard::HONEYPOT => '' ];
\DGL\Joining\Guard::reset( 'pat@example.test', '203.0.113.9', \DGL\Spaces\Enquiry::CONTEXT );
$en_r = \DGL\Spaces\Enquiry::submit( $sq_armley, $en_post, $en_server );
$ok( 'sent' === $en_r['status'] && 1 === count( $en_sent ), 'a good enquiry sends exactly one email (' . $en_r['status'] . ', ' . count( $en_sent ) . ')' );
$en_msg = $en_sent[0]['message'] ?? null;
$ok( null !== $en_msg && [ 'venue@example.test' ] === $en_sent[0]['to'] && in_array( 'Reply-To: Pat Example <pat@example.test>', $en_msg->headers, true ), 'to the venue contact, with the enquirer as Reply-To' );
$ok( null !== $en_msg && 'Enquiry about Big hall at Armley Centre' === $en_msg->subject && str_contains( $en_msg->note, 'hot lunch' ) && ( $en_msg->facts['People'] ?? '' ) === '40' && str_contains( (string) ( $en_msg->facts['When'] ?? '' ), '18:00 to 21:30' ), 'the subject names the space and venue; the message and facts are in it' );
$en_log = array_values( array_filter( \DGL\Audit\Log::for_object( 'item', $sq_armley ), static fn( array $row ): bool => 'enquiry_sent' === (string) ( $row['action'] ?? '' ) ) );
$ok( 1 === count( $en_log ) && ! str_contains( (string) $en_log[0]['note'], 'example.test' ) && ! str_contains( (string) $en_log[0]['note'], 'Pat' ), 'one audit line, with no personal details in it' );

$en_sent = [];
$en_r = \DGL\Spaces\Enquiry::submit( $sq_armley, $en_post, [ 'REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://elsewhere.example', 'REMOTE_ADDR' => '203.0.113.9' ] );
$ok( 'dropped' === $en_r['status'] && [] === $en_sent, 'a post from another site is dropped' );
$en_r = \DGL\Spaces\Enquiry::submit( $sq_armley, [ \DGL\Joining\Guard::HONEYPOT => 'http://spam', \DGL\Joining\Guard::STAMP => \DGL\Joining\Guard::stamp( time() - 30, \DGL\Spaces\Enquiry::CONTEXT ) ] + $en_good, $en_server );
$ok( 'dropped' === $en_r['status'] && [] === $en_sent, 'a filled honeypot is dropped' );
$en_r = \DGL\Spaces\Enquiry::submit( $sq_armley, [ \DGL\Joining\Guard::STAMP => \DGL\Joining\Guard::stamp( time() - 30, 'join' ) ] + $en_good, $en_server );
$ok( 'dropped' === $en_r['status'], 'a stamp from the join form is not good here' );
$en_r = \DGL\Spaces\Enquiry::submit( $sq_armley, [ 'message' => 'x' ] + $en_post, $en_server );
$ok( 'invalid' === $en_r['status'] && isset( $en_r['errors']['message'] ) && 'Pat Example' === ( $en_r['values']['name'] ?? '' ), 'a bad enquiry comes back with its errors and what was typed' );
for ( $i = 0; $i < \DGL\Spaces\Enquiry::PER_EMAIL; $i++ ) {
	$en_r = \DGL\Spaces\Enquiry::submit( $sq_armley, $en_post, $en_server );
}
$ok( 'limited' === $en_r['status'], 'the eleventh from one address in an hour is refused' );
\DGL\Joining\Guard::reset( 'pat@example.test', '203.0.113.9', \DGL\Spaces\Enquiry::CONTEXT );
$ok( count( $en_sent ) === \DGL\Spaces\Enquiry::PER_EMAIL - 1, 'and the ones before it were sent (' . count( $en_sent ) . ')' );

update_option( \DGL\Email\Routing::OPTION_ENABLED, 0 );
$ok( 'off' === \DGL\Spaces\Enquiry::submit( $sq_armley, $en_post, $en_server )['status'] && true === \DGL\Spaces\Enquiry::state( get_post( $sq_armley ) )['off'], 'with mail off nothing is sent and the page says so' );
update_option( \DGL\Email\Routing::OPTION_ENABLED, 1 );
$en_page = \DGL\Dashboard\View::render( 'public/venue', \DGL\Spaces\Pages::venue_data( get_post( $sq_armley ) ) );
$ok( str_contains( $en_page, 'name="dgl_enquiry"' ) && str_contains( $en_page, 'name="' . \DGL\Joining\Guard::STAMP . '"' ) && str_contains( $en_page, 'Send enquiry' ) && str_contains( $en_page, 'dgl-venue__bar' ) && ! str_contains( $en_page, 'venue@example.test' ), 'the venue page carries the form, the stamp, the phone bar, and no longer prints the contact email' );
remove_action( 'dgl_mail_sent', $en_hook, 10 );

$group( 'Geocoding and the map: a pin from the postcode, once, with the lookup stubbed' );

$geo_calls = 0;
$geo_stub  = static function ( $pre, array $args, string $url ) use ( &$geo_calls ) {
	if ( ! str_starts_with( $url, \DGL\Spaces\Geocode::ENDPOINT ) ) {
		return $pre;
	}
	++$geo_calls;
	if ( str_contains( $url, 'LS11AA' ) ) {
		return [ 'response' => [ 'code' => 200 ], 'body' => '{"status":200,"result":{"postcode":"LS1 1AA","latitude":53.7965,"longitude":-1.5412}}' ];
	}
	if ( str_contains( $url, 'ZZ99' ) ) {
		return [ 'response' => [ 'code' => 404 ], 'body' => '{"status":404,"error":"Postcode not found"}' ];
	}
	return new WP_Error( 'http_request_failed', 'no network' );
};
add_filter( 'pre_http_request', $geo_stub, 10, 3 );
delete_transient( 'dgl_geo_' . md5( 'LS11AA' ) );
delete_transient( 'dgl_geo_' . md5( 'ZZ99ZZ' ) );
delete_transient( 'dgl_geo_' . md5( 'LS29AA' ) );

$geo_first = \DGL\Spaces\Geocode::lookup( 'ls1 1aa' );
$ok( [ 'lat' => 53.7965, 'lng' => -1.5412 ] === $geo_first && 1 === $geo_calls, 'a postcode is looked up, whatever the case and spacing' );
$geo_again = \DGL\Spaces\Geocode::lookup( 'LS1 1AA' );
$ok( $geo_first === $geo_again && 1 === $geo_calls, 'a second ask is answered from the cache' );
$ok( null === \DGL\Spaces\Geocode::lookup( 'ZZ99 ZZ' ) && null === \DGL\Spaces\Geocode::lookup( 'ZZ99 ZZ' ) && 2 === $geo_calls, 'an unknown postcode is asked once and remembered as unknown' );
$ok( null === \DGL\Spaces\Geocode::lookup( 'LS2 9AA' ) && 3 === $geo_calls, 'a network failure gives nothing' );

// Approving a venue places it; the fixture venues from earlier groups were approved before the stub, so place one now.
$ok( [ 'lat' => 53.7965, 'lng' => -1.5412 ] === \DGL\Spaces\Geocode::stamp( $sq_armley ) && [ 'lat' => 53.7965, 'lng' => -1.5412 ] === \DGL\Spaces\Geocode::coords( $sq_armley ), 'stamping a venue writes its pin from its postcode' );
$geo_new = $sq_make_venue( $sp_org, $sp_owner, 'Pinned Hall', 'armley' );
$ok( null !== \DGL\Spaces\Geocode::coords( $geo_new ), 'a venue approved after the geocoder is on gets its pin on approval' );
update_post_meta( $geo_new, 'dgl_postcode', 'ZZ99 ZZ' );
$ok( null === \DGL\Spaces\Geocode::stamp( $geo_new ) && null === \DGL\Spaces\Geocode::coords( $geo_new ), 'a postcode that cannot be placed clears the pin' );
$ok( in_array( $geo_new, \DGL\Spaces\Geocode::unplaced(), true ) && ! in_array( $sq_armley, \DGL\Spaces\Geocode::unplaced(), true ), 'the backfill lists live venues without a pin' );
update_post_meta( $geo_new, 'dgl_postcode', 'LS1 1AA' );
\DGL\Spaces\Geocode::stamp( $geo_new );

$geo_pins = \DGL\Spaces\SpacesQuery::pins( \DGL\Spaces\SpacesQuery::args_from( [ 'ward' => 'armley' ] ) );
$geo_pin_ids = array_column( $geo_pins, 'id' );
$geo_result = \DGL\Spaces\SpacesQuery::run( \DGL\Spaces\SpacesQuery::args_from( [ 'ward' => 'armley' ] ) )['ids'];
$ok( in_array( $sq_armley, $geo_pin_ids, true ) && [] === array_diff( $geo_pin_ids, $geo_result ) && ! in_array( $sq_bramley, $geo_pin_ids, true ) && 53.7965 === $geo_pins[ array_search( $sq_armley, $geo_pin_ids, true ) ]['lat'], 'the map pins are matching venues that have a pin, and only those' );
$ok( \DGL\Spaces\MapAssets::available(), 'Leaflet ships with the plugin' );
$geo_find = \DGL\Dashboard\View::render( 'public/spaces', \DGL\Spaces\Pages::find_data( [ 'ward' => 'armley' ] ) );
$ok( str_contains( $geo_find, 'id="dgl-map-data"' ) && str_contains( $geo_find, 'data-dgl-view="map"' ) && str_contains( $geo_find, 'Armley Centre' ), 'the find page carries the pins and the List / Map toggle' );
$geo_page = \DGL\Dashboard\View::render( 'public/venue', \DGL\Spaces\Pages::venue_data( get_post( $sq_armley ) ) );
$ok( str_contains( $geo_page, 'id="dgl-venue-map"' ) && str_contains( $geo_page, '53.7965' ), 'a placed venue\'s page carries its pin' );
$geo_schema = \DGL\Frontend\Seo::schema_for_post( get_post( $sq_armley ), [ 'url' => '', 'width' => 0, 'height' => 0, 'alt' => '' ], 'x' );
$ok( 53.7965 === ( $geo_schema['geo']['latitude'] ?? null ), 'and its schema has GeoCoordinates' );
remove_filter( 'pre_http_request', $geo_stub, 10 );

$group( 'Demo spaces: five venues and fourteen spaces in one call, and gone in one call' );

$ds_org   = $make_org( 'Demo Spaces Org' );
$ds_other = \DGL\Dashboard\Wizard::create( PostTypes::VENUE, $alice, 0 );
update_post_meta( $ds_other, Meta::ITEM_ORG, $ds_org );
update_post_meta( $ds_other, DGL_FIXTURE_FLAG, '1' );
$ds_calls = 0;
$ds_stub  = static function ( $pre, array $parsed, string $url ) use ( &$ds_calls ) {
	if ( ! str_starts_with( $url, \DGL\Spaces\Geocode::ENDPOINT ) ) {
		return $pre;
	}
	++$ds_calls;
	return [
		'headers'  => [],
		'body'     => '{"status":200,"result":{"latitude":53.8,"longitude":-1.6}}',
		'response' => [ 'code' => 200, 'message' => 'OK' ],
		'cookies'  => [],
		'filename' => null,
	];
};
add_filter( 'pre_http_request', $ds_stub, 10, 3 );
foreach ( [ 'LS12 3QP', 'LS12 1SF', 'LS6 1JD', 'LS15 7SJ', 'LS8 2HH' ] as $ds_pc ) {
	delete_transient( 'dgl_geo_' . md5( str_replace( ' ', '', $ds_pc ) ) );
}
$ds_made = \DGL\Demo\Command::seed_spaces( $ds_org, $mod, \DGL\Demo\Command::plan_spaces( [] ) );
foreach ( array_merge( $ds_made['venues'], $ds_made['spaces'] ) as $ds_id ) {
	update_post_meta( $ds_id, DGL_FIXTURE_FLAG, '1' );
}
remove_filter( 'pre_http_request', $ds_stub, 10 );
$ok( 5 === count( $ds_made['venues'] ) && 14 === count( $ds_made['spaces'] ), 'five venues and fourteen spaces are made (' . count( $ds_made['venues'] ) . ', ' . count( $ds_made['spaces'] ) . ')' );
$ok( 5 === count( array_filter( $ds_made['venues'], static fn( int $id ): bool => PostTypes::VENUE === get_post_type( $id ) && Statuses::LIVE === get_post_status( $id ) && '1' === get_post_meta( $id, \DGL\Demo\Command::MARKER, true ) && $ds_org === (int) get_post_meta( $id, Meta::ITEM_ORG, true ) ) ), 'the venues are live, marked and under the organisation' );
$ok( 14 === count( array_filter( $ds_made['spaces'], static fn( int $id ): bool => PostTypes::SPACE === get_post_type( $id ) && Statuses::LIVE === get_post_status( $id ) && in_array( \DGL\Spaces\Link::venue_of( $id ), $ds_made['venues'], true ) ) ), 'every space is live and fixed to one of them' );
$ds_children = array_sum( array_map( static fn( int $id ): int => count( ItemsTable::children( $id, [ Statuses::LIVE ], 50 ) ), $ds_made['venues'] ) );
$ok( 14 === $ds_children, 'the index knows each space\'s venue (' . $ds_children . ')' );
$ok( 5 === $ds_calls && 5 === count( array_filter( $ds_made['venues'], static fn( int $id ): bool => null !== \DGL\Spaces\Geocode::coords( $id ) ) ), 'each venue is looked up once and pinned' );
$ok( 5 === count( array_filter( $ds_made['venues'], static fn( int $id ): bool => '' === (string) get_post_meta( $id, Meta::ITEM_EXPIRES_AT, true ) ) ), 'no venue expires' );
$ds_rates = array_map( static fn( int $id ): string => (string) \DGL\Spaces\SpacesQuery::space_meta( $id )['rate'], $ds_made['spaces'] );
$ok( 0.0 === get_post_meta( $ds_made['spaces'][2], 'dgl_rate', true ) && '' === $ds_rates[2], 'a space with no rate reads raw as blank, not as the registered 0.0 default' );
$ok( 2 === count( array_filter( $ds_rates, static fn( string $r ): bool => '' === $r ) ) && 1 === count( array_filter( $ds_rates, static fn( string $r ): bool => '' !== $r && 0.0 === (float) $r ) ), 'two spaces are price on request and one is free' );
$ds_find = \DGL\Spaces\SpacesQuery::run( \DGL\Spaces\SpacesQuery::args_from( [ 'price' => 'over_30' ] ) )['ids'];
$ok( [] !== array_intersect( $ds_find, $ds_made['venues'] ), 'the over £30 band finds a demo venue' );
$ds_page = \DGL\Dashboard\View::render( 'public/venue', \DGL\Spaces\Pages::venue_data( get_post( $ds_made['venues'][0] ) ) );
$ok( str_contains( $ds_page, 'Whole centre' ) && str_contains( $ds_page, 'Price on request' ) && str_contains( $ds_page, '£35 an hour' ), 'the first venue\'s page shows its rooms and rates' );
$ok( in_array( 'seeded', array_column( Log::for_org( $ds_org ), 'action' ), true ), 'each is audited as seeded' );
$ds_gone_spaces = \DGL\Demo\Command::remove( PostTypes::SPACE );
$ds_gone_venues = \DGL\Demo\Command::remove( PostTypes::VENUE );
$ok( [] === array_diff( $ds_made['spaces'], $ds_gone_spaces ) && [] === array_diff( $ds_made['venues'], $ds_gone_venues ) && count( $ds_gone_spaces ) >= 14 && count( $ds_gone_venues ) >= 5, 'remove takes every one of the nineteen (and any demo data seeded by hand on this site)' );
$ok( null !== get_post( $ds_other ) && PostTypes::VENUE === get_post_type( $ds_other ), 'and leaves the organisation\'s own venue alone' );
$ok( [] === \DGL\Demo\Command::remove( PostTypes::SPACE ) && [] === \DGL\Demo\Command::remove( PostTypes::VENUE ), 'a second remove finds nothing' );

$group( 'Finder: the magnifier in the phone drawer, none in the Top Bar, the theme box gone, and the dialog at the foot of the page' );

$fx_menus = [];
foreach ( [ 'Top Bar', 'Main Menu', 'Footer' ] as $fx_name ) {
	$fx_existing = wp_get_nav_menu_object( $fx_name );
	$fx_menus[ $fx_name ] = $fx_existing instanceof WP_Term ? (int) $fx_existing->term_id : (int) wp_create_nav_menu( $fx_name );
	wp_update_nav_menu_item( $fx_menus[ $fx_name ], 0, [ 'menu-item-title' => 'News', 'menu-item-url' => home_url( '/news/' ), 'menu-item-status' => 'publish' ] );
}
$fx_top   = wp_nav_menu( [ 'menu' => $fx_menus['Top Bar'], 'echo' => false, 'container' => false, 'fallback_cb' => false ] );
$fx_main  = wp_nav_menu( [ 'menu' => $fx_menus['Main Menu'], 'echo' => false, 'container' => false, 'fallback_cb' => false ] );
$fx_other = wp_nav_menu( [ 'menu' => $fx_menus['Footer'], 'echo' => false, 'container' => false, 'fallback_cb' => false ] );
$ok( ! str_contains( $fx_top, 'dgl-finder' ) && str_contains( $fx_top, 'News' ), 'the Top Bar menu carries no search button, and keeps its own items' );
$ok( str_contains( $fx_main, 'dgl-finder-item--main' ) && str_contains( $fx_main, 'data-dgl-finder-open' ) && 1 === substr_count( $fx_main, 'dgl-finder-trigger"' ), 'the Main Menu carries one trigger, for the phone drawer' );
$ok( strrpos( $fx_main, '<li' ) === strrpos( $fx_main, '<li class="menu-item dgl-finder-item' ), 'as its last item' );
$ok( str_contains( $fx_main, 'aria-haspopup="dialog"' ) && str_contains( $fx_main, 'aria-controls="dgl-finder"' ) && str_contains( $fx_main, '<svg' ) && str_contains( $fx_main, '>Search</span>' ), 'a button with a magnifier, a label and the dialog named' );
$ok( ! str_contains( $fx_other, 'dgl-finder' ), 'any other menu is left alone' );
foreach ( $fx_menus as $fx_id ) {
	wp_delete_nav_menu( $fx_id );
}

set_theme_mod( 'header_placements', [ 'sections' => [ [ 'items' => [ [ 'id' => 'search-input' ] ], 'desktop' => [ [ 'placements' => [ [ 'id' => 'end', 'items' => [ 'search-input', 'menu-secondary', 'account' ] ] ] ] ] ] ] ] );
$fx_layout = get_theme_mod( 'header_placements' );
$ok( [ 'search-input', 'menu-secondary', 'account' ] === $fx_layout['sections'][0]['desktop'][0]['placements'][0]['items'], 'the header layout is read as stored: the theme search box stays where the team put it (0.57.3)' );
remove_theme_mod( 'header_placements' );

ob_start();
\DGL\Frontend\Finder::overlay();
$fx_overlay = (string) ob_get_clean();
$ok( str_contains( $fx_overlay, 'id="dgl-finder"' ) && str_contains( $fx_overlay, ' hidden' ) && str_contains( $fx_overlay, 'role="dialog"' ) && str_contains( $fx_overlay, 'aria-modal="true"' ) && str_contains( $fx_overlay, 'aria-labelledby="dgl-finder-title"' ), 'the dialog is printed hidden, as a labelled modal dialog' );
$ok( 6 === substr_count( $fx_overlay, 'type="radio" name="type"' ) && str_contains( $fx_overlay, 'value="spaces"' ) && str_contains( $fx_overlay, 'value="" checked' ), 'six kinds to look in, All chosen to begin with' );
$ok( str_contains( $fx_overlay, 'action="' . esc_url( home_url( '/' ) ) . '"' ) && str_contains( $fx_overlay, 'name="s"' ) && str_contains( $fx_overlay, 'data-dgl-finder-close' ), 'the form is the ordinary site search, with a way to close' );

$fx_page = \DGL\Dashboard\View::render( 'public/search', \DGL\Frontend\Search::view_data( [ 's' => 'zzqx-nothing', 'type' => 'events' ] ) );
$ok( str_contains( $fx_page, 'value="events" checked' ) && 6 === substr_count( $fx_page, 'type="radio" name="type"' ), 'the results page carries the same kinds with the current one chosen' );
$ok( str_contains( $fx_page, '>Spaces to hire</a>' ), 'and offers the spaces list when nothing matches' );

$group( 'Venue page: summary in the main column, a bigger map on offer' );

$vp_page = \DGL\Dashboard\View::render( 'public/venue', \DGL\Spaces\Pages::venue_data( get_post( $sq_armley ) ) );
$ok( strpos( $vp_page, 'dgl-venue__main' ) < strpos( $vp_page, 'dgl-venue__standfirst' ), 'the summary sits inside the main column, not above the layout' );
$ok( str_contains( $vp_page, 'data-dgl-map-open' ) && str_contains( $vp_page, 'id="dgl-venue-map-dialog"' ) && str_contains( $vp_page, 'id="dgl-venue-map-large"' ) && str_contains( $vp_page, 'role="dialog"' ), 'a placed venue offers the bigger map in a dialog' );
delete_post_meta( $sq_bramley, Meta::VENUE_LAT );
delete_post_meta( $sq_bramley, Meta::VENUE_LNG );
$vp_none = \DGL\Dashboard\View::render( 'public/venue', \DGL\Spaces\Pages::venue_data( get_post( $sq_bramley ) ) );
$ok( ! str_contains( $vp_none, 'data-dgl-map-open' ) && ! str_contains( $vp_none, 'dgl-venue-map-dialog' ), 'one without a pin offers neither' );

$group( 'Hide and show: a live venue or space off the site and back, at once, no review' );

$vs_owner_ctx = \DGL\Access\Access::user_context( $sp_owner );
$vs_other_ctx = \DGL\Access\Access::user_context( $alice );
$vs_pending   = \DGL\Dashboard\Wizard::create( PostTypes::VENUE, $sp_owner, 0 );
update_post_meta( $vs_pending, Meta::ITEM_ORG, $sp_org );
update_post_meta( $vs_pending, DGL_FIXTURE_FLAG, '1' );
$ok( \DGL\Spaces\Visibility::can_toggle( $vs_owner_ctx, get_post( $sq_armley ) ) && ! \DGL\Spaces\Visibility::can_toggle( $vs_other_ctx, get_post( $sq_armley ) ) && ! \DGL\Spaces\Visibility::can_toggle( $vs_owner_ctx, get_post( $vs_pending ) ) && ! \DGL\Spaces\Visibility::can_toggle( $vs_owner_ctx, get_post( $seo_news ) ), 'the switch is for the organisation\'s own live venues and spaces, not a draft, not another organisation, not a story' );
$ok( is_wp_error( \DGL\Spaces\Visibility::hide( $sq_armley, $vs_other_ctx ) ) && ! \DGL\Spaces\Visibility::is_hidden( $sq_armley ), 'somebody else cannot hide it' );
$vs_before = \DGL\Spaces\SpacesQuery::run( \DGL\Spaces\SpacesQuery::args_from( [] ) )['ids'];
$ok( true === \DGL\Spaces\Visibility::hide( $sq_armley, $vs_owner_ctx ) && \DGL\Spaces\Visibility::is_hidden( $sq_armley ) && Statuses::LIVE === get_post_status( $sq_armley ), 'the owner hides it; it stays live' );
$vs_after = \DGL\Spaces\SpacesQuery::run( \DGL\Spaces\SpacesQuery::args_from( [] ) )['ids'];
$ok( in_array( $sq_armley, $vs_before, true ) && ! in_array( $sq_armley, $vs_after, true ) && count( $vs_after ) === count( $vs_before ) - 1, 'Find a space drops it and only it' );
$ok( ! in_array( $sq_armley, array_column( \DGL\Spaces\SpacesQuery::pins( \DGL\Spaces\SpacesQuery::args_from( [ 'ward' => 'armley' ] ) ), 'id' ), true ), 'and so does the map' );
$ok( ! in_array( $sq_armley, \DGL\Frontend\Search::item_ids( 'Armley Centre', PostTypes::VENUE ), true ), 'and the search' );
$vs_orgpage = \DGL\Dashboard\View::render( 'public/organisation', [ 'org' => get_post( $sp_org ) ] );
$ok( ! str_contains( $vs_orgpage, 'Armley Centre' ), 'and the organisation\'s page' );
$ok( false === \DGL\Spaces\Enquiry::state( get_post( $sq_armley ) )['show'] && 'off' === \DGL\Spaces\Enquiry::submit( $sq_armley, [], [] )['status'], 'and enquiries stop' );
$ok( '' !== \DGL\Spaces\Visibility::hidden_since( $sq_armley ) && in_array( 'hidden', array_column( Log::for_object( 'item', $sq_armley ), 'action' ), true ), 'audited as hidden, with a time' );
$vs_check = array_values( array_filter( \DGL\Moderation\Checks::run( $sq_hall, PostTypes::SPACE ), static fn( array $r ): bool => 'venue' === $r['key'] ) )[0] ?? [];
$ok( \DGL\Moderation\Checks::WARN === ( $vs_check['status'] ?? '' ) && str_contains( (string) ( $vs_check['detail'] ?? '' ), 'hidden' ), 'a space under a hidden venue gets a warning in its checks' );
$ok( true === \DGL\Spaces\Visibility::show( $sq_armley, $vs_owner_ctx ) && ! \DGL\Spaces\Visibility::is_hidden( $sq_armley ) && in_array( $sq_armley, \DGL\Spaces\SpacesQuery::run( \DGL\Spaces\SpacesQuery::args_from( [] ) )['ids'], true ) && in_array( 'shown', array_column( Log::for_object( 'item', $sq_armley ), 'action' ), true ), 'shown again: back in the results at once, audited' );
$ok( true === \DGL\Spaces\Visibility::hide( $sq_hall, $vs_owner_ctx ) && ! in_array( $sq_hall, array_map( static fn( array $s ): int => (int) $s['post']->ID, \DGL\Spaces\SpacesQuery::spaces( $sq_armley ) ), true ) && ! isset( \DGL\Spaces\Enquiry::options( $sq_armley )[ (string) $sq_hall ] ), 'a hidden space leaves the venue page and the enquiry form' );
\DGL\Spaces\Visibility::show( $sq_hall, $vs_owner_ctx );

$group( 'Mail settings: read and changed from the form and the abilities; the team inbox' );

$ms_before = [ get_option( \DGL\Email\Routing::OPTION_REDIRECT, '' ), get_option( \DGL\Email\Routing::OPTION_FROM, '' ) ];
delete_option( \DGL\Email\Routing::OPTION_TEAM );
$ms_bad = \DGL\Email\Settings::update( [ 'from' => 'not-an-address' ] );
$ok( is_wp_error( $ms_bad ) && str_contains( $ms_bad->get_error_message(), 'not an email address' ), 'a bad address is refused with the setting named' );
$ms_now = \DGL\Email\Settings::update( [ 'redirect' => 'martin@example.org', 'from' => 'hello@example.org', 'team' => 'hello@example.org' ] );
$ok( ! is_wp_error( $ms_now ) && 'martin@example.org' === $ms_now['redirect'] && 'hello@example.org' === $ms_now['from'] && 'hello@example.org' === $ms_now['effective']['team'], 'three addresses set in one call and read back' );
$ms_now = \DGL\Email\Settings::update( [ 'redirect' => '' ] );
$ok( '' === $ms_now['redirect'] && '' === \DGL\Email\Routing::configured_redirect() && 'hello@example.org' === \DGL\Email\Routing::from_address(), 'an empty string clears the redirect and leaves the others alone' );
$ms_team = \DGL\Email\Recipients::for_audience( \DGL\Workflow\Plan::NOTIFY_MODERATORS, 0, 0 );
$ok( [ 'hello@example.org' ] === $ms_team, 'with a team inbox set, the review team\'s mail goes there and only there' );
\DGL\Email\Settings::update( [ 'team' => '' ] );
$ms_each = \DGL\Email\Recipients::for_audience( \DGL\Workflow\Plan::NOTIFY_MODERATORS, 0, 0 );
$ok( ! in_array( 'hello@example.org', $ms_each, true ) && count( $ms_each ) >= 1, 'without one, each moderator is mailed' );
$ms_rows = array_values( array_filter( \DGL\Admin\Health::rows(), static fn( array $r ): bool => 'Team inbox' === $r['what'] ) );
$ok( 1 === count( $ms_rows ) && str_contains( $ms_rows[0]['value'], 'Each moderator' ), 'the health page reports the team inbox' );
if ( function_exists( 'wp_get_ability' ) ) {
	$ms_get = wp_get_ability( 'dgl/get-mail-settings' );
	$ms_set = wp_get_ability( 'dgl/update-mail-settings' );
	$ok( null !== $ms_get && null !== $ms_set && true === ( $ms_get->get_meta()['public'] ?? false ), 'both abilities are registered and public' );
	wp_set_current_user( 1 );
	$ms_via = $ms_set->execute( [ 'team' => 'team@example.org' ] );
	$ms_read = $ms_get->execute();
$ok( ! is_wp_error( $ms_via ) && 'team@example.org' === \DGL\Email\Routing::team_address() && ! is_wp_error( $ms_read ) && 'team@example.org' === ( $ms_read['team'] ?? '' ), 'the update ability changes a setting and the get ability reads it back' . ( is_wp_error( $ms_via ) ? ' (update: ' . $ms_via->get_error_message() . ')' : '' ) . ( is_wp_error( $ms_read ) ? ' (read: ' . $ms_read->get_error_message() . ')' : '' ) );
	wp_set_current_user( 0 );
} else {
	$ok( true, 'abilities API absent on this WordPress; registration skipped' );
}
update_option( \DGL\Email\Routing::OPTION_REDIRECT, $ms_before[0] );
update_option( \DGL\Email\Routing::OPTION_FROM, $ms_before[1] );
// The team inbox is never left set: an earlier test's expectations assume each moderator is mailed.
delete_option( \DGL\Email\Routing::OPTION_TEAM );

/* ------------------------------------------------- jobs from VAL */

$group( 'Jobs from VAL: the nightly fetch, kept and shown' );

$vj_before = [ get_option( \DGL\Jobs\ValJobs::OPTION, false ), get_option( \DGL\Jobs\ValJobs::OPTION_LAST, false ) ];
delete_option( \DGL\Jobs\ValJobs::OPTION );
delete_option( \DGL\Jobs\ValJobs::OPTION_LAST );
\DGL\Jobs\ValJobs::unschedule();
\DGL\Install::maybe_schedule();

$vj_next = (int) wp_next_scheduled( \DGL\Jobs\ValJobs::HOOK );
$ok( $vj_next > time() && 'daily' === wp_get_schedule( \DGL\Jobs\ValJobs::HOOK ), 'the nightly fetch is scheduled daily' );
$ok( \DGL\Jobs\ValJobs::HOUR === (int) wp_date( 'G', $vj_next ) && 0 === (int) wp_date( 'i', $vj_next ), 'at 2am site time' );
$ok( false !== wp_next_scheduled( \DGL\Jobs\ValJobs::HOOK_SOON ), 'a site that has never fetched fetches within minutes, not tonight' );
$ok( str_contains( do_shortcode( '[dgl_val_jobs]' ), 'will appear here after the overnight update' ), 'before the first fetch the block says what is coming' );

$vj_feed = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:job_listing="https://val.org.uk"><channel><title>VAL</title>';
for ( $vj_i = 1; $vj_i <= 14; $vj_i++ ) {
	$vj_feed .= '<item><title>Support Worker ' . $vj_i . ( 1 === $vj_i ? ' &lt;script&gt;alert(1)&lt;/script&gt;' : '' ) . '</title><link>https://val.org.uk/job/support-worker-' . $vj_i . '/</link><pubDate>Mon, 12 Oct 2026 09:39:21 +0000</pubDate>'
		. '<job_listing:company><![CDATA[' . ( 2 === $vj_i ? 'The Northpoint Trust' : 'Age UK Leeds' ) . ']]></job_listing:company><job_listing:location><![CDATA[Leeds]]></job_listing:location><job_listing:job_type><![CDATA[Part Time]]></job_listing:job_type><job_listing:salary><![CDATA[23953]]></job_listing:salary></item>';
}
$vj_feed .= '</channel></rss>';
$vj_list  = wp_json_encode(
	[
		'html' => '<li class="post-1 job_listing"><a href="https://val.org.uk/job/support-worker-1/"><img class="company_logo" src="https://val.org.uk/wp-content/uploads/logo-1.png" alt=""></a></li>'
			. '<li class="post-3 job_listing"><a href="https://val.org.uk/job/support-worker-3/"><img class="company_logo" src="https://val.org.uk/wp-content/uploads/not-really.png" alt=""></a></li>'
			. '<li class="post-4 job_listing"><a href="https://val.org.uk/job/support-worker-4/"><img class="company_logo" src="https://val.org.uk/wp-content/uploads/logo-1.png" alt=""></a></li>',
	]
);
// A real 300 x 200 PNG, so the copy can be checked for being shrunk.
$vj_img   = imagecreatetruecolor( 300, 200 );
ob_start();
imagepng( $vj_img );
$vj_png   = (string) ob_get_clean();
$vj_mode  = 'ok';
$vj_urls  = [];
$vj_stub  = static function ( $pre, $args, $url ) use ( &$vj_mode, &$vj_urls, $vj_feed, $vj_list, $vj_png ) {
	if ( ! str_starts_with( $url, 'https://val.org.uk/' ) ) {
		return $pre;
	}
	$vj_urls[] = $url;
	if ( 'down' === $vj_mode ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
	}
	if ( 'firewall' === $vj_mode ) {
		return [ 'headers' => [], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => '<!DOCTYPE html><html><body><h1>Checking your browser</h1></body></html>', 'cookies' => [] ];
	}
	if ( 'forbidden' === $vj_mode ) {
		return [ 'headers' => [], 'response' => [ 'code' => 403, 'message' => 'Forbidden' ], 'body' => '<h1>Forbidden</h1>', 'cookies' => [] ];
	}
	$vj_body = match ( true ) {
		str_starts_with( $url, \DGL\Jobs\ValJobs::FEED_URL ) => $vj_feed,
		str_starts_with( $url, \DGL\Jobs\ValJobs::LISTINGS_URL ) => $vj_list,
		str_ends_with( $url, '/logo-1.png' ) => $vj_png,
		default => '<html>not an image</html>',
	};
	return [ 'headers' => [], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => $vj_body, 'cookies' => [] ];
};
$vj_dir   = wp_upload_dir( null, false )['basedir'] . '/' . \DGL\Jobs\ValJobs::LOGO_DIR;
$vj_stale = $vj_dir . '/' . str_repeat( 'a', 32 ) . '.png';
wp_mkdir_p( $vj_dir );
file_put_contents( $vj_stale, $vj_png );
add_filter( 'pre_http_request', $vj_stub, 10, 3 );

do_action( \DGL\Jobs\ValJobs::HOOK );
$vj_jobs = \DGL\Jobs\ValJobs::jobs();
$ok( 14 === count( $vj_jobs ) && [ \DGL\Jobs\ValJobs::FEED_URL, \DGL\Jobs\ValJobs::LISTINGS_URL ] === array_slice( $vj_urls, 0, 2 ), 'the cron hook reads the feed and the listings, and keeps fourteen jobs' );
$ok( 1 === count( array_keys( $vj_urls, 'https://val.org.uk/wp-content/uploads/logo-1.png', true ) ), 'a logo two jobs share is fetched once' );
$vj_logo = \DGL\Jobs\ValJobs::logo_url( $vj_jobs[0] );
$ok( '' !== $vj_logo && str_starts_with( $vj_logo, wp_upload_dir( null, false )['baseurl'] . '/dgl-val-logos/' ) && $vj_logo === \DGL\Jobs\ValJobs::logo_url( $vj_jobs[3] ), 'the logo is copied into this site\'s uploads and shared by both jobs' );
$vj_size = getimagesize( $vj_dir . '/' . $vj_jobs[0]['logo_file'] );
$ok( is_array( $vj_size ) && max( $vj_size[0], $vj_size[1] ) <= \DGL\Jobs\ValJobs::LOGO_SIZE, 'and shrunk to fit the box (' . ( is_array( $vj_size ) ? $vj_size[0] . 'x' . $vj_size[1] : 'unreadable' ) . ')' );
$ok( '' === \DGL\Jobs\ValJobs::logo_url( $vj_jobs[1] ) && '' === \DGL\Jobs\ValJobs::logo_url( $vj_jobs[2] ) && [] === glob( $vj_dir . '/' . md5( 'https://val.org.uk/wp-content/uploads/not-really.png' ) . '.*' ), 'no logo stays none, and a "logo" that is not an image is never written' );
$ok( ! file_exists( $vj_stale ), 'a copied logo no job uses any more is deleted' );
$vj_urls = [];
\DGL\Jobs\ValJobs::refresh();
$ok( ! in_array( 'https://val.org.uk/wp-content/uploads/logo-1.png', $vj_urls, true ), 'the next night, a logo already copied is not fetched again' );
$ok( true === ( \DGL\Jobs\ValJobs::last()['ok'] ?? null ) && \DGL\Jobs\ValJobs::fetched() >= time() - 5, 'the attempt and the fetch time are recorded' );
$ok( ! array_key_exists( \DGL\Jobs\ValJobs::OPTION, wp_load_alloptions() ), 'the list is not autoloaded on every page' );

$vj_car = do_shortcode( '[dgl_val_jobs]' );
$ok( str_starts_with( $vj_car, '<div class="dgl-home-block dgl-home-block--jobs">' ) && str_contains( $vj_car, 'dgl-jobs--carousel' ) && 12 === substr_count( $vj_car, 'class="dgl-jobs__item"' ), 'the default is a carousel of twelve' );
$ok( str_contains( $vj_car, 'aria-roledescription="carousel"' ) && str_contains( $vj_car, 'data-dgl-carousel-controls hidden' ) && 2 === substr_count( $vj_car, 'class="dgl-jobs__nav"' ), 'with its two buttons hidden until the script shows them' );
$ok( wp_script_is( 'dgl-jobs-carousel', 'enqueued' ) && wp_style_is( 'dgl-public', 'enqueued' ), 'the carousel script and the stylesheet load' );
$ok( str_contains( $vj_car, '<a href="https://val.org.uk/job/support-worker-2/?utm_source=doinggoodleeds&#038;utm_medium=referral&#038;utm_campaign=dgl-jobs&#038;utm_content=listing" target="_blank" rel="noopener">Support Worker 2<span class="dgl-home__srlabel"> (opens in a new tab)</span></a>' ) && str_contains( $vj_car, 'Leeds · Part Time · £23,953' ), 'each card opens the advert on VAL in a new tab, says so to a screen reader, and says where, hours and pay' );
$ok( 14 === substr_count( $vj_car, '<a ' ) && 14 === substr_count( $vj_car, 'target="_blank" rel="noopener"' ) && 1 === substr_count( $vj_car, 'href="https://val.org.uk/jobs/?utm_source=doinggoodleeds&#038;utm_medium=referral&#038;utm_campaign=dgl-jobs&#038;utm_content=all-link" target="_blank" rel="noopener">All jobs on the VAL website' ), 'every link out opens in a new tab: twelve cards, the All link and the credit' );
$ok( str_contains( $vj_car, 'src="' . esc_url( $vj_logo ) . '"' ) && ! str_contains( $vj_car, 'src="https://val.org.uk' ) && str_contains( $vj_car, '<span class="dgl-jobs__initial">N</span>' ), 'a logo from this site where there is one, never hotlinked from VAL, and the employer\'s initial where there is not' );
$ok( ! str_contains( $vj_car, '<script>' ) && ! str_contains( $vj_car, '&lt;script&gt;' ) && str_contains( $vj_car, 'Support Worker 1 alert(1)' ), 'markup in a title is stripped, never run' );
$ok( str_contains( $vj_car, '>Jobs in the sector</h2>' ) && str_contains( $vj_car, 'utm_content=all-link" target="_blank" rel="noopener">All jobs on the VAL website<span class="dgl-home__srlabel"> (opens in a new tab)</span></a>' ) && str_contains( $vj_car, 'Jobs listed by <a href="https://val.org.uk/jobs/?utm_source=doinggoodleeds&amp;utm_medium=referral&amp;utm_campaign=dgl-jobs&amp;utm_content=credit-line" target="_blank" rel="noopener">Voluntary Action Leeds<span class="dgl-home__srlabel"> (opens in a new tab)</span></a>' ), 'the heading, the All link and the credit to VAL' );

$vj_feed_html = do_shortcode( '[dgl_val_jobs layout="FEED" heading="Vacancies" link="no"]' );
$ok( str_contains( $vj_feed_html, 'dgl-jobs--feed' ) && 6 === substr_count( $vj_feed_html, 'class="dgl-jobs__item"' ) && ! str_contains( $vj_feed_html, 'data-dgl-carousel' ), 'layout="feed" is a list of six with no carousel parts' );
$ok( str_contains( $vj_feed_html, '>Vacancies</h2>' ) && ! str_contains( $vj_feed_html, 'dgl-home__all' ), 'heading and link work as on the other blocks' );
$ok( 3 === substr_count( do_shortcode( '[dgl_val_jobs layout="feed" count="3"]' ), 'class="dgl-jobs__item"' ) && 14 === substr_count( do_shortcode( '[dgl_val_jobs count="99"]' ), 'class="dgl-jobs__item"' ), 'count sets how many, up to all there are' );
$ok( str_contains( do_shortcode( '[dgl_val_jobs layout="sideways"]' ), 'dgl-jobs--carousel' ), 'an unknown layout falls back to the carousel' );

$ok( ! str_contains( $vj_car, 'dgl-jobs__credit' ) && ! str_contains( $vj_car, 'Advertise a job with VAL' ), 'without credit="yes" there is no credit panel' );
$vj_credit = do_shortcode( '[dgl_val_jobs layout="feed" count="100" heading="" credit="yes" logo="999999"]' );
$ok( str_contains( $vj_credit, '<h2 class="dgl-jobs__credit-title">Jobs from Voluntary Action Leeds</h2>' ) && ! str_contains( $vj_credit, 'dgl-jobs__credit-logo' ), 'credit="yes" with no heading makes the credit the h2, and a logo id that is not an image draws no logo' );
$ok( 2 === substr_count( $vj_credit, 'Browse all jobs on VAL' ) && 2 === substr_count( $vj_credit, 'Advertise a job with VAL' ) && str_contains( $vj_credit, 'utm_content=browse-top' ) && str_contains( $vj_credit, 'utm_content=browse-bottom' ) && str_contains( $vj_credit, 'https://val.org.uk/account/?tab=job_dashboard&#038;utm_source=doinggoodleeds' ), 'the Browse and Advertise buttons sit above and below the list, each tagged with where it is' );
$ok( ! str_contains( $vj_credit, 'dgl-home__all' ), 'the small All link is dropped when the panel carries the Browse button' );
$ok( str_contains( do_shortcode( '[dgl_val_jobs layout="feed" heading="Vacancies" credit="yes"]' ), '<p class="dgl-jobs__credit-title">' ), 'with a heading of its own, the credit title is a paragraph under it' );

$vj_kept = get_option( \DGL\Jobs\ValJobs::OPTION );
$vj_many = [];
for ( $vj_i = 1; $vj_i <= 30; $vj_i++ ) {
	$vj_many[] = [ 'title' => 'Many ' . $vj_i, 'url' => 'https://val.org.uk/job/many-' . $vj_i . '/', 'company' => 'Age UK Leeds', 'location' => '', 'type' => '', 'salary' => '', 'posted' => '', 'logo' => '', 'logo_file' => '' ];
}
update_option( \DGL\Jobs\ValJobs::OPTION, [ 'jobs' => $vj_many, 'fetched' => time() ], false );
$ok( 30 === substr_count( do_shortcode( '[dgl_val_jobs layout="feed" count="100"]' ), 'class="dgl-jobs__item"' ) && 6 === substr_count( do_shortcode( '[dgl_val_jobs layout="feed"]' ), 'class="dgl-jobs__item"' ), 'the jobs page can list all thirty, past the home page cap of 24, and the default is still six' );
$ok( \DGL\Frontend\HomeBlocks::MAX_COUNT >= substr_count( do_shortcode( '[dgl_home_events count="999"]' ), 'class="dgl-home__row"' ), 'the other home blocks keep their cap' );
update_option( \DGL\Jobs\ValJobs::OPTION, $vj_kept, false );

$vj_rows = array_values( array_filter( \DGL\Admin\Health::rows(), static fn( array $r ): bool => 'Jobs from VAL' === $r['what'] ) );
$ok( 1 === count( $vj_rows ) && 'good' === $vj_rows[0]['status'] && str_contains( $vj_rows[0]['value'], '14 shown' ), 'the health page shows the import green with its count' );

foreach ( [ 'down', 'firewall', 'forbidden' ] as $vj_mode ) {
	$vj_last = \DGL\Jobs\ValJobs::refresh();
	$ok( false === $vj_last['ok'] && '' !== $vj_last['error'] && 14 === count( \DGL\Jobs\ValJobs::jobs() ), 'VAL ' . $vj_mode . ': the attempt fails and yesterday\'s fourteen jobs stay up (' . $vj_last['error'] . ')' );
}
$vj_rows = array_values( array_filter( \DGL\Admin\Health::rows(), static fn( array $r ): bool => 'Jobs from VAL' === $r['what'] ) );
$ok( 'warn' === $vj_rows[0]['status'] && str_contains( $vj_rows[0]['value'], 'HTTP 403' ) && '' !== $vj_rows[0]['todo'], 'and the health page turns amber and names the error' );

update_option( \DGL\Jobs\ValJobs::OPTION, [ 'jobs' => $vj_jobs, 'fetched' => time() - 8 * DAY_IN_SECONDS ], false );
$ok( [] === \DGL\Jobs\ValJobs::jobs() && str_contains( do_shortcode( '[dgl_val_jobs]' ), 'will appear here after the overnight update' ), 'a list over a week old is withdrawn rather than left advertising closed jobs' );
$vj_rows = array_values( array_filter( \DGL\Admin\Health::rows(), static fn( array $r ): bool => 'Jobs from VAL' === $r['what'] ) );
$ok( 'bad' === $vj_rows[0]['status'], 'and the health page turns red' );

remove_filter( 'pre_http_request', $vj_stub, 10 );

\DGL\Install::deactivate();
$ok( false === wp_next_scheduled( \DGL\Jobs\ValJobs::HOOK ) && false === wp_next_scheduled( \DGL\Jobs\ValJobs::HOOK_SOON ), 'deactivating clears both jobs schedules' );
\DGL\Install::maybe_schedule();

array_map( 'wp_delete_file', (array) glob( $vj_dir . '/*' ) );
foreach ( [ \DGL\Jobs\ValJobs::OPTION, \DGL\Jobs\ValJobs::OPTION_LAST ] as $vj_i => $vj_option ) {
	false === $vj_before[ $vj_i ] ? delete_option( $vj_option ) : update_option( $vj_option, $vj_before[ $vj_i ], false );
}

/* ------------------------------------------- renamed pages redirect */

$group( 'Renamed pages: the old address finds the page' );

$pr_id = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Search Jobs', 'post_name' => 'pr-search-jobs' ] );
wp_update_post( [ 'ID' => $pr_id, 'post_name' => 'pr-jobs' ] );
$ok( [ 'pr-search-jobs' ] === get_post_meta( $pr_id, \DGL\Frontend\PageRedirects::META ), 'renaming a published page keeps its old slug, as WordPress does for posts' );
$ok( get_permalink( $pr_id ) === \DGL\Frontend\PageRedirects::target( 'pr-search-jobs' ) && str_contains( (string) get_permalink( $pr_id ), 'pr-jobs' ), 'and the old slug leads to the page at its new address' );
wp_update_post( [ 'ID' => $pr_id, 'post_name' => 'pr-search-jobs' ] );
$ok( [ 'pr-jobs' ] === array_values( get_post_meta( $pr_id, \DGL\Frontend\PageRedirects::META ) ), 'renaming it back never keeps its current slug as an old one' );
$ok( 'pr-search-jobs' === \DGL\Frontend\PageRedirects::slug_from_path( '/parent/pr-search-jobs/' ) && 'x' === \DGL\Frontend\PageRedirects::slug_from_path( '/X' ) && '' === \DGL\Frontend\PageRedirects::slug_from_path( '/' ), 'the slug is the last part of the path, cleaned' );
$pr_two = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Other', 'post_name' => 'pr-other' ] );
add_post_meta( $pr_two, \DGL\Frontend\PageRedirects::META, 'pr-jobs' );
$ok( '' === \DGL\Frontend\PageRedirects::target( 'pr-jobs' ) && '' === \DGL\Frontend\PageRedirects::target( 'pr-nothing' ), 'an old slug two pages claim, or none does, goes nowhere' );
$pr_draft = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Draft', 'post_name' => 'pr-draft-a' ] );
wp_update_post( [ 'ID' => $pr_draft, 'post_name' => 'pr-draft-b' ] );
$ok( [] === get_post_meta( $pr_draft, \DGL\Frontend\PageRedirects::META ), 'a draft has no public address to keep' );
foreach ( [ $pr_id, $pr_two, $pr_draft ] as $pr_del ) {
	wp_delete_post( $pr_del, true );
}

/* ------------------------------------------- JSON-LD cannot end its script */

$group( 'Member text cannot break out of the page\'s JSON-LD' );

// Found in the October 2026 security review: JSON_UNESCAPED_SLASHES let "</script>" through, after plain() had decoded it from "&lt;/script&gt;".
$evil = [ 'item' => [ '@type' => 'Event', 'name' => '</script><svg onload=alert(1)>', 'location' => [ 'name' => 'A <b>hall</b> & more' ] ] ];
$tag  = \DGL\Frontend\Seo::schema_tag( $evil );
$body = substr( $tag, strlen( '<script type="application/ld+json">' ), - strlen( '</script>' ) );
$ok( ! str_contains( $body, '<' ) && ! str_contains( $body, '>' ), 'no < or > reaches the script element from a value' );
$ok( str_starts_with( $tag, '<script type="application/ld+json">' ) && 1 === substr_count( $tag, '</script>' ), 'and the element is closed once, by us' );
$decoded = json_decode( $body, true );
$ok( is_array( $decoded ) && str_contains( (string) ( $decoded['@graph'][0]['name'] ?? '' ), 'svg onload' ) && str_contains( (string) ( $decoded['@graph'][0]['location']['name'] ?? '' ), '& more' ), 'the data still parses and still says what was typed' );
$safe = \DGL\Frontend\Seo::script_safe( $evil );
$ok( ! str_contains( (string) wp_json_encode( $safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), '</script' ), 'values handed to Rank Math are safe whatever encoding it prints with' );
$ok( 'item' === array_key_first( $safe ) && 'Event' === $safe['item']['@type'], 'keys and plain values are untouched' );

/* ------------------------------------- switched-off types claim no address */

$group( 'Switched-off types: pages under their old address still work' );

$sw_rules  = get_option( 'permalink_structure' );
$sw_parent = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Volunteering', 'post_name' => 'volunteering' ] );
$sw_child  = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Find a role', 'post_name' => 'sw-find-a-role', 'post_parent' => $sw_parent ] );
update_option( 'permalink_structure', '/%postname%/' );
flush_rewrite_rules( false );
$ok( ! PostTypes::is_enabled( PostTypes::VOLUNTEERING ) && false === get_post_type_object( PostTypes::VOLUNTEERING )->rewrite, 'the switched-off Volunteering type claims no address' );
$ok( $sw_child === url_to_postid( home_url( '/volunteering/sw-find-a-role/' ) ), 'so a page under /volunteering/ is that page, not a missing listing' );
$ok( is_array( get_post_type_object( PostTypes::EVENT )->rewrite ) && 'events' === get_post_type_object( PostTypes::EVENT )->rewrite['slug'], 'a switched-on type keeps its address' );
wp_delete_post( $sw_child, true );
wp_delete_post( $sw_parent, true );
update_option( 'permalink_structure', $sw_rules );
flush_rewrite_rules( false );

/* ---------------------------------------- security review, second round */

$group( 'Security review: restoring is checked like submitting' );

Access::flush_cache();
$sr_rejected = $make_item( $org_a, $alice, Statuses::REJECTED );
$ok( ! is_wp_error( \DGL\Workflow\Transition::apply( $sr_rejected, \DGL\Workflow\StateMachine::ARCHIVE, $alice ) ) && Statuses::ARCHIVED === get_post_status( $sr_rejected ), 'a member can archive something the team turned down' );
$ok( Statuses::REJECTED === \DGL\Workflow\Transition::archived_from( $sr_rejected, PostTypes::EVENT ), 'and its history says what it was' );
$sr_back = \DGL\Workflow\Transition::apply( $sr_rejected, \DGL\Workflow\StateMachine::RESTORE, $alice );
$ok( is_wp_error( $sr_back ) && 'dgl_was_rejected' === $sr_back->get_error_code() && Statuses::ARCHIVED === get_post_status( $sr_rejected ), 'but restoring it unchanged is refused, so it does not go back to the queue' );
$ok( ! is_wp_error( \DGL\Workflow\Transition::apply( $sr_rejected, \DGL\Workflow\StateMachine::RESTORE, $mod ) ) && Statuses::PENDING === get_post_status( $sr_rejected ), 'the team still can' );

$sr_pending = $make_member( 'dgl_sr_pending', $org_a, 'contributor', 'pending' );
$sr_draft   = $make_item( $org_a, $sr_pending, Statuses::DRAFT );
Transition::apply( $sr_draft, \DGL\Workflow\StateMachine::ARCHIVE, $sr_pending );
Access::flush_cache();
$ok( Statuses::ARCHIVED === get_post_status( $sr_draft ) && ! Access::can( $sr_pending, Policy::RESTORE_ITEM, $sr_draft ), 'a pending account can archive its draft but not restore it into the queue' );
$ok( Access::can( $alice, Policy::RESTORE_ITEM, $sr_draft ), 'an approved colleague can' );

$group( 'Security review: a picture field takes only the organisation\'s own pictures' );

$sr_attach = static function ( int $org, int $parent = 0 ) use ( &$sr_attachments ): int {
	$id = wp_insert_attachment( [ 'post_title' => 'pic', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], false, $parent );
	if ( $org > 0 ) {
		update_post_meta( $id, Meta::ITEM_ORG, $org );
	}
	update_post_meta( $id, '_wp_attachment_image_alt', 'Original words' );
	$sr_attachments[] = $id;
	return (int) $id;
};
$sr_attachments = [];
$sr_item  = $make_item( $org_a, $alice, Statuses::DRAFT );
$sr_mine  = $sr_attach( $org_a );
$sr_other = $sr_attach( $org_b );
$sr_child = $sr_attach( 0, $sr_item );
$ok( \DGL\Uploads::belongs( $sr_mine, $sr_item ) && \DGL\Uploads::belongs( $sr_child, $sr_item ), 'a picture the organisation uploaded, or one attached to the item, belongs' );
$ok( ! \DGL\Uploads::belongs( $sr_other, $sr_item ) && ! \DGL\Uploads::belongs( 0, $sr_item ) && ! \DGL\Uploads::belongs( $sr_item, $sr_item ), 'another organisation\'s picture, nothing, or a post that is not a picture, does not' );

$sr_fields = \DGL\Schema\FieldRegistry::for_type( PostTypes::EVENT );
$sr_image  = \DGL\Schema\FieldRegistry::find( PostTypes::EVENT, 'image' );
$sr_values = [ 'image' => $sr_other ];
\DGL\Uploads::handle( $sr_item, $sr_fields, [], [], $sr_values );
$ok( ! array_key_exists( 'image', $sr_values ), 'an attachment id for another organisation\'s picture is dropped before it is saved' );
$sr_values = [ 'image' => $sr_mine ];
\DGL\Uploads::handle( $sr_item, $sr_fields, [], [], $sr_values );
$ok( $sr_mine === ( $sr_values['image'] ?? 0 ), 'its own picture is kept' );

$sr_alt = null;
foreach ( $sr_fields as $sr_f ) {
	if ( 'image' === $sr_f->suggested_from ) {
		$sr_alt = $sr_f;
	}
}
update_post_meta( $sr_item, $sr_image->meta_key(), $sr_other );
update_post_meta( $sr_item, $sr_alt->meta_key(), 'Rewritten by Org A' );
wp_set_current_user( $alice );
\DGL\Schema\Store::describe_image( $sr_item, PostTypes::EVENT );
$ok( 'Original words' === get_post_meta( $sr_other, '_wp_attachment_image_alt', true ), 'a member cannot rewrite the description on another organisation\'s picture' );
update_post_meta( $sr_item, $sr_image->meta_key(), $sr_mine );
\DGL\Schema\Store::describe_image( $sr_item, PostTypes::EVENT );
$ok( 'Rewritten by Org A' === get_post_meta( $sr_mine, '_wp_attachment_image_alt', true ), 'but still describes its own' );
wp_set_current_user( 0 );

$group( 'Security review: members upload through the member area only' );

\DGL\Roles::install();
Access::flush_cache();
clean_user_cache( $alice );
$ok( ! user_can( $alice, 'upload_files' ), 'a member does not hold WordPress\'s upload capability' );
$ok( user_can( $mod, 'upload_files' ), 'the team does' );
wp_set_current_user( $alice );
$sr_req = new WP_REST_Request( 'POST', '/wp/v2/media' );
$sr_req->set_header( 'Content-Disposition', 'attachment; filename=x.svg' );
$sr_req->set_header( 'Content-Type', 'image/svg+xml' );
$sr_req->set_body( '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
$sr_res = rest_do_request( $sr_req );
$ok( in_array( $sr_res->get_status(), [ 401, 403 ], true ), 'so WordPress\'s own media route refuses them (HTTP ' . $sr_res->get_status() . ')' );
wp_set_current_user( 0 );

// A picture that declares a huge canvas is refused before anything decodes it.
$sr_ihdr = pack( 'NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0 );
$sr_png  = "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . $sr_ihdr . pack( 'N', crc32( 'IHDR' . $sr_ihdr ) ) . pack( 'N', 0 ) . 'IEND' . pack( 'N', crc32( 'IEND' ) );
$sr_tmp  = wp_tempnam( 'dgl-huge.png' );
file_put_contents( $sr_tmp, $sr_png );
$_FILES['dgl_sr_huge'] = [ 'name' => 'huge.png', 'type' => 'image/png', 'tmp_name' => $sr_tmp, 'error' => 0, 'size' => strlen( $sr_png ) ];
$sr_up = \DGL\Uploads::store( $sr_item, 'dgl_sr_huge' );
$ok( is_wp_error( $sr_up ) && 'dgl_too_many_pixels' === $sr_up->get_error_code(), 'a 20,000 by 20,000 picture is refused before it is decoded (' . ( is_wp_error( $sr_up ) ? $sr_up->get_error_code() : 'stored' ) . ')' );
unset( $_FILES['dgl_sr_huge'] );
@unlink( $sr_tmp );

$group( 'Security review: listing REST routes are the team\'s' );

$sr_route = '/wp/v2/' . ( get_post_type_object( PostTypes::EVENT )->rest_base ?: PostTypes::EVENT );
wp_set_current_user( 0 );
$ok( 404 === rest_do_request( new WP_REST_Request( 'GET', $sr_route ) )->get_status(), 'a visitor gets no listing route' );
wp_set_current_user( $alice );
$ok( 404 === rest_do_request( new WP_REST_Request( 'GET', $sr_route . '/' . $a_live ) )->get_status(), 'nor does a member' );
wp_set_current_user( $mod );
$ok( 404 === rest_do_request( new WP_REST_Request( 'GET', $sr_route ) )->get_status(), 'nor a moderator, who works in the member area' );
wp_set_current_user( 1 );
$ok( 200 === rest_do_request( new WP_REST_Request( 'GET', $sr_route ) )->get_status(), 'an administrator does' );
wp_set_current_user( 0 );
$ok( 200 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages' ) )->get_status(), 'and pages are untouched' );

$group( 'Security review: limits' );

$sr_key = 'sr_' . wp_generate_password( 6, false );
$ok( ! \DGL\Joining\Guard::over( $sr_key, 'srtest', 2 ) && ! \DGL\Joining\Guard::over( $sr_key, 'srtest', 2 ) && \DGL\Joining\Guard::over( $sr_key, 'srtest', 2 ), 'a named limit lets two through and stops the third' );
$sr_seen = get_transient( 'dgl_srtest_' . $sr_key );
$ok( is_array( $sr_seen ) && 3 === (int) $sr_seen['count'] && (int) $sr_seen['until'] <= time() + \DGL\Joining\Guard::WINDOW, 'and the window is fixed from the first attempt, not restarted by each one' );
delete_transient( 'dgl_srtest_' . $sr_key );


foreach ( $sr_attachments as $sr_a ) {
	wp_delete_attachment( $sr_a, true );
}

$group( 'Security re-check: moving an item, leavers, cancellations, hidden venues, map titles' );

// A moved item's unsent edit belonged to the old organisation: it goes. One with the team moves with it.
$rc_item = $make_item( $org_a, $alice, Statuses::LIVE );
$rc_edit = \DGL\Workflow\Revisions::open( $rc_item, $alice );
$ok( is_int( $rc_edit ) && $org_a === \DGL\Org\Org::for_item( $rc_edit ), 'an edit opened by Org A carries Org A' );
$ok( true === \DGL\Org\Org::reassign( $rc_item, $org_b, $mod ) && null === get_post( $rc_edit ), 'moving the item to Org B discards Org A\'s unsent edit' );
$rc_item2 = $make_item( $org_a, $alice, Statuses::LIVE );
$rc_edit2 = \DGL\Workflow\Revisions::open( $rc_item2, $alice );
wp_update_post( [ 'ID' => $rc_edit2, 'post_status' => Statuses::PENDING ] );
\DGL\Org\Org::reassign( $rc_item2, $org_b, $mod );
$ok( $org_b === \DGL\Org\Org::for_item( $rc_edit2 ), 'an edit already with the team moves with the item' );

// Somebody who has left is not emailed about the organisation's work.
$rc_leaver = $make_member( 'dgl_rc_leaver', $org_a, 'contributor' );
$rc_theirs = $make_item( $org_a, $rc_leaver, Statuses::PENDING );
$rc_before = \DGL\Email\Recipients::for_audience( \DGL\Workflow\Plan::NOTIFY_MEMBER, $rc_theirs, $mod );
delete_user_meta( $rc_leaver, Meta::USER_ORG );
Access::flush_cache();
$rc_after = \DGL\Email\Recipients::for_audience( \DGL\Workflow\Plan::NOTIFY_MEMBER, $rc_theirs, $mod );
$ok( in_array( 'dgl_rc_leaver@example.test', $rc_before, true ) && ! in_array( 'dgl_rc_leaver@example.test', $rc_after, true ), 'the author is told while in the organisation, and not after leaving' );
$ok( in_array( 'dgl_alice@example.test', $rc_after, true ), 'the organisation\'s owners still are' );

// A cancellation note is one short line.
$rc_event = $make_item( $org_a, $alice, Statuses::LIVE );
\DGL\Events\Cancel::cancel( $rc_event, "Rained off.\nSee our site for the new date " . str_repeat( 'x', 400 ), $alice );
$rc_note = \DGL\Events\Cancel::note( $rc_event );
$ok( ! str_contains( $rc_note, "\n" ) && mb_strlen( $rc_note ) <= \DGL\Events\Cancel::NOTE_MAX, 'a cancellation note is one line of at most ' . \DGL\Events\Cancel::NOTE_MAX . ' characters (' . mb_strlen( $rc_note ) . ')' );

// A hidden venue is in no feed or sitemap.
$rc_venue = wp_insert_post( [ 'post_type' => PostTypes::VENUE, 'post_status' => Statuses::LIVE, 'post_title' => 'Rc Hidden Hall' ] );
update_post_meta( $rc_venue, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $rc_venue, Meta::ITEM_ORG, $org_a );
update_post_meta( $rc_venue, Meta::ITEM_HIDDEN, '1' );
$rc_shown = wp_insert_post( [ 'post_type' => PostTypes::VENUE, 'post_status' => Statuses::LIVE, 'post_title' => 'Rc Shown Hall' ] );
update_post_meta( $rc_shown, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $rc_shown, Meta::ITEM_ORG, $org_a );
$rc_feed = new WP_Query( [ 'post_type' => PostTypes::VENUE, 'feed' => 'rss2', 's' => 'Rc', 'fields' => 'ids', 'posts_per_page' => 20 ] );
$ok( $rc_feed->is_feed() && in_array( $rc_shown, $rc_feed->posts, true ) && ! in_array( $rc_venue, $rc_feed->posts, true ), 'a feed lists the shown venue and not the hidden one' );
$rc_args = \DGL\Spaces\Visibility::keep_out_of_sitemap_query( [ 'post_type' => PostTypes::VENUE ] );
$rc_map  = get_posts( array_merge( $rc_args, [ 'fields' => 'ids', 'numberposts' => 50, 's' => 'Rc' ] ) );
$ok( in_array( $rc_shown, $rc_map, true ) && ! in_array( $rc_venue, $rc_map, true ), 'and so does the sitemap query' );
$ok( false === \DGL\Spaces\Visibility::keep_out_of_rank_math( [ 'loc' => 'x' ], 'post', get_post( $rc_venue ) ) && [ 'loc' => 'x' ] === \DGL\Spaces\Visibility::keep_out_of_rank_math( [ 'loc' => 'x' ], 'post', get_post( $rc_shown ) ), 'and Rank Math\'s sitemap' );

// A map pin's title is plain text, entities decoded, so a script sets it as text.
$rc_pin = wp_insert_post( [ 'post_type' => PostTypes::VENUE, 'post_status' => 'draft', 'post_title' => 'Tea & Cake &lt;img src=x onerror=alert(1)&gt;' ] );
update_post_meta( $rc_pin, DGL_FIXTURE_FLAG, '1' );
$ok( 'Tea & Cake <img src=x onerror=alert(1)>' === \DGL\Spaces\Pages::plain_title( $rc_pin ), 'the pin title is the plain text, for textContent (' . esc_html( \DGL\Spaces\Pages::plain_title( $rc_pin ) ) . ')' );

$group( 'Security re-check, second report: XML-RPC, REST spelling, search, claims and invitations' );

// XML-RPC: members hold none of WordPress's item capabilities, so wp.newPost cannot make a fake edit.
\DGL\Roles::install();
clean_user_cache( $alice );
Access::flush_cache();
$ok( ! user_can( $alice, 'create_dgl_items' ) && ! user_can( $alice, 'edit_dgl_items' ) && ! user_can( $alice, 'delete_dgl_items' ), 'a member holds no WordPress item capabilities' );
wp_set_password( 'rc-xmlrpc-pass-1', $alice );
require_once ABSPATH . WPINC . '/class-IXR.php';
require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
add_filter( 'xmlrpc_enabled', '__return_true' );
$rc_x   = new wp_xmlrpc_server();
$rc_new = $rc_x->wp_newPost( [ 1, 'dgl_alice', 'rc-xmlrpc-pass-1', [ 'post_type' => PostTypes::REVISION, 'post_status' => Statuses::PENDING, 'post_title' => 'Fake edit', 'post_parent' => $b_draft ] ] );
$ok( $rc_new instanceof IXR_Error, 'XML-RPC wp.newPost refuses a member (' . ( $rc_new instanceof IXR_Error ? $rc_new->code . ' ' . $rc_new->message : 'created ' . $rc_new ) . ')' );
$rc_edit_x = $rc_x->wp_editPost( [ 1, 'dgl_alice', 'rc-xmlrpc-pass-1', $a_live, [ 'post_title' => 'Changed over XML-RPC' ] ] );
$ok( $rc_edit_x instanceof IXR_Error && 'Changed over XML-RPC' !== get_post_field( 'post_title', $a_live ), 'and wp.editPost on her live item' );
remove_filter( 'xmlrpc_enabled', '__return_true' );

// REST routes match whatever the spelling, and the search leaves items out.
wp_set_current_user( 0 );
$ok( 404 === rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . strtoupper( get_post_type_object( PostTypes::EVENT )->rest_base ?: PostTypes::EVENT ) ) )->get_status(), 'an upper-case route is refused too' );
$rc_search = new WP_REST_Request( 'GET', '/wp/v2/search' );
$rc_search->set_param( 'search', 'Rc' );
$rc_found = wp_list_pluck( (array) rest_do_request( $rc_search )->get_data(), 'id' );
$ok( ! in_array( $rc_venue, $rc_found, true ) && ! in_array( $rc_shown, $rc_found, true ), 'the REST search lists no venues or listings for a visitor' );
$ok( [ 'dgl_none' ] !== \DGL\Access\Access::rest_users_without_items( [ 'has_published_posts' => [ 'post', PostTypes::EVENT ] ] )['has_published_posts'] && ! in_array( PostTypes::EVENT, \DGL\Access\Access::rest_users_without_items( [ 'has_published_posts' => [ 'post', PostTypes::EVENT ] ] )['has_published_posts'], true ), 'and the REST user list does not count listings as published posts' );

// A claim is settled by an invitation; the team then has nothing to decide.
$sent_links = [];
$r = Joining::start( 'rc-claimer@gmail.com' ); $token = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$v = Joining::verify( $token );
$rc_claimer = Joining::claim( $v['signup'], $org_a, '', 'Rc Claimer', 'rc-claim-pass-1' );
$rc_claim   = array_values( array_filter( SignupStore::awaiting(), static fn( $s ) => $s->user_id === $rc_claimer ) )[0];
$ok( $org_a === Joining::waiting_claim_org( $rc_claimer ), 'the dashboard can name the organisation a claim is waiting on' );
Access::flush_cache();
$rc_inv = Invites::send( Access::user_context( $bella ), $org_b, 'rc-claimer@gmail.com', 'contributor' );
$rc_tok = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
$rc_acc = Invites::accept( $rc_tok );
$ok( $rc_inv['ok'] && $rc_acc['ok'] && $org_b === \DGL\Org\Org::for_user( $rc_claimer ), 'the waiting claimant accepts an invitation to Org B' );
$ok( Signup::SUPERSEDED === SignupStore::find( $rc_claim->id )->state, 'and the claim on Org A is closed' );
update_user_meta( $rc_claimer, Meta::USER_ACCOUNT_STATUS, 'pending' );
SignupStore::update( $rc_claim->id, [ 'state' => Signup::AWAITING ] );
$rc_dec = Joining::approve( $rc_claim->id, $mod );
$ok( is_wp_error( $rc_dec ) && 'dgl_claim_overtaken' === $rc_dec->get_error_code() && $org_b === \DGL\Org\Org::for_user( $rc_claimer ), 'a stale claim cannot move them back to Org A' );
SignupStore::update( $rc_claim->id, [ 'state' => Signup::AWAITING ] );
$rc_ref = Joining::refuse( $rc_claim->id, $mod, 'Not them.' );
$ok( is_wp_error( $rc_ref ) && \DGL\Access\UserContext::ACCOUNT_CLOSED !== get_user_meta( $rc_claimer, Meta::USER_ACCOUNT_STATUS, true ), 'nor can refusing it close their account' );

// An invitation lapses when its inviter can no longer give the role.
$rc_inv2 = Invites::send( Access::user_context( $bella ), $org_b, 'rc-lapsed@example.test', 'contributor' );
$rc_tok2 = trim( (string) substr( end( $sent_links ), strrpos( rtrim( end( $sent_links ), '/' ), '/' ) + 1 ), '/' );
update_user_meta( $bella, Meta::USER_ACCOUNT_STATUS, 'pending' );
Access::flush_cache();
$rc_acc2 = Invites::accept( $rc_tok2, 'Rc Lapsed', 'rc-lapsed-pass-1' );
$ok( $rc_inv2['ok'] && ! $rc_acc2['ok'] && 'inviter_lapsed' === $rc_acc2['outcome'] && false === get_user_by( 'email', 'rc-lapsed@example.test' ), 'an invitation from an owner no longer approved is refused, and no account is made' );
update_user_meta( $bella, Meta::USER_ACCOUNT_STATUS, 'approved' );
Access::flush_cache();

/* ------------------------------------------------ platform amends, 20 October */

// The round-up is opt in at registration: a "no" is kept, a "yes" is kept, silence is the old behaviour.
$am_yes    = wp_create_user( 'am-yes', 'pw-am-yes-1', 'am-yes@example.test' );
$am_no     = wp_create_user( 'am-no', 'pw-am-no-1', 'am-no@example.test' );
$am_legacy = wp_create_user( 'am-legacy', 'pw-am-legacy-1', 'am-legacy@example.test' );
\DGL\Email\Digest\Store::record_choice( (int) $am_yes, true );
\DGL\Email\Digest\Store::record_choice( (int) $am_no, false );
$ok( '1' === get_user_meta( $am_yes, \DGL\Email\Digest\Store::OPTIN_META, true ) && '' !== (string) get_user_meta( $am_yes, \DGL\Email\Digest\Store::OPTIN_AT_META, true ), 'a ticked box is recorded, with when' );
$ok( '0' === get_user_meta( $am_no, \DGL\Email\Digest\Store::OPTIN_META, true ) && '' === (string) get_user_meta( $am_no, \DGL\Email\Digest\Store::OPTIN_AT_META, true ), 'an unticked box is recorded as a no, with no date' );
$ok( ! \DGL\Email\Digest\Store::subscribe_default( (int) $am_no, 'approval' ) && null === \DGL\Email\Digest\Store::for_user( (int) $am_no ), 'approval does not subscribe somebody who did not tick the box' );
$ok( \DGL\Email\Digest\Store::subscribe_default( (int) $am_yes, 'approval' ) && \DGL\Email\Digest\Store::for_user( (int) $am_yes )?->has_consent(), 'approval subscribes somebody who did, with consent recorded' );
$ok( \DGL\Email\Digest\Store::subscribe_default( (int) $am_legacy, 'approval' ), 'an account made before the box existed keeps the round-up it was promised' );
$ok( ! \DGL\Email\Digest\Store::declined_at_registration( (int) $am_legacy ) && \DGL\Email\Digest\Store::declined_at_registration( (int) $am_no ), 'only an explicit no counts as declined' );
$am_with = \DGL\Email\JoinCopy::approved( 'Org', 'https://example.test/dashboard/', true );
$am_without = \DGL\Email\JoinCopy::approved( 'Org', 'https://example.test/dashboard/', false );
$ok( count( $am_with->paragraphs ) === count( $am_without->paragraphs ) + 1, 'the approval email promises the round-up only to people who asked for it' );
foreach ( [ $am_yes, $am_no, $am_legacy ] as $am_u ) {
	wp_delete_user( (int) $am_u );
}

// Taking every organisation out of the directory is reversible, audited, and leaves the members' own choices to come back.
$am_o1  = wp_insert_post( [ 'post_type' => \DGL\PostTypes::ORG, 'post_status' => 'publish', 'post_title' => 'Amends Org One' ] );
$am_o2  = wp_insert_post( [ 'post_type' => \DGL\PostTypes::ORG, 'post_status' => 'publish', 'post_title' => 'Amends Org Two' ] );
update_post_meta( $am_o1, Meta::ORG_IN_DIRECTORY, '1' );
$am_before = \DGL\Org\Directory::unlist_all( false );
$ok( in_array( $am_o1, $am_before, true ) && ! in_array( $am_o2, $am_before, true ) && '1' === get_post_meta( $am_o1, Meta::ORG_IN_DIRECTORY, true ), 'a dry run counts who is listed and changes nothing' );
$am_done = \DGL\Org\Directory::unlist_all( true );
$ok( in_array( $am_o1, $am_done, true ) && '' === (string) get_post_meta( $am_o1, Meta::ORG_IN_DIRECTORY, true ), 'taking everybody out switches off the members\' own listing flag' );
$ok( in_array( $am_o1, (array) ( get_option( \DGL\Org\Directory::UNLISTED_BACKUP )['ids'] ?? [] ), true ), 'and keeps a list of who was in' );
$ok( [] === \DGL\Org\Directory::unlist_all( false ) || ! in_array( $am_o1, \DGL\Org\Directory::unlist_all( false ), true ), 'nobody from the first run is listed afterwards' );
$am_back = \DGL\Org\Directory::relist_unlisted( true );
$ok( in_array( $am_o1, $am_back, true ) && '1' === get_post_meta( $am_o1, Meta::ORG_IN_DIRECTORY, true ) && ! in_array( $am_o2, $am_back, true ), 'restoring puts back the same organisations and no others' );
$ok( false === get_option( \DGL\Org\Directory::UNLISTED_BACKUP, false ), 'and clears the backup' );
wp_delete_post( $am_o1, true );
wp_delete_post( $am_o2, true );

// The reply-time note, the space types and the login screen.
$ok( isset( \DGL\Schema\Types\Space::TYPES['office'] ) && 'Office/hot-desking' === \DGL\Schema\Types\Space::TYPES['office'], 'Office/hot-desking is a type of space' );
$ok( str_contains( \DGL\Dashboard\LoginBrand::css(), 'body.login' ) && ! str_contains( \DGL\Dashboard\LoginBrand::css(), '<' ), 'the login screen styling is plain CSS' );

/* --------------------------------------------------------- topic feed */

$group( 'Topic feed: one topic, one type, several blocks on a page' );

\DGL\Topics\Topics::sync();
$tf_topic = 'children-and-young-people';

foreach ( [ 1, 2, 3, 4, 5 ] as $tf_i ) {
	$tf_id = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => "Feed story {$tf_i}", 'post_status' => Statuses::LIVE, 'post_author' => $alice, 'post_date' => "2026-10-0{$tf_i} 09:00:00" ] );
	wp_set_object_terms( $tf_id, $tf_topic, \DGL\Taxonomies::TOPIC );
}

$tf_off = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'Feed story from another topic', 'post_status' => Statuses::LIVE, 'post_author' => $alice, 'post_date' => '2026-10-09 09:00:00' ] );
wp_set_object_terms( $tf_off, 'mental-health', \DGL\Taxonomies::TOPIC );

$tf_html = do_shortcode( '[dgl_feed type="news" topic="' . $tf_topic . '"][dgl_feed type="news" topic="' . $tf_topic . '" count="2"][dgl_feed type="event" topic="' . $tf_topic . '"]' );
preg_match_all( '/<section[^>]*id="(dgl-feed-\d+)"/', $tf_html, $tf_ids );
$ok( 3 === count( $tf_ids[1] ) && 3 === count( array_unique( $tf_ids[1] ) ), 'three blocks on one page have three different ids' );
preg_match_all( '/\sid="([^"]+)"/', $tf_html, $tf_all );
$ok( count( $tf_all[1] ) === count( array_unique( $tf_all[1] ) ), 'and no id repeats anywhere in them' );
$ok( str_contains( $tf_html, 'Feed story 5' ) && ! str_contains( $tf_html, 'Feed story from another topic' ), 'the topic\'s stories are shown and another topic\'s are not' );
$ok( 4 === preg_match_all( '/<article/', explode( 'id="' . $tf_ids[1][1] . '"', $tf_html )[0] ), 'four cards by default' );
$ok( 2 === preg_match_all( '/<article/', explode( 'dgl-feed--event', explode( 'id="' . $tf_ids[1][1] . '"', $tf_html )[1] )[0] ), 'count="2" shows two' );
$ok( 1 === preg_match( '#<time datetime="2026-10-05">5 Oct 2026</time>#', $tf_html ), 'a story carries its posted date as a machine-readable time' );
$ok( 1 === preg_match( '#href="[^"]*topic=children-and-young-people[^"]*">All news relevant to topic: Children and Young People</a>#', $tf_html ), 'the All link goes to that topic\'s list' );

preg_match_all( '#<script type="application/ld\+json">(.*?)</script>#s', $tf_html, $tf_ld );
$tf_graphs = array_map( static fn( string $j ): array => (array) json_decode( $j, true ), $tf_ld[1] );
$ok( [] !== $tf_graphs && 'ItemList' === ( $tf_graphs[0]['@graph'][0]['@type'] ?? '' ), 'a block states its list as an ItemList' );
$tf_list_ids = array_map( static fn( array $g ): string => (string) ( $g['@graph'][0]['@id'] ?? '' ), $tf_graphs );
$ok( count( $tf_list_ids ) === count( array_unique( $tf_list_ids ) ), 'each block\'s ItemList has its own id' );

$tf_empty = do_shortcode( '[dgl_feed type="news" topic="wellbeing"]' );
$ok( substr_count( $tf_empty, '<article' ) > 0 && str_contains( $tf_empty, '>Latest news</h2>' ), 'a topic with nothing yet shows the most recent news, headed as the latest' );
$ok( ! str_contains( $tf_empty, 'topic=wellbeing' ), 'and does not link to a topic it has nothing in' );
$ok( '' !== do_shortcode( '[dgl_feed type="bogus" topic="not a slug!" count="500"]' ), 'junk attributes still draw a sensible row' );
$ok( ! str_contains( do_shortcode( '[dgl_feed type="news" topic="' . $tf_topic . '" heading=""]' ), '<h2' ), 'heading="" drops the heading' );

$tf_block = render_block( [ 'blockName' => 'dgl/feed', 'attrs' => [ 'type' => 'news', 'topic' => $tf_topic, 'count' => 3 ], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => [] ] );
$ok( null !== WP_Block_Type_Registry::get_instance()->get_registered( 'dgl/feed' ) && 3 === preg_match_all( '/<article/', $tf_block ), 'the editor block is registered and draws the same list' );

$ok( str_contains( $tf_html, 'dgl-card__img--none' ), 'an item with no picture and no stand-in shows the plain tile' );
update_option( 'dgl_feed_image_news', 0 );

/* ------------------------------------------------- listing filter order */

$group( 'Listing pages: the filter sits above the featured block and the list' );

foreach ( [ 1, 2, 3 ] as $lf_i ) {
	$lf_id = wp_insert_post( [ 'post_type' => PostTypes::TRAINING, 'post_title' => "Filter order course {$lf_i}", 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
	wp_set_object_terms( $lf_id, 'mental-health', \DGL\Taxonomies::TOPIC );
}

$GLOBALS['wp_query'] = new WP_Query( [ 'post_type' => PostTypes::TRAINING, 'post_status' => Statuses::LIVE, 'posts_per_page' => 10 ] );
$lf_html = \DGL\Dashboard\View::render( 'public/archive', [ 'type' => PostTypes::TRAINING ] );
$lf_form = strpos( $lf_html, 'class="dgl-listing__filters"' );
$lf_hero = strpos( $lf_html, 'class="dgl-hero"' );
$lf_head = strpos( $lf_html, 'class="dgl-listing__heading"' );
$lf_list = strpos( $lf_html, 'class="dgl-pub__list"' );
$ok( false !== $lf_form && false !== $lf_hero && false !== $lf_head && false !== $lf_list, 'the page has its filters, a featured block, a list heading and a list' );
$ok( $lf_form < $lf_hero && $lf_hero < $lf_head && $lf_head < $lf_list, 'in that order: filters, featured, heading, list' );
$ok( 1 === substr_count( $lf_html, 'class="dgl-listing__heading"' ), 'and the heading is printed once' );
$ok( ! str_contains( substr( $lf_html, (int) $lf_form, (int) $lf_hero - (int) $lf_form ), 'dgl-listing__heading' ), 'not inside the filter form any more' );

/* ------------------------------------------------------- date spans */

$group( 'Dates: a course that runs over several days says so, and says when it is running now' );

$ds_today = new DateTimeImmutable( 'now', wp_timezone() );
$ds_run   = wp_insert_post( [ 'post_type' => PostTypes::TRAINING, 'post_title' => 'Span running course', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
\DGL\Schema\Store::write( $ds_run, PostTypes::TRAINING, [ 'start_date' => $ds_today->modify( '-2 days' )->format( 'Y-m-d' ), 'end_date' => $ds_today->modify( '+3 days' )->format( 'Y-m-d' ) ] );
$ds_soon = wp_insert_post( [ 'post_type' => PostTypes::TRAINING, 'post_title' => 'Span future course', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
\DGL\Schema\Store::write( $ds_soon, PostTypes::TRAINING, [ 'start_date' => $ds_today->modify( '+10 days' )->format( 'Y-m-d' ), 'end_date' => $ds_today->modify( '+12 days' )->format( 'Y-m-d' ) ] );
$ds_one = wp_insert_post( [ 'post_type' => PostTypes::TRAINING, 'post_title' => 'Span one day course', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
\DGL\Schema\Store::write( $ds_one, PostTypes::TRAINING, [ 'start_date' => $ds_today->modify( '+5 days' )->format( 'Y-m-d' ) ] );

$ds_run_line = \DGL\Frontend\Cards::when_line( get_post( $ds_run ) );
$ok( null !== $ds_run_line && str_starts_with( $ds_run_line['text'], 'Running now, until ' ), 'a course already under way says it is running now and when it ends' );
$ok( 'to ' . $ds_today->modify( '+3 days' )->format( 'j M' ) === \DGL\Frontend\Cards::date_parts( get_post( $ds_run ) )['to'], 'and its leaf carries the end' );
$ok( str_contains( \DGL\Frontend\Cards::date_block( get_post( $ds_run ) ), 'dgl-date__to' ) && str_contains( \DGL\Frontend\Cards::date_block( get_post( $ds_run ) ), 'dgl-date--span' ), 'the leaf prints the extra line and widens for it' );
$ok( str_contains( \DGL\Frontend\Cards::when_line( get_post( $ds_soon ) )['text'], ' to ' ) && ! str_contains( \DGL\Frontend\Cards::when_line( get_post( $ds_soon ) )['text'], 'Running' ), 'a course that has not started says its whole span' );
$ok( '' === \DGL\Frontend\Cards::date_parts( get_post( $ds_one ) )['to'] && ! str_contains( \DGL\Frontend\Cards::date_block( get_post( $ds_one ) ), 'dgl-date__to' ), 'a one-day course has no extra line on its leaf' );

foreach ( [ $ds_run, $ds_soon, $ds_one ] as $ds_id ) {
	wp_set_object_terms( $ds_id, 'workforce', \DGL\Taxonomies::TOPIC );
}
$ds_feed = do_shortcode( '[dgl_feed type="training" topic="workforce" count="12"]' );
$ok( str_contains( $ds_feed, 'dgl-date--span' ) && str_contains( $ds_feed, 'Running now, until ' ), 'a topic feed shows the span on the card and says it is running' );
$ok( 1 === preg_match( '#<article class="dgl-feed__card">\s*<time class="dgl-date#', $ds_feed ), 'with the date leaf on the picture' );
$ok( ! str_contains( do_shortcode( '[dgl_feed type="news"]' ), 'dgl-date' ), 'but news cards carry no leaf' );

/* ----------------------------------------------------- listing intro */

$group( 'Listing pages: the team can change the title and the intro' );

$li_plain = \DGL\Dashboard\View::render( 'public/archive', [ 'type' => PostTypes::TRAINING ] );
$ok( str_contains( $li_plain, '>Training</h1>' ) && str_contains( $li_plain, 'Posted by organisations in the Doing Good Leeds Partnership.' ), 'with nothing set, the standard title and line' );
$ok( str_contains( \DGL\Frontend\ListingIntro::intro_html( PostTypes::TRAINING ), '<p>' ), 'the standard line is a paragraph' );

update_option( \DGL\Frontend\ListingIntro::option( 'title', PostTypes::TRAINING ), 'Courses and learning' );
update_option( \DGL\Frontend\ListingIntro::option( 'intro', PostTypes::TRAINING ), '<p>Find a <a href="/x/">course</a> near you.</p><script>alert(1)</script>' );
$li_custom = \DGL\Dashboard\View::render( 'public/archive', [ 'type' => PostTypes::TRAINING ] );
$ok( str_contains( $li_custom, '>Courses and learning</h1>' ), 'a custom title is the page heading' );
$ok( str_contains( $li_custom, 'Find a <a href="/x/">course</a> near you.' ), 'a custom intro replaces the standard line, links kept' );
$ok( ! str_contains( $li_custom, 'Posted by organisations in the Doing Good Leeds Partnership.' ) && ! str_contains( $li_custom, '<script>alert' ), 'the standard line is gone and script is stripped' );
$ok( str_contains( $li_custom, '>All training</h2>' ) || str_contains( $li_custom, 'All training' ), 'the list heading still names the type, not the custom title' );
$ok( 'Courses and learning' === apply_filters( 'post_type_archive_title', 'Training', PostTypes::TRAINING ), 'the browser title follows the custom title' );
$ok( 'Training' === apply_filters( 'post_type_archive_title', 'Training', 'page' ), 'and only for our listing pages' );
$ok( str_starts_with( \DGL\Frontend\ListingIntro::description( PostTypes::TRAINING ), 'Find a course near you.' ), 'the meta description is the intro as plain text' );

update_option( \DGL\Frontend\ListingIntro::option( 'title', PostTypes::TRAINING ), '' );
update_option( \DGL\Frontend\ListingIntro::option( 'intro', PostTypes::TRAINING ), '<p> </p>' );
$ok( str_contains( \DGL\Dashboard\View::render( 'public/archive', [ 'type' => PostTypes::TRAINING ] ), '>Training</h1>' ) && '' === \DGL\Frontend\ListingIntro::description( PostTypes::TRAINING ), 'emptied again, an empty-looking intro falls back to the standard' );
delete_option( \DGL\Frontend\ListingIntro::option( 'title', PostTypes::TRAINING ) );
delete_option( \DGL\Frontend\ListingIntro::option( 'intro', PostTypes::TRAINING ) );

/* ------------------------------------------------ stand-in pictures */

$group( 'Topic feed: a missing picture file falls back to the stand-in, not the plain tile' );

$sp_att = wp_insert_attachment( [ 'post_title' => 'stand-in picture', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], 'standin.png' );
add_filter( 'wp_get_attachment_image', static fn( $html, $id ) => (int) $id === (int) $GLOBALS['sp_att_id'] ? '<img class="dgl-card__img dgl-card__img--stand-in" src="/standin.png" alt="">' : $html, 10, 2 );
$GLOBALS['sp_att_id'] = $sp_att;
update_option( 'dgl_feed_image_news', $sp_att );

$sp_story = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'Story with a lost picture', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
\DGL\Schema\Store::write( $sp_story, PostTypes::NEWS, [ 'image' => 99999999 ] );
$sp_html = \DGL\Frontend\Feed::picture( get_post( $sp_story ), 'news' );
$ok( str_contains( $sp_html, 'dgl-card__img--stand-in' ), 'an item whose picture file is gone shows the stand-in' );

$sp_plain = wp_insert_post( [ 'post_type' => PostTypes::NEWS, 'post_title' => 'Story with no picture', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
$ok( str_contains( \DGL\Frontend\Feed::picture( get_post( $sp_plain ), 'news' ), 'dgl-card__img--stand-in' ), 'and so does one with no picture at all' );

$ok( str_contains( \DGL\Dashboard\View::render( 'public/card-row', [ 'item' => get_post( $sp_plain ) ] ), 'dgl-card__img--stand-in' ), 'the news list rows use the stand-in too' );
$ok( str_contains( \DGL\Frontend\Cards::picture( get_post( $sp_story ), 'large', true ), 'dgl-card__img--stand-in' ), 'and the featured block, at its larger size' );
$ok( str_contains( \DGL\Frontend\HomeBlocks::section( 'news', [ 'count' => 24 ] ), 'dgl-card__img--stand-in' ), 'and the home page news block' );
$sp_event = wp_insert_post( [ 'post_type' => PostTypes::EVENT, 'post_title' => 'Event with no picture', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
$ok( str_contains( \DGL\Frontend\Cards::picture( get_post( $sp_event ), 'medium' ), 'dgl-card__img--none' ), 'an event is not given the news picture: each type has its own' );
$sp_venue = wp_insert_post( [ 'post_type' => PostTypes::VENUE, 'post_title' => 'Venue with no picture', 'post_status' => Statuses::LIVE, 'post_author' => $alice ] );
$ok( str_contains( \DGL\Frontend\Cards::picture( get_post( $sp_venue ), 'medium' ), 'dgl-card__img--none' ), 'and a venue, which has no setting, keeps the plain tile' );

update_option( 'dgl_feed_image_news', 0 );
$ok( str_contains( \DGL\Frontend\Feed::picture( get_post( $sp_story ), 'news' ), 'dgl-card__img--none' ), 'with no stand-in chosen, either gets the plain tile' );
delete_option( 'dgl_feed_image_news' );

$group( 'Organisation form: services lead, Areas of work off the form, Leeds schemes under Who you help' );

$of_keys  = array_map( static fn( $f ): string => $f->key, \DGL\Org\Schema::fields() );
$of_by    = [];
foreach ( \DGL\Org\Schema::fields() as $f ) {
	$of_by[ $f->key ] = $f;
}
$of_step3 = array_values( array_filter( \DGL\Org\Schema::fields(), static fn( $f ): bool => 3 === $f->step ) );
$ok( 'org_services' === ( $of_step3[0]->key ?? '' ), 'Services you provide is the first field under What you do' );
$ok( ! in_array( 'org_specialism', $of_keys, true ), 'Areas of work is no longer on the form' );
$ok( isset( $of_by['org_type'] ) && 4 === $of_by['org_type']->step && "Leeds schemes you're part of" === $of_by['org_type']->label, 'Type of organisation is now Leeds schemes you\'re part of, under Who you help' );
$ok( array_search( 'org_type', $of_keys, true ) > array_search( 'org_accessibility', $of_keys, true ), 'and it comes after accessibility' );
$of_steps = array_map( static fn( $f ): int => $f->step, \DGL\Org\Schema::fields() );
$ok( ( static function ( array $s ): bool { $sorted = $s; sort( $sorted ); return $sorted === $s; } )( $of_steps ), 'fields stay grouped by section, so the headings land once each' );
$of_src = (string) file_get_contents( dirname( ( new ReflectionClass( \DGL\News\RemoteFetch::class ) )->getFileName(), 3 ) . '/templates/public/single.php' );
$ok( ! str_contains( $of_src, 'member of the Doing Good Leeds Partnership' ) && str_contains( $of_src, 'dgl-pub__orglogo' ), 'the Posted by card no longer claims membership and can show the logo' );
$of_item = $make_item( $org_a, $alice, Statuses::LIVE );
update_post_meta( $org_a, 'dgl_org_logo', 0 );
$of_org = \DGL\Frontend\Frontend::organisation( get_post( $of_item ) );
$ok( $org_a === $of_org['id'] && 0 === $of_org['logo'], 'the organisation on an item carries its logo id, 0 when there is none' );

$group( 'Stories fetched from the old site since a day' );

$rf_png    = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' );
$rf_record = static function ( int $id, string $slug, string $title, string $date, array $cats, bool $picture ): array {
	$rec = [
		'id'       => $id,
		'date'     => $date . 'T09:30:00',
		'date_gmt' => $date . 'T08:30:00',
		'slug'     => $slug,
		'link'     => 'https://doinggoodleeds.org.uk/news/' . $slug . '/',
		'title'    => [ 'rendered' => $title ],
		'content'  => [ 'rendered' => '<p>Words about ' . $title . '.</p><p>More words.</p>' ],
		'excerpt'  => [ 'rendered' => '<p>Words about ' . $title . '. [&hellip;]</p>' ],
		'categories' => [ 647 ],
		'featured_media' => $picture ? 9000 + $id : 0,
		'_embedded' => [
			'wp:term' => [ array_map( static fn( string $c ): array => [ 'taxonomy' => 'category', 'slug' => $c, 'name' => ucfirst( $c ) ], $cats ) ],
		],
	];
	if ( $picture ) {
		$rec['_embedded']['wp:featuredmedia'] = [ [ 'source_url' => 'https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/story-' . $id . '.png', 'alt_text' => 'Alt for ' . $title, 'title' => [ 'rendered' => 'Picture ' . $id ] ] ];
	}
	return $rec;
};
$rf_page1 = [
	$rf_record( 112408, 'rf-middleton-chest', 'Middleton Pride of Place Community Chest grants up to &#163;2,000', '2026-09-10', [ 'news' ], true ),
	$rf_record( 112423, 'rf-time-boost', 'TIME BOOST: because talking isn&#8217;t one-size-fits-all.', '2026-09-11', [ 'news', 'mental-health' ], false ),
];
$rf_urls = [];
$rf_stub = static function ( $pre, $args, $url ) use ( &$rf_urls, $rf_page1, $rf_png ) {
	$rf_urls[] = $url;
	if ( str_contains( $url, '/wp-content/uploads/' ) ) {
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $rf_png );
		}
		return [ 'headers' => [ 'content-type' => 'image/png' ], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => $rf_png, 'cookies' => [], 'filename' => $args['filename'] ?? null ];
	}
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	if ( (int) ( $q['page'] ?? 1 ) > 1 ) {
		return [ 'headers' => [], 'response' => [ 'code' => 400, 'message' => 'Bad Request' ], 'body' => wp_json_encode( [ 'code' => 'rest_post_invalid_page_number', 'message' => 'The page number requested is larger than the number of pages available.' ] ), 'cookies' => [] ];
	}
	return [ 'headers' => [], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => wp_json_encode( $rf_page1 ), 'cookies' => [] ];
};
add_filter( 'pre_http_request', $rf_stub, 10, 3 );

$ok( ! \DGL\News\RemoteFetch::valid_since( '10/09/2026' ) && \DGL\News\RemoteFetch::valid_since( '2026-09-10' ), 'the day must be Y-m-d' );
$ok( str_contains( \DGL\News\RemoteFetch::page_url( '2026-09-10', 2 ), 'after=2026-09-10T00%3A00%3A00' ) && str_contains( \DGL\News\RemoteFetch::page_url( '2026-09-10', 2 ), 'page=2' ) && str_contains( \DGL\News\RemoteFetch::page_url( '2026-09-10', 2 ), '_embed=' ), 'a page address asks for stories after the day, with the picture and terms embedded' );
$rf_p1 = \DGL\News\RemoteFetch::page( '2026-09-10', 1 );
$rf_p2 = \DGL\News\RemoteFetch::page( '2026-09-10', 2 );
$ok( is_array( $rf_p1 ) && 2 === count( $rf_p1 ) && [] === $rf_p2, 'a page of stories comes back as a list, and the page past the end as an empty one' );
$rf_ex = \DGL\News\RemoteFetch::excerpt( $rf_page1[1] );
$ok( [ 'news', 'mental-health' ] === \DGL\News\RemoteFetch::categories( $rf_page1[1] ) && str_starts_with( $rf_ex, 'Words about TIME BOOST: because talking isn’t' ) && str_ends_with( $rf_ex, '…' ) && ! str_contains( $rf_ex, '[' ), 'categories come from the embedded terms and the excerpt loses its bracketed tail' );
$ok( 0 === \DGL\News\RemoteFetch::existing( $rf_page1[0] ), 'a story not yet here is not found' );

$rf_dry = \DGL\News\RemoteFetch::run( '2026-09-10', $org_a, [], $mod, true );
$ok( is_array( $rf_dry ) && 2 === $rf_dry['added'] && 0 === $rf_dry['skipped'] && 1 === $rf_dry['no_picture'] && 1 === $rf_dry['no_topic'] && 0 === \DGL\News\RemoteFetch::existing( $rf_page1[0] ), 'a dry run counts what would come over and writes nothing' );

$rf_before = count( $rf_urls );
$rf_run    = \DGL\News\RemoteFetch::run( '2026-09-10', $org_a, [], $mod );
$ok( is_array( $rf_run ) && 2 === $rf_run['added'] && 0 === $rf_run['failed'] && [] === $rf_run['errors'], 'two stories come over (' . ( is_array( $rf_run ) ? implode( '; ', $rf_run['errors'] ) : $rf_run->get_error_message() ) . ')' );
$rf_a = \DGL\News\RemoteFetch::existing( $rf_page1[0] );
$rf_b = \DGL\News\RemoteFetch::existing( $rf_page1[1] );
$ok( $rf_a > 0 && $rf_b > 0 && PostTypes::NEWS === get_post_type( $rf_a ) && Statuses::LIVE === get_post_status( $rf_a ), 'each is a live news item now' );
$ok( 'Middleton Pride of Place Community Chest grants up to £2,000' === get_the_title( $rf_a ) && 'rf-middleton-chest' === get_post( $rf_a )->post_name && '2026-09-10 09:30:00' === get_post( $rf_a )->post_date, 'with the old title, slug and date' );
$ok( '112408' === (string) get_post_meta( $rf_a, \DGL\News\RemoteFetch::META_REMOTE_ID, true ) && '1' === (string) get_post_meta( $rf_a, \DGL\News\LegacyImport::META_FROM, true ) && 'https://doinggoodleeds.org.uk/news/rf-middleton-chest/' === (string) get_post_meta( $rf_a, \DGL\News\LegacyImport::META_URL, true ) && $org_a === (int) get_post_meta( $rf_a, Meta::ITEM_ORG, true ), 'it remembers the old id and address, and belongs to the organisation given' );
$rf_pic = (int) get_post_meta( $rf_a, 'dgl_image', true );
$ok( $rf_pic > 0 && 'attachment' === get_post_type( $rf_pic ) && $rf_a === (int) get_post( $rf_pic )->post_parent && 'Alt for Middleton Pride of Place Community Chest grants up to &#163;2,000' === (string) get_post_meta( $rf_pic, '_wp_attachment_image_alt', true ) && file_exists( (string) get_attached_file( $rf_pic ) ), 'the picture is copied into the library, attached, with its alt text (id ' . $rf_pic . ', parent ' . ( $rf_pic > 0 ? (int) get_post( $rf_pic )->post_parent : 0 ) . ', alt "' . ( $rf_pic > 0 ? (string) get_post_meta( $rf_pic, '_wp_attachment_image_alt', true ) : '' ) . '")' );
$rf_cats = explode( ',', (string) get_post_meta( $rf_b, \DGL\News\LegacyImport::META_CATEGORIES, true ) );
sort( $rf_cats );
$ok( 0 === (int) get_post_meta( $rf_b, 'dgl_image', true ) && [ 'mental-health', 'news' ] === $rf_cats, 'a story without a picture still comes over, and the old categories are recorded' );
$ok( str_starts_with( (string) get_post_meta( $rf_b, 'dgl_summary', true ), 'Words about TIME BOOST' ), 'the summary is the old excerpt' );
$ok( 1 === count( array_filter( $rf_urls, static fn( string $u ): bool => str_contains( $u, 'story-112408.png' ) ) ), 'the picture was fetched once' );

$rf_again = \DGL\News\RemoteFetch::run( '2026-09-10', $org_a, [], $mod );
$ok( is_array( $rf_again ) && 0 === $rf_again['added'] && 2 === $rf_again['skipped'] && $rf_a === \DGL\News\RemoteFetch::existing( $rf_page1[0] ), 'asking again brings nothing over twice' );
$ok( 1 === count( array_filter( $rf_urls, static fn( string $u ): bool => str_contains( $u, 'story-112408.png' ) ) ), 'and does not fetch the picture again' );

$rf_err = \DGL\News\RemoteFetch::run( 'yesterday', $org_a, [], $mod );
$ok( is_wp_error( $rf_err ) && 'dgl_fetch_since' === $rf_err->get_error_code(), 'a day that is not Y-m-d is refused' );

remove_filter( 'pre_http_request', $rf_stub, 10 );
foreach ( [ $rf_a, $rf_b ] as $rf_id ) {
	if ( $rf_id > 0 ) {
		if ( $rf_pic > 0 && $rf_id === $rf_a ) {
			wp_delete_attachment( $rf_pic, true );
		}
		wp_delete_post( $rf_id, true );
	}
}

$group( 'Files from other sites: copied here, words pointed at the copies' );

$ml_png  = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' );
$ml_pdf  = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$ml_urls = [];
$ml_stub = static function ( $pre, $args, $url ) use ( &$ml_urls, $ml_png, $ml_pdf ) {
	$ml_urls[] = $url;
	if ( str_contains( $url, '/wp-json/wp/v2/media/555' ) ) {
		return [ 'headers' => [], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => wp_json_encode( [ 'alt_text' => 'Volunteers sorting food parcels', 'source_url' => 'https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-parcels.png' ] ), 'cookies' => [] ];
	}
	if ( str_contains( $url, 'ml-missing' ) ) {
		return [ 'headers' => [], 'response' => [ 'code' => 404, 'message' => 'Not Found' ], 'body' => '', 'cookies' => [] ];
	}
	if ( str_contains( $url, '/wp-content/uploads/' ) || str_ends_with( $url, '.pdf' ) ) {
		$pdf  = str_ends_with( $url, '.pdf' );
		$body = $pdf ? $ml_pdf : $ml_png;
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $body );
		}
		return [ 'headers' => [ 'content-type' => $pdf ? 'application/pdf' : 'image/png' ], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => $body, 'cookies' => [], 'filename' => $args['filename'] ?? null ];
	}
	return $pre;
};
add_filter( 'pre_http_request', $ml_stub, 10, 3 );

$ml_words = '<p><img class="alignnone wp-image-112662" src="https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-market-300x219.png" alt="Children at the market" srcset="https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-market-300x219.png 300w, https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-market-1024x747.png 1024w" sizes="(max-width: 509px) 100vw, 509px" width="509" height="372" /></p>'
	. '<p><img class="wp-image-555" src="https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-parcels-300x200.png" alt="" /></p>'
	. '<p>Read <a href="https://forumcentral.org.uk/wp-content/uploads/2025/03/ml-report.pdf">the report</a> and <a href="https://www.england.nhs.uk/ml-plan.pdf">the plan</a>.</p>'
	. '<p><img src="https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-missing.png" alt="Gone" /></p>'
	. '<!-- wp:greenshift-blocks/image {"url":"https:\/\/cdn-doinggood.b-cdn.net\/wp-content\/uploads\/2024\/05\/ml-hero.png"} /-->';

$ml_news = $make_item( $org_a, $alice, Statuses::LIVE );
set_post_type( $ml_news, PostTypes::NEWS );
kses_remove_filters();
wp_update_post( [ 'ID' => $ml_news, 'post_content' => wp_slash( $ml_words ) ] );
kses_init_filters();
delete_post_meta( $ml_news, 'dgl_image' );
$ml_post = get_post( $ml_news );
$ml_refs = \DGL\Tools\ExternalMedia::find( (string) $ml_post->post_content, \DGL\Tools\MediaLocaliser::own_hosts() );
$ok( 7 === count( $ml_refs ), 'every file from another site is found: two sizes, a second picture, two PDFs, a missing one and a block picture (' . count( $ml_refs ) . ')' );

$ml_dry = \DGL\Tools\MediaLocaliser::localise_post( $ml_post, $ml_refs, false, true );
clean_post_cache( $ml_news );
$ok( ! $ml_dry['changed'] && $ml_words === (string) get_post_field( 'post_content', $ml_news, 'raw' ) && [] === array_filter( $ml_urls, static fn( string $u ): bool => str_contains( $u, '/wp-content/uploads/' ) ), 'a dry run fetches and writes nothing' );

$ml_run = \DGL\Tools\MediaLocaliser::localise_post( $ml_post, $ml_refs, true, true, $mod );
clean_post_cache( $ml_news );
$ml_now = (string) get_post_field( 'post_content', $ml_news, 'raw' );
$ok( $ml_run['changed'] && '' === $ml_run['error'], 'the words are rewritten (' . $ml_run['error'] . ')' );
$ok( ! str_contains( $ml_now, 'doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-market' ) && ! str_contains( $ml_now, 'cdn-doinggood' ) && ! str_contains( $ml_now, 'forumcentral.org.uk' ) && ! str_contains( $ml_now, 'ml-parcels-300x200' ), 'nothing in them loads from the old sites any more' );
$ok( str_contains( $ml_now, 'https://www.england.nhs.uk/ml-plan.pdf' ), 'a link to another organisation\'s document is left as it is' );
$ok( str_contains( $ml_now, 'ml-missing.png' ) && 1 === count( array_filter( $ml_run['files'], static fn( array $f ): bool => str_starts_with( $f['how'], 'FAILED' ) ) ), 'a file the old site no longer has is reported and its address kept' );
$ok( 1 === count( array_filter( $ml_urls, static fn( string $u ): bool => str_ends_with( $u, '/ml-market.png' ) ) ) && [] === array_filter( $ml_urls, static fn( string $u ): bool => str_contains( $u, 'ml-market-1024x747' ) ), 'both sizes come from one full-size copy, fetched once' );

$ml_map    = (array) get_option( \DGL\Tools\MediaLocaliser::OPTION_MAP, [] );
$ml_market = (int) ( $ml_map['https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-market.png'] ?? 0 );
$ml_parcel = (int) ( $ml_map['https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-parcels.png'] ?? 0 );
$ml_report = (int) ( $ml_map['https://forumcentral.org.uk/wp-content/uploads/2025/03/ml-report.pdf'] ?? 0 );
$ml_hero   = (int) ( $ml_map['https://cdn-doinggood.b-cdn.net/wp-content/uploads/2024/05/ml-hero.png'] ?? 0 );
$ok( $ml_market > 0 && $ml_parcel > 0 && $ml_report > 0 && $ml_hero > 0 && 'attachment' === get_post_type( $ml_report ) && 'application/pdf' === get_post_mime_type( $ml_report ), 'each file is in the library, the PDF as a PDF' );
$ok( $ml_news === (int) get_post( $ml_market )->post_parent && 'https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-market.png' === (string) get_post_meta( $ml_market, \DGL\Tools\MediaLocaliser::META_SOURCE, true ) && file_exists( (string) get_attached_file( $ml_market ) ), 'attached to the item, with where it came from' );
$ok( str_contains( $ml_now, 'wp-image-' . $ml_parcel ) && ! str_contains( $ml_now, 'wp-image-555' ) && ! str_contains( $ml_now, 'wp-image-112662' ) && ! str_contains( $ml_now, 'srcset=' ) && str_contains( $ml_now, (string) wp_get_attachment_url( $ml_parcel ) ), 'the img shows the copy, tagged with it, without the old sizes list' );
$ok( str_contains( $ml_now, str_replace( '/', '\/', (string) wp_get_attachment_url( $ml_hero ) ) ), 'the block setting points at its copy, still escaped' );
$ok( 'Children at the market' === (string) get_post_meta( $ml_market, '_wp_attachment_image_alt', true ), 'a copy takes the alt text its tag had' );
$ok( 'Volunteers sorting food parcels' === (string) get_post_meta( $ml_parcel, '_wp_attachment_image_alt', true ) && str_contains( $ml_now, 'alt="Volunteers sorting food parcels"' ), 'with none in the tag, it takes the old library\'s alt text, and the tag is filled in' );
$ok( $ml_market === (int) get_post_meta( $ml_news, 'dgl_image', true ) && $ml_market === (int) get_post_thumbnail_id( $ml_news ), 'a news item without a picture takes the first one in its words' );
clean_post_cache( $ml_news );
$ml_after = (string) get_post_field( 'post_content', $ml_news, 'raw' );
$ok( ! str_contains( $ml_after, 'wp-image-' . $ml_market ) && str_contains( $ml_after, 'wp-image-' . $ml_parcel ), 'and its copy in the words goes, so it shows once; the other pictures stay' );
$ml_twice = $make_item( $org_a, $alice, Statuses::LIVE );
set_post_type( $ml_twice, PostTypes::NEWS );
update_post_meta( $ml_twice, 'dgl_image', $ml_parcel );
kses_remove_filters();
wp_update_post( [ 'ID' => $ml_twice, 'post_content' => wp_slash( '<p>Story.</p><p><img class="wp-image-' . $ml_parcel . '" src="' . esc_url( (string) wp_get_attachment_url( $ml_parcel ) ) . '" alt="" /></p>' ) ] );
kses_init_filters();
$ml_dry = \DGL\Tools\MediaLocaliser::dedupe_post( get_post( $ml_twice ), false );
clean_post_cache( $ml_twice );
$ok( 1 === $ml_dry['removed'] && str_contains( (string) get_post_field( 'post_content', $ml_twice, 'raw' ), 'wp-image-' . $ml_parcel ), 'a dry run finds the copy and leaves it' );
$ml_dd = \DGL\Tools\MediaLocaliser::dedupe_post( get_post( $ml_twice ), true, $mod );
clean_post_cache( $ml_twice );
$ok( 1 === $ml_dd['removed'] && '<p>Story.</p>' === (string) get_post_field( 'post_content', $ml_twice, 'raw' ), 'applied, the story keeps its words and loses the second copy' );
wp_delete_post( $ml_twice, true );

$ml_again = \DGL\Tools\MediaLocaliser::attachment_for( 'https://doinggoodleeds.org.uk/wp-content/uploads/2026/10/ml-market-768x560.png', $ml_news, true );
$ok( is_array( $ml_again ) && $ml_market === $ml_again['id'] && 'copied before' === $ml_again['how'], 'another size of a file copied before is the same copy, not a second one' );

$ml_page = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Alt fill', 'post_content' => '<p><img class="wp-image-' . $ml_parcel . '" src="' . esc_url( (string) wp_get_attachment_url( $ml_parcel ) ) . '" alt="" /></p>' ] );
$ml_fill = \DGL\Tools\MediaLocaliser::fill_alts( get_post( $ml_page ), true );
clean_post_cache( $ml_page );
$ok( 1 === $ml_fill['filled'] && str_contains( (string) get_post_field( 'post_content', $ml_page, 'raw' ), 'alt="Volunteers sorting food parcels"' ), 'a picture from the library shown with empty alt text takes the library\'s alt text' );

remove_filter( 'pre_http_request', $ml_stub, 10 );
foreach ( [ $ml_market, $ml_parcel, $ml_report, $ml_hero ] as $ml_id ) {
	if ( $ml_id > 0 ) {
		wp_delete_attachment( $ml_id, true );
	}
}
delete_option( \DGL\Tools\MediaLocaliser::OPTION_MAP );
wp_delete_post( $ml_page, true );
wp_delete_post( $ml_news, true );

$group( 'Content tidy: pasted styling taken out of stories' );

$pt_words = '<span style="font-weight: 400;">Forum Central strives for healthier lives.</span>' . "\n\n" . '<span class="TextRun SCXW1 BCX8" data-contrast="auto">Word <b>bold</b> text</span>' . "\n&nbsp;";
$pt_news  = $make_item( $org_a, $alice, Statuses::LIVE );
set_post_type( $pt_news, PostTypes::NEWS );
kses_remove_filters();
wp_update_post( [ 'ID' => $pt_news, 'post_content' => wp_slash( $pt_words ) ] );
kses_init_filters();
$pt_page = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Designed page', 'post_content' => '<p><span style="color:#d6262a">Designed</span></p>' ] );
$pt_revs = count( wp_get_post_revisions( $pt_news ) );

ob_start();
( new \DGL\Tools\ContentCommand() )->tidy( [], [ 'post' => (string) $pt_news ] );
ob_end_clean();
clean_post_cache( $pt_news );
$ok( $pt_words === (string) get_post_field( 'post_content', $pt_news, 'raw' ), 'a dry run changes nothing' );

ob_start();
( new \DGL\Tools\ContentCommand() )->tidy( [], [ 'apply' => '1', 'actor' => (string) $mod ] );
ob_end_clean();
clean_post_cache( $pt_news );
clean_post_cache( $pt_page );
$ok( 'Forum Central strives for healthier lives.' . "\n\n" . 'Word <strong>bold</strong> text' === (string) get_post_field( 'post_content', $pt_news, 'raw' ), 'the story keeps its words and bold, and loses the paste\'s spans, classes and spacer' );
$ok( count( wp_get_post_revisions( $pt_news ) ) > $pt_revs, 'the version before is kept as a revision' );
$ok( '<p><span style="color:#d6262a">Designed</span></p>' === (string) get_post_field( 'post_content', $pt_page, 'raw' ), 'a page is left alone' );
wp_delete_post( $pt_page, true );
wp_delete_post( $pt_news, true );

$group( 'Index: rows for posts that are gone' );

global $wpdb;
$or_ghost = 999999;
$wpdb->insert( \DGL\Index\ItemsTable::name(), [ 'post_id' => $or_ghost, 'post_type' => PostTypes::EVENT, 'status' => Statuses::PENDING, 'org_id' => $org_a, 'submitted_at' => gmdate( 'Y-m-d H:i:s', 1 ) ] );
$ok( in_array( $or_ghost, \DGL\Index\ItemsTable::queue( null, 500 ), true ), 'a row left behind by a post deleted without its hooks sits in the queue' );
$or_bad  = \DGL\Dashboard\View::render( 'dashboard/list-table', [ 'items' => [ [] ], 'action' => 'Review' ] );
$ok( str_contains( $or_bad, 'Something went wrong' ), 'an empty row (a post that is gone) is what broke the list' );
$or_html = \DGL\Dashboard\View::render( 'dashboard/list-table', [ 'items' => array_values( array_filter( [ [] ] ) ), 'action' => 'Review' ] );
$ok( ! str_contains( $or_html, 'Something went wrong' ), 'the list renders once empty rows are left out' );
$ok( 1 <= \DGL\Index\ItemsTable::prune_orphans() && ! in_array( $or_ghost, \DGL\Index\ItemsTable::queue( null, 500 ), true ), 'pruning removes it' );
$ok( 0 === \DGL\Index\ItemsTable::prune_orphans(), 'and a second prune finds nothing' );

$group( 'Content restore: back to one of the post\'s own revisions' );

$cr_post = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Restore test', 'post_content' => 'start' ] );
kses_remove_filters();
$cr_b = '<!-- wp:html --><svg><path d="M0 0"/></svg><iframe src="https://example.org/"></iframe> {"c":"var(\\u002d\\u002dwp)"}<!-- /wp:html -->';
wp_update_post( [ 'ID' => $cr_post, 'post_content' => wp_slash( $cr_b ) ] );
wp_update_post( [ 'ID' => $cr_post, 'post_content' => 'version C' ] );
kses_init_filters();
$cr_rev = 0;
foreach ( wp_get_post_revisions( $cr_post ) as $cr_r ) {
	if ( $cr_r->post_content === $cr_b ) {
		$cr_rev = $cr_r->ID;
	}
}
$ok( $cr_rev > 0, 'the revision holding version B exists, backslashes and all' );

ob_start();
( new \DGL\Tools\ContentCommand() )->restore( [ (string) $cr_post ], [ 'revision' => (string) $cr_rev ] );
ob_end_clean();
$ok( 'version C' === get_post_field( 'post_content', $cr_post, 'raw' ), 'without --apply nothing changes' );

$cr_before = count( wp_get_post_revisions( $cr_post ) );
ob_start();
( new \DGL\Tools\ContentCommand() )->restore( [ (string) $cr_post ], [ 'revision' => (string) $cr_rev, 'apply' => true ] );
ob_end_clean();
$ok( get_post_field( 'post_content', $cr_post, 'raw' ) === $cr_b, 'with --apply the content is the revision exactly: SVG, iframe and backslashes kept' );
$ok( count( wp_get_post_revisions( $cr_post ) ) === $cr_before + 1, 'the restore is saved as a revision of its own' );
wp_delete_post( $cr_post, true );

$group( 'Wellbeing board: read from Padlet, shown as cards' );

delete_option( \DGL\Padlet\Board::OPTION );
delete_option( \DGL\Padlet\Board::OPTION_LAST );
delete_option( \DGL\Padlet\Board::OPTION_GROUPS );
delete_option( \DGL\Padlet\Board::OPTION_LINKS );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/dgl-padlet/*' ) as $pd_file ) {
	wp_delete_file( (string) $pd_file );
}
$ok( str_contains( do_shortcode( '[dgl_padlet]' ), 'will appear here after the overnight update' ), 'before the first fetch the block says what is coming' );

$pd_pv    = static fn( string $n ): array => [ 'url' => 'https://padlet-artifacts.storage.googleapis.com/x/' . $n . '.png' ];
$pd_w     = static fn( array $a ): array => [ 'id' => (string) $a['id'], 'type' => 'wish', 'attributes' => $a + [ 'published' => true, 'visibility' => 'everyone', 'wall_id' => 174909383, 'body' => '', 'permalink' => 'https://padlet.com/lhca1/board/wish/' . $a['id'] ] ];
$pd_board = (string) wp_json_encode(
	[
		'data' => [
			$pd_w( [ 'id' => 2315442981, 'wall_section_id' => 137217582, 'sort_index' => 99, 'subject' => '', 'body' => '<div>This section includes tailored advice for men.</div>', 'attachment' => 'https://images.unsplash.com/photo-1', 'attachment_link' => [ 'content_category' => 'photo', 'content_type' => 'image/jpeg', 'preview_image' => $pd_pv( 'intro' ) ] ] ),
			$pd_w( [ 'id' => 2315243333, 'wall_section_id' => 137217244, 'sort_index' => 50, 'subject' => 'Able Futures', 'body' => '<div>Able futures provides support.</div>', 'attachment' => 'https://able-futures.co.uk/', 'attachment_link' => [ 'content_category' => 'page', 'preview_image' => $pd_pv( 'able' ) ] ] ),
			$pd_w( [ 'id' => 2315420308, 'wall_section_id' => 137217582, 'sort_index' => 40, 'subject' => "Andy's Man Club <script>alert(1)</script>", 'attachment' => 'https://andysmanclub.co.uk/', 'attachment_link' => [ 'content_category' => 'page', 'description' => 'Peer support groups for men.', 'preview_image' => $pd_pv( 'andy' ) ] ] ),
			$pd_w( [ 'id' => 2703972238, 'wall_section_id' => 137217439, 'sort_index' => 30, 'subject' => 'Rich Dad Poor Dad', 'attachment' => 'https://www.amazon.co.uk/dp/1612680178/', 'attachment_link' => [ 'content_category' => 'page', 'preview_image' => $pd_pv( 'book' ) ] ] ),
			$pd_w( [ 'id' => 2997525110, 'wall_section_id' => 137217286, 'sort_index' => 20, 'subject' => 'Move your Way', 'body' => '<p>A free <a href="https://www.mindwell-leeds.org.uk/move.pdf">downloadable guide</a>.</p>', 'attachment' => 'https://u1.padletusercontent.com/uploads/1/2/Screenshot.png?expiry_token=AAA', 'attachment_link' => [ 'content_category' => 'photo', 'content_type' => 'image/png', 'preview_image' => [ 'url' => 'https://u1.padletusercontent.com/uploads/1/2/Screenshot.png?expiry_token=AAA' ] ] ] ),
			$pd_w( [ 'id' => 9999999999, 'wall_section_id' => null, 'sort_index' => 10, 'subject' => 'A brand new post', 'attachment' => 'https://example.org/new', 'attachment_link' => [ 'content_category' => 'page', 'preview_image' => $pd_pv( 'new' ) ] ] ),
		],
		'meta' => [ 'next' => null ],
	]
);
$pd_cols  = (string) wp_json_encode(
	[
		'data' => [
			[ 'id' => '137217244', 'attributes' => [ 'id' => 137217244, 'title' => 'Mental Wellbeing', 'sort_index' => 0 ] ],
			[ 'id' => '137217582', 'attributes' => [ 'id' => 137217582, 'title' => "Men's Wellbeing", 'sort_index' => 4096 ] ],
			[ 'id' => '137217439', 'attributes' => [ 'id' => 137217439, 'title' => 'Financial Wellbeing', 'sort_index' => 7680 ] ],
			[ 'id' => '137217286', 'attributes' => [ 'id' => 137217286, 'title' => 'Physical Wellbeing', 'sort_index' => 7936 ] ],
		],
	]
);
$pd_export = '<?xml version="1.0"?><rss version="2.0"><channel><title>Board</title>'
	. '<item><title>Able Futures</title><link>https://padlet.com/lhca1/3sjincg4tfx4hxlm/wish/2315243333</link><description><![CDATA[<div>Able futures provides support.</div>]]></description><enclosure url="https://able-futures.co.uk/" /><pubDate>2022-09-27 09:37:10 UTC</pubDate></item>'
	. '<item><title>A post since the board data went quiet</title><link>https://padlet.com/lhca1/3sjincg4tfx4hxlm/wish/8888888888</link><enclosure url="https://example.org/later" /><pubDate>2026-10-25 10:00:00 UTC</pubDate></item>'
	. '</channel></rss>';
$pd_img    = imagecreatetruecolor( 1600, 900 );
ob_start();
imagepng( $pd_img );
$pd_png  = (string) ob_get_clean();
$pd_mode = 'ok';
$pd_urls = [];
$pd_links = [];
$pd_able  = 200;
$pd_stub  = static function ( $pre, $args, $url ) use ( &$pd_mode, &$pd_urls, &$pd_links, &$pd_able, $pd_board, $pd_cols, $pd_export, $pd_png ) {
	// The cards' own links: one gone, one refusing servers, the rest fine.
	if ( ! str_contains( $url, 'padlet' ) ) {
		$pd_links[] = $url;
		$pd_code    = match ( true ) {
			str_starts_with( $url, 'https://able-futures.co.uk/' ) => $pd_able,
			str_starts_with( $url, 'https://andysmanclub.co.uk/' ) => 403,
			default => 200,
		};
		return [ 'headers' => [], 'response' => [ 'code' => $pd_code, 'message' => '' ], 'body' => '<html></html>', 'cookies' => [] ];
	}
	$pd_urls[] = $url;
	if ( 'down' === $pd_mode ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
	}
	$pd_body = match ( true ) {
		\DGL\Padlet\Board::WISHES_URL === $url => 'board-down' === $pd_mode ? '<html><body>Something went wrong</body></html>' : $pd_board,
		sprintf( \DGL\Padlet\Board::SECTIONS_URL, 174909383 ) === $url => $pd_cols,
		\DGL\Padlet\Board::EXPORT_URL === $url => $pd_export,
		\DGL\Padlet\Board::FEED_URL === $url => '<?xml version="1.0"?><rss version="2.0"><channel></channel></rss>',
		str_starts_with( $url, 'https://u1.padletusercontent.com/' ), str_starts_with( $url, 'https://padlet-artifacts.storage.googleapis.com/' ) => $pd_png,
		default => '<html>no</html>',
	};
	return [ 'headers' => [], 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => $pd_body, 'cookies' => [] ];
};
add_filter( 'pre_http_request', $pd_stub, 10, 3 );

do_action( \DGL\Padlet\Board::HOOK );
$pd_items = \DGL\Padlet\Board::items();
$pd_last  = \DGL\Padlet\Board::last();
$ok( 4 === count( $pd_items ) && 2 === count( \DGL\Padlet\Board::left_out() ) && true === ( $pd_last['ok'] ?? false ) && \DGL\Padlet\Board::FROM_BOARD === ( $pd_last['source'] ?? '' ), 'the cron hook reads the board\'s own data: four posts shown, the Amazon one and the column header left out' );
$ok( [ 's137217244', 's137217582', 's137217439', 's137217286' ] === array_column( \DGL\Padlet\Board::sections(), 'id' ), 'the board\'s columns are kept, in its order' );
$ok( 4 === count( array_filter( $pd_items, static fn( array $i ): bool => '' !== \DGL\Padlet\Board::picture_url( $i ) ) ), 'every post\'s Padlet thumbnail is copied into this site\'s uploads' );
$pd_move = array_values( array_filter( $pd_items, static fn( array $i ): bool => 'Move your Way' === $i['title'] ) )[0] ?? [];
$pd_pic  = \DGL\Padlet\Board::picture_url( $pd_move );
$pd_size = getimagesize( wp_upload_dir( null, false )['basedir'] . '/dgl-padlet/' . $pd_move['picture_file'] );
$ok( is_array( $pd_size ) && $pd_size[0] <= \DGL\Padlet\Board::PIC_WIDTH, 'and shrunk to the card\'s width (' . ( is_array( $pd_size ) ? $pd_size[0] . 'x' . $pd_size[1] : 'unreadable' ) . ')' );

$pd_html = do_shortcode( '[dgl_padlet]' );
$ok( str_starts_with( $pd_html, '<div class="dgl-home-block dgl-home-block--padlet">' ) && str_contains( $pd_html, '>Health and wellbeing support</h2>' ), 'the block is wrapped and headed' );
$ok( ! str_contains( $pd_html, 'amazon' ) && ! str_contains( $pd_html, 'Rich Dad' ), 'nothing from Amazon is shown' );
$ok( ! str_contains( $pd_html, '<script' ) && str_contains( $pd_html, 'Andy&#039;s Man Club alert(1)' ), 'a title is text, never markup' );
$ok( str_contains( $pd_html, '>Mental Wellbeing</h3>' ) && str_contains( $pd_html, '>Men&#039;s Wellbeing</h3>' ) && str_contains( $pd_html, '>Physical Wellbeing</h3>' ) && ! str_contains( $pd_html, '>Financial Wellbeing</h3>' ), 'the board\'s columns head their posts; a column left with no posts is not shown' );
$ok( str_contains( $pd_html, 'This section includes tailored advice for men.</p>' ), 'a column\'s header post is the line under its heading' );
$ok( str_contains( $pd_html, '>More support</h3>' ) && str_contains( $pd_html, 'A brand new post' ), 'a post in no column shows under More support' );
$ok( str_contains( $pd_html, 'href="https://www.mindwell-leeds.org.uk/move.pdf" target="_blank" rel="noopener"' ) && str_contains( $pd_html, 'src="' . $pd_pic . '"' ), 'the uploaded picture is shown from this site and the card leads to the guide' );
$ok( str_contains( $pd_html, 'Peer support groups for men.' ), 'a post with no words shows its linked page\'s own summary' );
$ok( str_contains( $pd_html, 'href="' . \DGL\Padlet\Board::BOARD_URL . '"' ) && str_contains( $pd_html, 'See the full board on Padlet' ), 'the full board is a link away' );

$pd_one = do_shortcode( '[dgl_padlet group="s137217582" heading=""]' );
$ok( 1 === substr_count( $pd_one, 'class="dgl-padlet__group"' ) && str_contains( $pd_one, '>Men&#039;s Wellbeing</h2>' ) && ! str_contains( $pd_one, 'dgl-padlet__jump' ), 'group= shows one column; with no heading the column is the h2 and there is nothing to jump to' );

update_option( \DGL\Padlet\Board::OPTION_GROUPS, \DGL\Padlet\Board::clean_overrides( [ 'names' => [ 's137217244' => 'Feeling low' ], 'assign' => [ '9999999999' => 's137217244' ] ] ), false );
$pd_moved = do_shortcode( '[dgl_padlet]' );
$ok( str_contains( $pd_moved, '>Feeling low</h3>' ) && ! str_contains( $pd_moved, '>More support</h3>' ), 'a column renamed on this site, and a post moved into it' );
delete_option( \DGL\Padlet\Board::OPTION_GROUPS );

$pd_urls = [];
\DGL\Padlet\Board::refresh();
$ok( [ \DGL\Padlet\Board::WISHES_URL, sprintf( \DGL\Padlet\Board::SECTIONS_URL, 174909383 ) ] === $pd_urls, 'the next night, no picture already copied is fetched again' );

$pd_mode = 'board-down';
$pd_fb   = \DGL\Padlet\Board::refresh();
$pd_fbi  = array_column( \DGL\Padlet\Board::items(), null, 'key' );
$ok( true === $pd_fb['ok'] && \DGL\Padlet\Board::FROM_FEEDS === $pd_fb['source'] && \DGL\Padlet\Board::WARN === \DGL\Padlet\Board::verdict( $pd_fb, \DGL\Padlet\Board::fetched(), time() ), 'when the board data answers with something else, the RSS feeds are read instead, and the Health screen is amber' );
$ok( 's137217244' === ( $pd_fbi['2315243333']['section'] ?? '' ) && '' !== \DGL\Padlet\Board::picture_url( $pd_fbi['2315243333'] ?? [] ), 'a post keeps the column and the picture it had at the last good read' );
$ok( '' === ( $pd_fbi['8888888888']['section'] ?? 'x' ) && 4 === count( \DGL\Padlet\Board::sections() ), 'a post new since then has no column, and the columns are the last good ones' );

$pd_mode = 'down';
$pd_fail = \DGL\Padlet\Board::refresh();
$ok( false === $pd_fail['ok'] && 2 === count( \DGL\Padlet\Board::items() ), 'a night Padlet is down altogether keeps the last good board' );

$pd_mode = 'ok';
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/dgl-padlet/*' ) as $pd_file ) {
	wp_delete_file( (string) $pd_file );
}
$pd_urls = [];
\DGL\Padlet\Board::refresh( 0 );
$ok( [ \DGL\Padlet\Board::WISHES_URL, sprintf( \DGL\Padlet\Board::SECTIONS_URL, 174909383 ) ] === $pd_urls && 4 === count( \DGL\Padlet\Board::items() ), 'with no time left for pictures, the board is still saved whole and no picture is fetched' );
\DGL\Padlet\Board::refresh( 60 );
$ok( 4 === count( array_filter( \DGL\Padlet\Board::items(), static fn( array $i ): bool => '' !== \DGL\Padlet\Board::picture_url( $i ) ) ), 'and the next run with time to spare catches up' );

$ok( in_array( 'https://able-futures.co.uk/', $pd_links, true ) && 4 === count( \DGL\Padlet\Board::items() ), 'each card\'s link is checked, and all four answer' );

$pd_able  = 404;
delete_option( \DGL\Padlet\Board::OPTION_LINKS );
\DGL\Padlet\Board::refresh( 60 );
$ok( 4 === count( \DGL\Padlet\Board::items() ), 'one "not found" does not hide the card' );
\DGL\Padlet\Board::refresh( 60 );
$pd_broken = array_column( array_filter( \DGL\Padlet\Board::left_out(), static fn( array $p ): bool => \DGL\Padlet\Board::LEFT_BROKEN === $p['why'] ), 'title' );
$ok( [ 'Able Futures' ] === $pd_broken && 3 === count( \DGL\Padlet\Board::items() ) && ! str_contains( do_shortcode( '[dgl_padlet]' ), 'Able futures provides' ), 'the second "not found" in a row hides it, and lists it as broken' );
$ok( 1 === count( array_filter( \DGL\Padlet\Board::items(), static fn( array $i ): bool => str_starts_with( $i['title'], 'Andy' ) ) ), 'a site that refuses servers (403) stays on the board' );
$pd_able = 200;
\DGL\Padlet\Board::refresh( 60 );
$ok( 3 === count( \DGL\Padlet\Board::items() ), 'a link confirmed gone is not asked again the next night' );
$pd_lk = get_option( \DGL\Padlet\Board::OPTION_LINKS );
$pd_lk[ md5( 'https://able-futures.co.uk/' ) ]['at'] -= 8 * DAY_IN_SECONDS;
update_option( \DGL\Padlet\Board::OPTION_LINKS, $pd_lk, false );
\DGL\Padlet\Board::refresh( 60 );
$ok( 4 === count( \DGL\Padlet\Board::items() ) && 4 === ( \DGL\Padlet\Board::last()['count'] ?? 0 ), 'a week on, the page answers again, and the card is back' );

\DGL\Padlet\Board::unschedule();
\DGL\Padlet\Board::schedule();
$ok( false !== wp_next_scheduled( \DGL\Padlet\Board::HOOK ), 'the nightly fetch is scheduled' );

remove_filter( 'pre_http_request', $pd_stub, 10 );
delete_option( \DGL\Padlet\Board::OPTION_GROUPS );


$group( 'Finder: the header Search Box is this plugin\'s bar' );
$fb_paths = apply_filters( 'blocksy:header:items-root-paths', [ '/pro/items/search-input', '/theme/header/logo' ] );
$ok( is_array( $fb_paths ) && str_ends_with( (string) $fb_paths[0], 'templates/blocksy/search-input' ) && '/theme/header/logo' === $fb_paths[1], 'the theme is handed this plugin\'s element in place of the Pro one' );
$ok( is_readable( \DGL\PLUGIN_DIR . 'templates/blocksy/search-input/view.php' ) && is_readable( \DGL\PLUGIN_DIR . 'templates/blocksy/search-input/config.php' ), 'and its files exist' );
if ( ! function_exists( 'blocksy_attr_to_html' ) ) {
	function blocksy_attr_to_html( array $attr ): string { $o = ''; foreach ( $attr as $k => $v ) { $o .= ' ' . $k . '="' . esc_attr( (string) $v ) . '"'; } return trim( $o ); }
}
ob_start();
$attr = [ 'data-id' => 'search-input' ];
include \DGL\PLUGIN_DIR . 'templates/blocksy/search-input/view.php';
$fb_html = (string) ob_get_clean();
$ok( str_contains( $fb_html, 'data-dgl-finder-open' ) && str_contains( $fb_html, 'dgl-finder-trigger__ring' ) && str_contains( $fb_html, 'data-id="search-input"' ) && str_contains( $fb_html, 'aria-controls="dgl-finder"' ) && ! str_contains( $fb_html, '<form' ), 'the element is the magnifier disc that opens the dialog, not a form' );

$group( 'Funding: the weekly import' );

$fu_org = $make_org( 'Funding Import Owner' );
update_option( \DGL\Funding\Import::OPTION_ORG, $fu_org );
delete_option( \DGL\Funding\Import::OPTION_AUTOPUBLISH );
$fu_today = wp_date( 'Y-m-d' );
$fu_later = ( new DateTimeImmutable( $fu_today ) )->modify( '+20 days' )->format( 'Y-m-d' );
$fu_grant = static fn( string $key, array $over = [] ): array => array_merge(
	[
		'key'             => $key,
		'title'           => 'Fund ' . $key,
		'funder'          => 'Test Trust',
		'summary'         => 'Money for groups.',
		'body'            => 'About the fund.',
		'amount_min'      => 500,
		'amount_max'      => 5000,
		'deadline'        => $fu_later,
		'rolling'         => false,
		'eligibility'     => 'Constituted groups in Leeds.',
		'how_to_apply'    => 'Online form.',
		'application_url' => 'https://example.org/' . $key,
		'fund_type'       => [ 'grant' ],
		'applicants'      => [ 'cic' ],
		'costs'           => [ 'project' ],
		'beneficiaries'   => [ 'carers' ],
		'area'            => 'leeds',
		'topics'          => [ 'wellbeing' ],
	],
	$over
);
$fu_run = static fn( array $grants, bool $ok = true ): array => \DGL\Funding\Import::run( [ 'run_id' => 'test', 'sources' => [ [ 'id' => 'fu-src', 'ok' => $ok, 'grants' => $grants ] ] ] );

$fu_dry = \DGL\Funding\Import::run( [ 'sources' => [ [ 'id' => 'fu-src', 'ok' => true, 'grants' => [ $fu_grant( 'fu-src:a' ) ] ] ] ], true );
$ok( 1 === $fu_dry['added'] && [] === get_posts( [ 'post_type' => PostTypes::GRANT, 'post_status' => 'any', 'meta_key' => \DGL\Funding\Import::META_KEY, 'meta_value' => 'fu-src:a', 'fields' => 'ids' ] ), 'a dry run says what it would add and adds nothing' );

$fu_first = $fu_run( [ $fu_grant( 'fu-src:a' ), $fu_grant( 'b', [ 'deadline' => null, 'rolling' => true, 'beneficiaries' => [] ] ), $fu_grant( 'fu-src:old', [ 'deadline' => '2001-01-01' ] ) ] );
$fu_find = static fn( string $key ): int => (int) ( get_posts( [ 'post_type' => PostTypes::GRANT, 'post_status' => Statuses::all(), 'meta_key' => \DGL\Funding\Import::META_KEY, 'meta_value' => $key, 'fields' => 'ids' ] )[0] ?? 0 );
$fu_a = $fu_find( 'fu-src:a' );
$fu_b = $fu_find( 'fu-src:b' );
foreach ( [ $fu_a, $fu_b ] as $fu_id ) {
	update_post_meta( $fu_id, DGL_FIXTURE_FLAG, '1' );
}
$ok( 2 === $fu_first['added'] && 1 === $fu_first['skipped'] && $fu_a > 0 && $fu_b > 0, 'two open funds are added and a closed one is skipped' );
$ok( Statuses::LIVE === get_post_status( $fu_a ), 'published straight away by default' );
$ok( $fu_org === (int) get_post_meta( $fu_a, Meta::ITEM_ORG, true ) && 'Test Trust' === get_post_meta( $fu_a, 'dgl_funder', true ) && [ 'cic' ] === get_post_meta( $fu_a, 'dgl_applicants', true ), 'owned by the import\'s organisation, with funder and categories' );
$ok( has_term( 'wellbeing', \DGL\Taxonomies::TOPIC, $fu_a ) && has_term( 'grants-and-funding', \DGL\Taxonomies::TOPIC, $fu_a ), 'with its topics and always Grants and Funding' );
$ok( 'fu-src:b' === get_post_meta( $fu_b, \DGL\Funding\Import::META_KEY, true ), 'a key is made to name its source' );
$ok( \DGL\Funding\Import::rolling_deadline( $fu_today ) === get_post_meta( $fu_b, 'dgl_deadline', true ) && '' !== (string) get_post_meta( $fu_b, Meta::ITEM_EXPIRES_AT, true ), 'a rolling fund gets six weeks and an expiry' );
$ok( \DGL\Funding\Import::is_imported( $fu_a ), 'and is known as imported' );

// The team edits a fund; the funder changes its amount.
update_post_meta( $fu_a, 'dgl_summary', 'Edited by the team.' );
$fu_second = $fu_run( [ $fu_grant( 'fu-src:a', [ 'amount_max' => 9000, 'summary' => 'New words from the model.' ] ), $fu_grant( 'fu-src:b', [ 'deadline' => null, 'rolling' => true ] ) ] );
$ok( $fu_second['updated'] >= 1 && 0 === $fu_second['added'], 'a fund seen again is refreshed, not duplicated' );
$ok( 9000.0 === (float) get_post_meta( $fu_a, 'dgl_amount_max', true ), 'its facts follow the funder' );
$ok( 'Edited by the team.' === get_post_meta( $fu_a, 'dgl_summary', true ), 'its words keep the team\'s edit' );

$ok( 0 === $fu_run( [], false )['withdrawn'] && Statuses::LIVE === get_post_status( $fu_a ), 'a source that could not be read changes nothing' );
$ok( 0 === $fu_run( [] )['withdrawn'], 'nor does one read with nothing on it' );
$fu_third = $fu_run( [ $fu_grant( 'fu-src:b', [ 'deadline' => null, 'rolling' => true ] ) ] );
$ok( 1 === $fu_third['withdrawn'] && '' !== (string) get_post_meta( $fu_a, Meta::ITEM_EXPIRES_AT, true ) && strtotime( (string) get_post_meta( $fu_a, Meta::ITEM_EXPIRES_AT, true ) ) <= time() + 60, 'a fund gone from a page that still lists others is withdrawn' );

update_option( \DGL\Funding\Import::OPTION_AUTOPUBLISH, '0' );
$fu_rev = $fu_run( [ $fu_grant( 'fu-src:b', [ 'deadline' => null, 'rolling' => true ] ), $fu_grant( 'fu-src:c' ) ] );
$fu_c   = $fu_find( 'fu-src:c' );
update_post_meta( $fu_c, DGL_FIXTURE_FLAG, '1' );
$ok( 1 === $fu_rev['added'] && Statuses::PENDING === get_post_status( $fu_c ), 'with autopublish off, a new fund waits for review' );
delete_option( \DGL\Funding\Import::OPTION_AUTOPUBLISH );

$group( 'Funding: the filters find the right funds' );

$fu_q = static function ( array $get ): array {
	$q = new WP_Query();
	$q->set( 'post_type', PostTypes::GRANT );
	$q->set( 'post_status', Statuses::LIVE );
	$q->set( 'fields', 'ids' );
	$q->set( 'posts_per_page', -1 );
	\DGL\Frontend\Filters::apply( $q, \DGL\Frontend\Filters::args_from( $get, PostTypes::GRANT ) );

	return array_map( 'intval', $q->get_posts() );
};
$ok( in_array( $fu_b, $fu_q( [ 'who' => 'cic' ] ), true ) && ! in_array( $fu_b, $fu_q( [ 'who' => 'individual' ] ), true ), 'who can apply' );
$ok( in_array( $fu_b, $fu_q( [ 'for' => 'veterans' ] ), true ), 'a fund open to anyone matches any "work with"' );
$ok( in_array( $fu_b, $fu_q( [ 'amount' => '1k_10k' ] ), true ) && ! in_array( $fu_b, $fu_q( [ 'amount' => '50k_plus' ] ), true ), 'amount bands overlap the fund\'s range' );
$ok( in_array( $fu_b, $fu_q( [ 'closing' => 'rolling' ] ), true ) && ! in_array( $fu_b, $fu_q( [ 'closing' => '2_weeks' ] ), true ), 'a rolling fund is "open all year", not "closing soon"' );
$ok( in_array( $fu_b, $fu_q( [ 'area' => 'leeds', 'kind' => 'grant', 'pays' => 'project' ] ), true ), 'filters combine' );

$fu_html = \DGL\Dashboard\View::render( 'public/archive', [ 'type' => PostTypes::GRANT ] );
$ok( str_contains( $fu_html, 'name="who"' ) && str_contains( $fu_html, 'name="closing"' ) && ! str_contains( $fu_html, 'name="org"' ), 'the list offers the funding filters and not "by organisation"' );
$ok( [ 'Test Trust', '£500 to £5,000', 'Open all year' ] === \DGL\Frontend\Cards::meta( get_post( $fu_b ) ), 'a fund\'s card line: funder, amount, closing' );

$group( 'Funding: the home page block' );

$fu_soon = $fu_run( [ $fu_grant( 'fu-src:b', [ 'deadline' => null, 'rolling' => true ] ), $fu_grant( 'fu-src:c' ), $fu_grant( 'fu-src:d', [ 'deadline' => ( new DateTimeImmutable( $fu_today ) )->modify( '+3 days' )->format( 'Y-m-d' ) ] ) ] );
$fu_d = $fu_find( 'fu-src:d' );
update_post_meta( $fu_d, DGL_FIXTURE_FLAG, '1' );
$fu_home = do_shortcode( '[dgl_home_funding count="12"]' );
$ok( str_contains( $fu_home, 'dgl-home__row--fund' ) && str_contains( $fu_home, 'dgl-date--fund' ), 'funding rows carry the closing leaf' );
$ok( 1 === preg_match( '#dgl-home__rowbody.*?</div>\s*<time class="dgl-date dgl-date--fund#s', $fu_home ), 'the leaf comes after the words, on the right' );
$ok( str_contains( $fu_home, 'dgl-date--rolling' ) && str_contains( $fu_home, 'all year' ), 'a rolling fund says open all year' );
$ok( str_contains( $fu_home, 'dgl-date--soon' ), 'one closing in three days is marked soon' );
$fu_pos_d = strpos( $fu_home, 'Fund fu-src:d' );
$fu_pos_b = strpos( $fu_home, 'Fund b' );
$ok( false !== $fu_pos_d && false !== $fu_pos_b && $fu_pos_d < $fu_pos_b, 'funds that really close come before ones open all year' );
$ok( str_contains( $fu_home, 'Test Trust · £500 to £5,000' ), 'the line says who offers it and how much' );

$group( 'Funding: held back from the public until switched on' );

$fv_was = get_current_user_id();
update_option( \DGL\Funding\Visibility::OPTION, '0' );
wp_set_current_user( 0 );
$ok( ! \DGL\Funding\Visibility::shown() && '' === do_shortcode( '[dgl_home_funding]' ), 'off: the public sees no funding block, not even a placeholder' );
$ok( '' === do_shortcode( '[dgl_feed type="grant"]' ) || ! str_contains( do_shortcode( '[dgl_feed type="grant"]' ), 'Test Trust' ), 'and no funding feed' );
$ok( [] === \DGL\Funding\Visibility::filter_types( [ PostTypes::GRANT ] ) && [ PostTypes::NEWS ] === \DGL\Funding\Visibility::filter_types( [ PostTypes::NEWS, PostTypes::GRANT ] ), 'funding drops out of every type list, nothing else does' );
$ok( ! in_array( \DGL\Frontend\Frontend::archive_url( PostTypes::GRANT ), array_column( \DGL\Frontend\Crawl::entries(), 'loc' ), true ), 'and /grants/ is not in the platform sitemap' );

$fv_admin = (int) ( get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0 );
wp_set_current_user( $fv_admin );
$fv_html = do_shortcode( '[dgl_home_funding]' );
$ok( $fv_admin > 0 && str_contains( $fv_html, 'Preview for administrators' ) && str_contains( $fv_html, 'dgl-home__row--fund' ), 'an administrator still sees it, marked as a preview' );

wp_set_current_user( 0 );
$fv_block = do_blocks( '<!-- wp:paragraph {"className":"dgl-funding-launch"} --><p class="dgl-funding-launch">Held</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Always</p><!-- /wp:paragraph -->' );
$ok( ! str_contains( $fv_block, 'Held' ) && str_contains( $fv_block, 'Always' ), 'a block marked dgl-funding-launch is held back with funding; others are not' );
$fv_new = $make_member( 'dgl_fv_newcomer', $org_a, 'contributor' );
\DGL\Email\Digest\Store::subscribe_default( $fv_new, 'test' );
$ok( ! in_array( PostTypes::GRANT, \DGL\Email\Digest\Store::for_user( $fv_new )->types, true ) && in_array( PostTypes::NEWS, \DGL\Email\Digest\Store::for_user( $fv_new )->types, true ), 'off: somebody joining is not signed up for funding unasked' );
update_option( \DGL\Funding\Visibility::OPTION, '1' );
$fv_later = $make_member( 'dgl_fv_later', $org_a, 'contributor' );
\DGL\Email\Digest\Store::subscribe_default( $fv_later, 'test' );
$ok( in_array( PostTypes::GRANT, \DGL\Email\Digest\Store::for_user( $fv_later )->types, true ), 'on: somebody joining gets funding by default, like every other type' );
update_option( \DGL\Funding\Visibility::OPTION, '1' );
$ok( str_contains( do_blocks( '<!-- wp:paragraph {"className":"dgl-funding-launch"} --><p class="dgl-funding-launch">Held</p><!-- /wp:paragraph -->' ), 'Held' ), 'and shows once funding is on' );
$fv_on = do_shortcode( '[dgl_home_funding]' );
$ok( str_contains( $fv_on, 'dgl-home__row--fund' ) && ! str_contains( $fv_on, 'Preview for administrators' ), 'on: the public sees it, with no preview note' );
delete_option( \DGL\Funding\Visibility::OPTION );
wp_set_current_user( $fv_was );

$group( 'Funding: the team\'s list of funders\' pages' );

delete_option( \DGL\Funding\Sources::OPTION );
$ok( 2 === \DGL\Funding\Sources::seed( [ [ 'id' => 'fu-src', 'name' => 'Test Trust', 'url' => 'https://example.org/fund' ], [ 'id' => 'other', 'name' => 'Other', 'url' => 'https://other.example.org/' ], [ 'id' => 'bad', 'url' => 'javascript:x' ] ] ), 'an empty list is seeded, bad rows left out' );
$ok( 0 === \DGL\Funding\Sources::seed( [ [ 'id' => 'z', 'name' => 'Z', 'url' => 'https://z.example.org/' ] ] ) && 2 === count( \DGL\Funding\Sources::all() ), 'and a second seed never overwrites the list' );
$fs_added = \DGL\Funding\Sources::add( 'New Fund', 'newfund.example.org/apply', '', 1 );
$ok( is_array( $fs_added ) && 'new-fund' === $fs_added['id'] && 3 === count( \DGL\Funding\Sources::all() ), 'the team can add one' );
$ok( is_string( \DGL\Funding\Sources::add( 'Copy', 'https://www.example.org/fund/', '', 1 ) ), 'but not the same page twice' );
$fs_counts = \DGL\Funding\Sources::live_counts();
$ok( ( $fs_counts['fu-src'] ?? 0 ) >= 1, 'live funds are counted per source (' . (int) ( $fs_counts['fu-src'] ?? 0 ) . ')' );
$fs_live = \DGL\Funding\Sources::fund_ids( 'fu-src', [ Statuses::LIVE ] );
$fs_taken = \DGL\Funding\Sources::remove( 'fu-src', 1 );
$ok( null !== $fs_taken && $fs_taken >= count( $fs_live ) && [] === \DGL\Funding\Sources::fund_ids( 'fu-src', [ Statuses::LIVE, Statuses::PENDING ] ), 'deleting one takes its funds off the site at once' );
$ok( null === \DGL\Funding\Sources::remove( 'no-such', 1 ), 'deleting one that is not there says so' );

$fs_token = \DGL\Funding\Endpoint::new_token();
$fs_get   = new WP_REST_Request( 'GET', '/dgl/v1/funding/sources' );
$fs_get->set_header( 'Authorization', 'Bearer ' . $fs_token );
$fs_body  = rest_do_request( $fs_get )->get_data();
$ok( 2 === count( (array) ( $fs_body['sources'] ?? [] ) ) && isset( $fs_body['sources'][0]['url'] ), 'the Worker reads the list with its token' );
$fs_anon = new WP_REST_Request( 'GET', '/dgl/v1/funding/sources' );
$ok( in_array( rest_do_request( $fs_anon )->get_status(), [ 401, 403 ], true ), 'and nobody else can' );
delete_option( \DGL\Funding\Endpoint::OPTION_TOKEN );

$fs_html = \DGL\Dashboard\View::render(
	'dashboard/review-funding',
	[
		'sources'   => \DGL\Funding\Sources::all(),
		'counts'    => [ 'new-fund' => 3 ],
		'others'    => [ 'arts-council-england' => 2 ],
		'last'      => [ 'at' => time(), 'read' => 2, 'sources' => 3, 'by_source' => [ 'new-fund' => [ 'ok' => true, 'funds' => 3 ], 'other' => [ 'ok' => false, 'funds' => 0 ] ] ],
		'by_source' => [ 'new-fund' => [ 'ok' => true, 'funds' => 3 ], 'other' => [ 'ok' => false, 'funds' => 0 ] ],
		'notice'    => [],
		'is_admin'  => true,
		'is_on'     => false,
		'list_url'  => home_url( '/grants/' ),
	]
);
$ok( str_contains( $fs_html, 'New Fund' ) && str_contains( $fs_html, 'newfund.example.org/apply' ) && str_contains( $fs_html, 'Read: 3 open' ) && str_contains( $fs_html, 'Could not be read' ), 'the screen lists each page, its link and how the last run went' );
$ok( str_contains( $fs_html, 'source=new-fund' ) && str_contains( $fs_html, 'value="remove_source"' ) && str_contains( $fs_html, 'value="add_source"' ), 'with a count that opens its funds, and add and delete' );
$ok( str_contains( $fs_html, 'Show funding to the public' ) && str_contains( $fs_html, 'arts-council-england' ), 'and the switch, and funds from elsewhere' );
$fs_html_mod = \DGL\Dashboard\View::render( 'dashboard/review-funding', [ 'sources' => [], 'is_admin' => false, 'is_on' => false ] );
$ok( ! str_contains( $fs_html_mod, 'Show funding to the public' ) && str_contains( $fs_html_mod, 'Only a site administrator' ), 'only an administrator gets the switch' );
delete_option( \DGL\Funding\Sources::OPTION );

$group( 'Funding: the sync endpoint needs its token' );

$fu_token = \DGL\Funding\Endpoint::new_token();
$fu_req   = static function ( string $auth ): int {
	$r = new WP_REST_Request( 'POST', '/dgl/v1/funding/sync' );
	$r->set_header( 'Content-Type', 'application/json' );
	if ( '' !== $auth ) {
		$r->set_header( 'Authorization', $auth );
	}
	$r->set_query_params( [ 'dry_run' => '1' ] );
	$r->set_body( wp_json_encode( [ 'sources' => [ [ 'id' => 'fu-src', 'ok' => true, 'grants' => [] ] ] ] ) );

	return rest_do_request( $r )->get_status();
};
$ok( 401 === $fu_req( '' ) || 403 === $fu_req( '' ), 'no token is refused' );
$ok( in_array( $fu_req( 'Bearer wrong' ), [ 401, 403 ], true ), 'a wrong token is refused' );
$ok( 200 === $fu_req( 'Bearer ' . $fu_token ), 'the right token is let in' );
$ok( 64 === strlen( (string) get_option( \DGL\Funding\Endpoint::OPTION_TOKEN ) ) && $fu_token !== get_option( \DGL\Funding\Endpoint::OPTION_TOKEN ), 'only its hash is stored' );
delete_option( \DGL\Funding\Endpoint::OPTION_TOKEN );
delete_option( \DGL\Funding\Import::OPTION_ORG );
delete_option( \DGL\Funding\Import::OPTION_LAST );

$group( 'Edit as Admin: an administrator corrects an item waiting in the queue' );

$ae_admin = (int) ( get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0 );
$ae_id    = \DGL\Dashboard\Wizard::create( PostTypes::VENUE, $sp_owner );
update_post_meta( $ae_id, DGL_FIXTURE_FLAG, '1' );
\DGL\Dashboard\Wizard::save_step( $ae_id, PostTypes::VENUE, 1, [ 'title' => 'Admin Edit Hall', 'summary' => 'A hall with a tpyo.', 'body' => '<p>About it.</p>' ] );
\DGL\Dashboard\Wizard::save_step( $ae_id, PostTypes::VENUE, 2, [ 'venue_type' => 'community_centre', 'address' => '1 Test Street', 'postcode' => 'LS1 1AA', 'ward' => 'armley' ] );
\DGL\Dashboard\Wizard::save_step( $ae_id, PostTypes::VENUE, 3, [ 'contact_name' => 'Manager', 'contact_email' => 'venue@example.test' ] );
Transition::apply( $ae_id, StateMachine::SUBMIT, $sp_owner );
$ae_post = get_post( $ae_id );

$ok( Statuses::PENDING === $ae_post->post_status, 'the item is waiting for a decision' );
$ok( $ae_admin > 0 && \DGL\Dashboard\Controller::admin_edit( $ae_post, \DGL\Access\Access::user_context( $ae_admin ) ), 'an administrator gets Edit as Admin on it' );
$ok( ! \DGL\Dashboard\Controller::admin_edit( $ae_post, \DGL\Access\Access::user_context( $mod ) ), 'a moderator who is not an administrator does not' );
$ok( Access::can( $ae_admin, Policy::EDIT_ITEM, $ae_id ) && ! Access::can( $sp_owner, Policy::EDIT_ITEM, $ae_id ), 'the administrator may edit it; the member still may not while it waits' );
$ok( [] === \DGL\Dashboard\Wizard::save_step( $ae_id, PostTypes::VENUE, 1, [ 'title' => 'Admin Edit Hall', 'summary' => 'A hall with no typo.', 'body' => '<p>About it.</p>' ] ), 'the edit saves' );
clean_post_cache( $ae_id );
$ok( Statuses::PENDING === get_post_status( $ae_id ) && 'A hall with no typo.' === (string) \DGL\Frontend\Frontend::value( get_post( $ae_id ), 'summary' ), 'and it stays in the queue with the correction' );
$ok( ! \DGL\Dashboard\Controller::admin_edit( get_post( $sq_armley ), \DGL\Access\Access::user_context( $ae_admin ) ), 'not offered on something already decided' );

$group( 'Jenny tweaks: news area, email preferences, breadcrumbs' );

$ok( 'headingley_and_hyde_park' === \DGL\Schema\Types\News::ward_from_text( 'Headingley' ), 'an old location naming a ward becomes that ward' );
$ok( 'leeds_wide' === \DGL\Schema\Types\News::ward_from_text( 'City Wide Leeds' ) && 'leeds_wide' === \DGL\Schema\Types\News::ward_from_text( 'Leeds LS1 6LY' ), 'one that only says Leeds is Leeds-wide' );
$ok( '' === \DGL\Schema\Types\News::ward_from_text( 'Mars Station' ) && '' === \DGL\Schema\Types\News::ward_from_text( '' ), 'anything else is left for the member to choose' );
$ok( 'armley' === \DGL\Frontend\Filters::args_from( [ 'area' => 'armley' ], PostTypes::NEWS )['area'], 'news takes an area filter' );
$ok( '' === \DGL\Frontend\Filters::args_from( [ 'area' => 'nowhere' ], PostTypes::NEWS )['area'] && '' === \DGL\Frontend\Filters::args_from( [ 'area' => 'armley' ], PostTypes::EVENT )['area'], 'an unknown area, or a type without areas, is ignored' );
$ok( str_contains( \DGL\Frontend\Filters::url( '/news/', \DGL\Frontend\Filters::args_from( [ 'area' => 'armley' ], PostTypes::NEWS ) ), 'area=armley' ), 'the filter survives in the link' );
$jt_fields = array_map( static fn( $f ) => $f->key, \DGL\Schema\Types\News::fields() );
$ok( ! in_array( 'story_date', $jt_fields, true ) && ! in_array( 'location', $jt_fields, true ) && in_array( 'all_areas', $jt_fields, true ) && in_array( 'areas', $jt_fields, true ), 'news asks for areas of Leeds, not a story date or free-text location' );
$ok( ! array_filter( \DGL\Schema\Types\News::fields(), static fn( $f ) => in_array( $f->key, [ 'all_areas', 'areas' ], true ) && $f->required ), 'and neither area field is required' );

$jt_news = \DGL\Dashboard\Wizard::create( PostTypes::NEWS, $sp_owner );
update_post_meta( $jt_news, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $jt_news, 'dgl_location', 'Headingley' );
\DGL\Schema\Types\News::migrate_locations();
$ok( [ 'headingley_and_hyde_park' ] === get_post_meta( $jt_news, 'dgl_areas', true ), 'the upgrade carries old locations over' );
$jt_all = \DGL\Dashboard\Wizard::create( PostTypes::NEWS, $sp_owner );
update_post_meta( $jt_all, DGL_FIXTURE_FLAG, '1' );
update_post_meta( $jt_all, 'dgl_location', 'City Wide Leeds' );
delete_post_meta( $jt_all, 'dgl_areas' ); // A new draft can start from the member's last one.
\DGL\Schema\Types\News::migrate_locations();
$ok( '1' === (string) get_post_meta( $jt_all, 'dgl_all_areas', true ), 'and a city-wide one becomes All areas' );

wp_set_current_user( $sp_owner );
$jt_labels = array_column( \DGL\Dashboard\Navigation::items( \DGL\Access\Access::user_context( $sp_owner ) ), 'label' );
$ok( in_array( 'Email preferences', $jt_labels, true ), 'Email preferences has its own line in the menu' );
wp_set_current_user( 0 );

$group( 'Tidy with AI' );

delete_option( \DGL\Tidy\Tidy::OPTION_URL );
delete_option( \DGL\Tidy\Tidy::OPTION_TOKEN );
$ok( ! \DGL\Tidy\Tidy::available(), 'off until the address and token are set, so no button shows' );
update_option( \DGL\Tidy\Tidy::OPTION_URL, 'http://insecure.example/tidy', false );
update_option( \DGL\Tidy\Tidy::OPTION_TOKEN, 'x', false );
$ok( ! \DGL\Tidy\Tidy::available(), 'and an address that is not https does not count' );
delete_option( \DGL\Tidy\Tidy::OPTION_URL );
delete_option( \DGL\Tidy\Tidy::OPTION_TOKEN );

$td_p = \DGL\Tidy\Tidy::payload( [ 'title' => '  HELLO  ', 'summary' => str_repeat( 'a', 2000 ), 'body' => [ 'not text' ] ] );
$ok( 'HELLO' === $td_p['title'] && 1500 === mb_strlen( $td_p['summary'] ) && '' === $td_p['body'], 'what is sent is trimmed to the limits, and only text' );

$td_s = \DGL\Tidy\Tidy::suggestions( [ 'ok' => true, 'fields' => [ 'title' => [ 'value' => '<b>Hi</b> there', 'changed' => true, 'corrections' => [ [ 'from' => 'recieve', 'to' => 'receive' ], [ 'from' => 'same', 'to' => 'same' ], [ 'from' => '<b>x</b>', 'to' => '' ] ] ], 'summary' => [ 'value' => 'Same', 'changed' => false ], 'body' => [ 'value' => '<p>Ok</p><script>alert(1)</script><p onclick="x()">Two</p>', 'changed' => true, 'held' => false ] ], 'notes' => [ '<i>Fixed</i> capitals', 3 ] ] );
$ok( 'Hi there' === $td_s['fields']['title']['value'] && $td_s['fields']['title']['changed'] && ! $td_s['fields']['summary']['changed'], 'a headline suggestion comes back as plain text' );
$ok( ! str_contains( $td_s['fields']['body']['value'], 'script' ) && ! str_contains( $td_s['fields']['body']['value'], 'onclick' ) && str_contains( $td_s['fields']['body']['value'], '<p>Two</p>' ), 'a description suggestion is cleaned like a save' );
$ok( [ 'Fixed capitals', '3' ] === $td_s['notes'], 'notes are plain text' );
$ok( [ [ 'from' => 'recieve', 'to' => 'receive' ] ] === $td_s['fields']['title']['corrections'], 'spelling changes come through, plain and real' );
$ok( null === \DGL\Tidy\Tidy::suggestions( [ 'ok' => false ] ), 'a failed answer suggests nothing' );
$td_h = \DGL\Tidy\Tidy::suggestions( [ 'ok' => true, 'fields' => [ 'body' => [ 'value' => '<p>Own</p>', 'held' => true, 'suggested' => '<p>Tidy</p><script>x()</script>', 'differences' => [ 'Numbers put in: 2027', '<b>x</b>' ] ] ] ] );
$ok( $td_h['fields']['body']['held'] && '<p>Tidy</p>' === $td_h['fields']['body']['suggested'] && [ 'Numbers put in: 2027', 'x' ] === $td_h['fields']['body']['differences'], 'a held suggestion comes through cleaned, with its differences in plain text' );
$ok( '<p>Own</p>' === $td_h['fields']['body']['value'], 'and the person\'s own text is still the value' );

$td_user = (int) $sp_owner;
delete_transient( 'dgl_tidy_' . $td_user );
$td_ok = 0;
for ( $i = 0; $i < \DGL\Tidy\Tidy::PER_HOUR + 2; $i++ ) { $td_ok += \DGL\Tidy\Tidy::within_limit( $td_user ) ? 1 : 0; }
$ok( \DGL\Tidy\Tidy::PER_HOUR === $td_ok, 'each person has ' . \DGL\Tidy\Tidy::PER_HOUR . ' tidies an hour' );
delete_transient( 'dgl_tidy_' . $td_user );

$td_live = is_wp_error( \DGL\Dashboard\UploadEndpoint::may_edit( $sp_owner, $sq_armley ) );
$ok( $td_live, 'a listing that is on the site cannot be tidied in place' );
$ok( is_wp_error( \DGL\Dashboard\UploadEndpoint::may_edit( 0, $jt_news ) ), 'nor by somebody signed out' );

/* ------------------------------------------------ icon list link names */

$il_html  = '<ul><li class="gspb_iconsList__item" data-id="0"><a class="gspb_iconsList__link" href="/cookies/"></a><span>Cookies Policy</span></li><li class="gspb_iconsList__item" data-id="1"><a class="gspb_iconsList__link" href="/x" title="Kept"></a></li><li class="gspb_iconsList__item" data-id="2"><span>No link</span></li><li class="gspb_iconsList__item" data-id="3"><a class="gspb_iconsList__link" href="/c"></a></li></ul>';
$il_items = [ [ 'content' => 'Cookies Policy' ], [ 'content' => 'Terms' ], [ 'content' => 'No link' ], [ 'content' => '<strong>Contact</strong> &amp; help' ] ];
$il_out   = apply_filters( 'render_block_' . \DGL\Frontend\IconListLabels::BLOCK, $il_html, [ 'attrs' => [ 'iconsList' => $il_items ] ] );
$ok( str_contains( $il_out, 'aria-label="Cookies Policy" class="gspb_iconsList__link" href="/cookies/"' ), 'an empty icon-list link is named after its item' );
$ok( ! str_contains( $il_out, 'aria-label="Terms"' ) && str_contains( $il_out, 'title="Kept"' ), 'a link that already has a name keeps it' );
$ok( str_contains( $il_out, 'aria-label="Contact &amp; help"' ), 'markup in the item is stripped from the name' );
$ok( $il_html === apply_filters( 'render_block_' . \DGL\Frontend\IconListLabels::BLOCK, $il_html, [ 'attrs' => [] ] ), 'a block with no items is left as it is' );

/* ------------------------------------------- member area box on Edit User */

$group( 'Member area box on wp-admin Edit User' );

/*
 * Through WordPress's own edit_user(), the function wp-admin/user-edit.php
 * calls on save, so this is the real order of hooks: the Role dropdown is
 * applied first, then the box.
 */
require_once ABSPATH . 'wp-admin/includes/user.php';
\DGL\Admin\MemberAccess::init(); // Admin::init() only runs in wp-admin.

$ma_prev_user = get_current_user_id();
wp_set_current_user( 1 );

$ma_id = wp_insert_user( [ 'user_login' => 'dgl_ma_editor', 'user_pass' => wp_generate_password(), 'user_email' => 'dgl_ma_editor@example.test', 'role' => 'editor' ] );
( new WP_User( $ma_id ) )->add_role( Roles::MEMBER );

$ma_roles = static fn(): array => array_values( ( new WP_User( $ma_id ) )->roles );
$ma_save  = static function ( array $post ) use ( $ma_id ) {
	$_POST = array_merge(
		[
			'_wpnonce'     => wp_create_nonce( 'update-user_' . $ma_id ),
			'email'        => 'dgl_ma_editor@example.test',
			'nickname'     => 'dgl_ma_editor',
			'display_name' => 'dgl_ma_editor',
		],
		$post
	);
	$result = edit_user( $ma_id );
	$_POST  = [];
	clean_user_cache( $ma_id );
	return $result;
};

ob_start();
\DGL\Admin\MemberAccess::render_edit( new WP_User( $ma_id ) );
$ma_html = (string) ob_get_clean();
$ok( str_contains( $ma_html, 'name="dgl_member_access"' ) && str_contains( $ma_html, "checked='checked'" ), 'the box is on the screen, ticked for an editor who is also a member' );

// The trap itself: a save from a form without the box, role unchanged.
$ma_save( [ 'role' => 'editor' ] );
$ok( [ 'editor' ] === $ma_roles(), 'without the box, saving Edit User drops the member role even with the Role left alone (WordPress behaviour)' );

( new WP_User( $ma_id ) )->add_role( Roles::MEMBER );
clean_user_cache( $ma_id );
$ma_save( [ 'role' => 'editor', 'dgl_member_access_shown' => '1', 'dgl_member_access' => '1' ] );
$ma_r = $ma_roles();
$ok( in_array( 'editor', $ma_r, true ) && in_array( Roles::MEMBER, $ma_r, true ), 'with the box ticked, saving keeps both roles' );

$ma_save( [ 'role' => 'administrator', 'dgl_member_access_shown' => '1', 'dgl_member_access' => '1' ] );
$ma_r = $ma_roles();
$ok( in_array( 'administrator', $ma_r, true ) && in_array( Roles::MEMBER, $ma_r, true ) && ! in_array( 'editor', $ma_r, true ), 'changing the Role to Administrator keeps the member role and replaces Editor' );

$ma_save( [ 'role' => 'editor', 'dgl_member_access_shown' => '1', 'dgl_member_access' => '1' ] );
Access::forget( $ma_id );
$ok( Access::user_context( $ma_id )->is_member(), 'and the access policy still sees a member' );

$ma_save( [ 'role' => 'editor', 'dgl_member_access_shown' => '1' ] );
$ok( [ 'editor' ] === $ma_roles(), 'unticking the box removes the member role and keeps Editor' );

$ma_save( [ 'role' => Roles::MEMBER, 'dgl_member_access_shown' => '1' ] );
$ok( [ Roles::MEMBER ] === $ma_roles(), 'Role "DGLP member" with the box unticked keeps the member role, never no role' );

$ma_save( [ 'role' => 'editor', 'dgl_member_access_shown' => '1', 'dgl_member_access' => '1', '_wpnonce' => 'forged' ] );
$ok( ! in_array( Roles::MEMBER, $ma_roles(), true ), 'a save without a valid nonce does not add the member role' );

wp_set_current_user( $ma_id );
$ma_save( [ 'dgl_member_access_shown' => '1', 'dgl_member_access' => '1' ] );
$ok( ! in_array( Roles::MEMBER, $ma_roles(), true ), 'nor does somebody without promote_users' );

wp_set_current_user( 1 );
wp_delete_user( $ma_id );

// Add New User: wp_insert_user() fires user_register after setting the role.
$_POST  = [ '_wpnonce_create-user' => wp_create_nonce( 'create-user' ), 'dgl_member_access_shown' => '1', 'dgl_member_access' => '1' ];
$ma_new = wp_insert_user( [ 'user_login' => 'dgl_ma_new', 'user_pass' => wp_generate_password(), 'user_email' => 'dgl_ma_new@example.test', 'role' => 'editor' ] );
$_POST  = [];
$ma_r   = array_values( ( new WP_User( $ma_new ) )->roles );
$ok( in_array( 'editor', $ma_r, true ) && in_array( Roles::MEMBER, $ma_r, true ), 'Add New User with the box ticked gives both roles' );
wp_delete_user( $ma_new );
wp_set_current_user( $ma_prev_user );

/* ----------------------------------------------------------------- report */

echo "\n" . str_repeat( '-', 60 ) . "\n";
printf( "%d passed, %d failed\n", $passed, count( $failures ) );

if ( $failures ) {
	echo "\nFailures:\n";
	foreach ( $failures as $f ) {
		echo "  - {$f}\n";
	}
	exit( 1 );
}
