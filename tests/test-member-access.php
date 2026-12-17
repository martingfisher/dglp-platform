<?php
/**
 * The "Member area" box on wp-admin's user screens.
 *
 * @package DGL
 */

declare( strict_types=1 );

use DGL\Admin\MemberAccess;

Harness::group( 'Member area box on Edit User' );

Harness::assert_same( 'keep', MemberAccess::decide( true, [ 'editor', 'dgl_member' ] ), 'ticked and held: nothing to do' );
Harness::assert_same( 'add', MemberAccess::decide( true, [ 'editor' ] ), 'ticked, but the Role dropdown just took it away: put it back' );
Harness::assert_same( 'add', MemberAccess::decide( true, [ 'administrator' ] ), 'the same for an administrator' );
Harness::assert_same( 'remove', MemberAccess::decide( false, [ 'editor', 'dgl_member' ] ), 'unticked with another role: take it away' );
Harness::assert_same( 'keep', MemberAccess::decide( false, [ 'dgl_member' ] ), 'unticked, but it is the only role: left alone, never no role at all' );
Harness::assert_same( 'keep', MemberAccess::decide( false, [ 'editor' ] ), 'unticked and not held: nothing to do' );
Harness::assert_same( 'add', MemberAccess::decide( true, [] ), 'ticked with "No role" chosen: the member role is what they get' );
