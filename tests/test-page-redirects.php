<?php
/**
 * Numbered copies of a single page go back to the page: pure.
 *
 * @package DGL
 */

declare( strict_types=1 );

use DGL\Frontend\PageRedirects;

Harness::group( 'Page redirects: /page/<n>/ on a single page' );

Harness::assert_same( 'https://x.test/', PageRedirects::paged_target( 'https://x.test/', 733 ), 'the home page\'s /page/733/ goes to the home page' );
Harness::assert_same( 'https://x.test/about/', PageRedirects::paged_target( 'https://x.test/about/', 2 ), 'a page\'s /page/2/ goes to the page' );
Harness::assert_same( '', PageRedirects::paged_target( 'https://x.test/about/', 1 ), 'page 1 is the page itself: no redirect' );
Harness::assert_same( '', PageRedirects::paged_target( 'https://x.test/about/', 0 ), 'no page number: no redirect' );
Harness::assert_same( '', PageRedirects::paged_target( '', 5 ), 'no address to send it to: no redirect' );
Harness::assert_same( 'https://x.test/', PageRedirects::paged_target( 'https://x.test/', 0, 733 ), 'the static front page carries the number as page, not paged: still sent home' );
Harness::assert_same( '', PageRedirects::paged_target( 'https://x.test/guide/', 0, 2, 3 ), 'part 2 of a post split into 3 parts is real: no redirect' );
Harness::assert_same( 'https://x.test/guide/', PageRedirects::paged_target( 'https://x.test/guide/', 0, 4, 3 ), 'part 4 of 3 is not: back to the post' );
Harness::assert_same( '', PageRedirects::paged_target( 'https://x.test/guide/', 0, 1, 1 ), 'page 1 of an unsplit post is the post itself' );
