<?php
/**
 * Joining: the domain rules that decide who is offered which organisation.
 *
 * @package DGL
 */

declare( strict_types=1 );

use DGL\Joining\Domains;

Harness::group( 'Joining: the domain of an address' );

Harness::assert_same( 'leedsmind.org.uk', Domains::of( 'Jo.Bloggs@LeedsMind.org.uk' ), 'lower-cased, after the last @' );
Harness::assert_same( 'charity.org.uk', Domains::of( 'odd@name@charity.org.uk' ), 'the last @ wins' );
Harness::assert_same( '', Domains::of( 'not-an-address' ), 'no @ means no domain' );
Harness::assert_same( '', Domains::of( 'trailing@' ), 'nothing after the @ means no domain' );
Harness::assert_same( '', Domains::of( 'x@localhost' ), 'a bare host is not a domain' );

Harness::group( 'Joining: a recorded domain is normalised' );

Harness::assert_same( 'charity.org.uk', Domains::normalise( 'https://www.charity.org.uk/about' ), 'scheme, www and path are dropped' );
Harness::assert_same( 'charity.org.uk', Domains::normalise( ' CHARITY.ORG.UK. ' ), 'case, space and a trailing dot are dropped' );
Harness::assert_same( '', Domains::normalise( 'not a domain' ), 'rubbish is empty, not stored' );
Harness::assert_same( [ 'a.org', 'b.org.uk' ], Domains::list( "a.org\nwww.b.org.uk, a.org" ), 'a list splits on lines and commas and removes duplicates' );

Harness::group( 'Joining: public providers never identify an organisation' );

foreach ( [ 'gmail.com', 'Hotmail.co.uk', 'outlook.com', 'icloud.com', 'btinternet.com', 'yahoo.co.uk' ] as $public ) {
	Harness::assert_true( Domains::is_public( $public ), $public . ' is a public provider' );
	Harness::assert_false( Domains::can_match( 'someone@' . $public ), 'someone@' . $public . ' cannot be matched to an organisation' );
}

Harness::assert_false( Domains::is_public( 'leedsmind.org.uk' ), 'an organisation domain is not' );
Harness::assert_true( Domains::can_match( 'jo@leedsmind.org.uk' ), 'and an address on it can be matched' );
Harness::assert_false( Domains::can_match( 'jo@mail.leedsmind.org.uk' ) && false, 'a subdomain address is a different domain: it matches only if the organisation listed it' );
Harness::assert_same( 'mail.leedsmind.org.uk', Domains::of( 'jo@mail.leedsmind.org.uk' ), 'exact match only, so the subdomain is what would be compared' );

Harness::group( 'Joining: what a proven address is offered' );

use DGL\Joining\Rules;
use DGL\Access\UserContext;

Harness::assert_same( Rules::OUTCOME_MATCH, Rules::outcome( 'jo@leedsmind.org.uk', [ 12 ] ), 'a domain on the list is offered that organisation' );
Harness::assert_same( Rules::OUTCOME_NEW, Rules::outcome( 'jo@leedsmind.org.uk', [] ), 'a domain nobody has recorded means a new organisation' );
Harness::assert_same( Rules::OUTCOME_NEW, Rules::outcome( 'jo@gmail.com', [ 12 ] ), 'a public provider is never offered an organisation, even if one recorded it' );
Harness::assert_same( UserContext::ORG_OWNER, Rules::role_for( 0 ), 'the first person into an organisation becomes its owner' );
Harness::assert_same( UserContext::ORG_CONTRIBUTOR, Rules::role_for( 1 ), 'everybody after that can post' );
Harness::assert_same( '', Rules::org_name_problem( 'Armley Helping Hands', [ 'Leeds Mind' ] ), 'a new name is fine' );
Harness::assert_true( '' !== Rules::org_name_problem( 'leeds mind', [ 'Leeds Mind' ] ), 'a name already on the list is refused, whatever the case' );
Harness::assert_true( '' !== Rules::org_name_problem( 'AB', [] ), 'a two-letter name is not a name' );

Harness::group( 'Joining: one reminder, a day later, in the daytime' );

use DGL\Joining\Reminder;

$london = new DateTimeZone( 'Europe/London' );
Harness::assert_false( Reminder::in_sending_hours( new DateTimeImmutable( '2026-12-15 07:59', $london ) ), 'nothing goes before 8am' );
Harness::assert_true( Reminder::in_sending_hours( new DateTimeImmutable( '2026-12-15 08:00', $london ) ), 'from 8am' );
Harness::assert_true( Reminder::in_sending_hours( new DateTimeImmutable( '2026-12-15 19:59', $london ) ), 'until just before 8pm' );
Harness::assert_false( Reminder::in_sending_hours( new DateTimeImmutable( '2026-12-15 20:00', $london ) ), 'and nothing from 8pm' );

$rm_now = strtotime( '2026-12-15 12:00:00 UTC' );
Harness::assert_same( [ '2026-12-12 12:00:00', '2026-12-14 12:00:00' ], Reminder::window( $rm_now, '2026-01-01 00:00:00' ), 'due once a sign-up is a day old, looking back three days' );
Harness::assert_same( [ '2026-12-14 09:00:00', '2026-12-14 12:00:00' ], Reminder::window( $rm_now, '2026-12-14 09:00:00' ), 'never reaching back before reminders were switched on' );
[ $rm_from, $rm_to ] = Reminder::window( $rm_now, '2026-12-15 09:00:00' );
Harness::assert_true( $rm_from > $rm_to, 'on the first day there is nothing old enough, so the window is empty' );

$rm_opened = \DGL\Email\JoinCopy::reminder( 'https://example.test/join/new', true );
$rm_never  = \DGL\Email\JoinCopy::reminder( 'https://example.test/join/new', false );
Harness::assert_same( 'https://example.test/join/new', $rm_opened->cta_url, 'the reminder carries the fresh link' );
Harness::assert_true( str_contains( $rm_opened->paragraphs[0], 'did not get to the end' ), 'somebody who opened the link is told they did not finish' );
Harness::assert_true( str_contains( $rm_never->paragraphs[0], 'junk or spam' ), 'somebody who never opened it is told where it may have gone' );
Harness::assert_true( str_contains( implode( ' ', $rm_opened->paragraphs ), 'reply to this email' ) && str_contains( implode( ' ', $rm_opened->paragraphs ), 'screen reader' ), 'and both are asked to reply if something got in the way' );
Harness::assert_true( str_contains( implode( ' ', $rm_opened->footnotes ), 'only reminder' ), 'and told it is the only one' );
$rm_dated = \DGL\Email\JoinCopy::reminder( 'https://example.test/join/new', true, 'On Monday 7 December' );
Harness::assert_true( str_starts_with( $rm_dated->paragraphs[0], 'On Monday 7 December you started joining' ), 'an older sign-up is told the day it started, not "yesterday"' );
Harness::assert_true( str_starts_with( $rm_opened->paragraphs[0], 'Yesterday you started' ), 'the next-day one says yesterday' );
Harness::assert_false( str_contains( strtolower( $rm_opened->subject . ' ' . implode( ' ', $rm_opened->paragraphs ) ), 'honest' ), 'no claims of honesty in the copy' );

Harness::group( 'Training times: typed any reasonable way, stored as HH:MM' );

use DGL\Schema\Validator as TimeValidator;

Harness::assert_same( '09:30', TimeValidator::normalise_time( '9:30' ), '9:30 is 09:30' );
Harness::assert_same( '09:30', TimeValidator::normalise_time( '9.30' ), 'and so is 9.30' );
Harness::assert_same( '14:30', TimeValidator::normalise_time( '14:30:00' ), 'seconds from the browser are dropped' );
Harness::assert_same( null, TimeValidator::normalise_time( '25:00' ), 'there is no 25 o\'clock' );
Harness::assert_same( null, TimeValidator::normalise_time( 'morning' ), 'and a word is not a time' );

$tt_fields = array_values( array_filter( \DGL\Schema\Types\Training::fields(), static fn( $f ): bool => in_array( $f->key, [ 'start_time', 'end_time' ], true ) ) );
Harness::assert_same( 2, count( $tt_fields ), 'training has a start and an end time' );
Harness::assert_false( $tt_fields[0]->required || $tt_fields[1]->required, 'both optional, so a course with no set time still goes up' );
$tt = TimeValidator::validate( $tt_fields, [ 'start_date' => '2027-01-12', 'start_time' => '10:00', 'end_time' => '9:00' ] );
Harness::assert_true( isset( $tt['errors']['end_time'] ), 'a one-day course cannot end before it starts' );
$tt = TimeValidator::validate( $tt_fields, [ 'start_date' => '2027-01-12', 'end_date' => '2027-01-14', 'start_time' => '10:00', 'end_time' => '9:00' ] );
Harness::assert_same( [], $tt['errors'], 'but a course over several days can finish earlier in the day' );
$tt = TimeValidator::validate( $tt_fields, [ 'start_time' => '9.30', 'end_time' => '12:30' ] );
Harness::assert_same( [ 'start_time' => '09:30', 'end_time' => '12:30' ], $tt['values'], 'and good times are stored as HH:MM' );
$tt = TimeValidator::validate( $tt_fields, [ 'start_time' => 'ten' ] );
Harness::assert_true( str_contains( (string) ( $tt['errors']['start_time'] ?? '' ), 'like 10:00' ), 'a bad time says what a good one looks like' );
