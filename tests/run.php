<?php
/**
 * Runs the standalone suite. `php tests/run.php` from the plugin root.
 *
 * @package DGL
 */

declare( strict_types=1 );

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/test-policy.php';
require __DIR__ . '/test-state-machine.php';
require __DIR__ . '/test-trust-settings.php';
require __DIR__ . '/test-ogcard.php';
require __DIR__ . '/test-schema.php';
require __DIR__ . '/test-brand.php';
require __DIR__ . '/test-topic-suggest.php';
require __DIR__ . '/test-logo.php';
require __DIR__ . '/test-schema-fields.php';
require __DIR__ . '/test-planner.php';
require __DIR__ . '/test-digest.php';
require __DIR__ . '/test-email.php';
require __DIR__ . '/test-invites.php';
require __DIR__ . '/test-content.php';
require __DIR__ . '/test-directory.php';
require __DIR__ . '/test-chrome.php';
require __DIR__ . '/test-finder.php';
require __DIR__ . '/test-smtp2go.php';
require __DIR__ . '/test-recurrence.php';
require __DIR__ . '/test-repeat-field.php';
require __DIR__ . '/test-ics.php';
require __DIR__ . '/test-filters.php';
require __DIR__ . '/test-help-pdf.php';
require __DIR__ . '/test-links.php';
require __DIR__ . '/test-uploads.php';
require __DIR__ . '/test-joining.php';
require __DIR__ . '/test-duplicates.php';
require __DIR__ . '/test-deadlinks.php';
require __DIR__ . '/test-external-media.php';
require __DIR__ . '/test-paste-tidy.php';
require __DIR__ . '/test-page-redirects.php';
require __DIR__ . '/test-funding.php';
require __DIR__ . '/test-topics.php';
require __DIR__ . '/test-spaces.php';
require __DIR__ . '/test-security.php';
require __DIR__ . '/test-jobs.php';
require __DIR__ . '/test-val-training.php';
require __DIR__ . '/test-feed.php';
require __DIR__ . '/test-datespan.php';
require __DIR__ . '/test-listing.php';
require __DIR__ . '/test-content-command.php';
require __DIR__ . '/test-padlet.php';
require __DIR__ . '/test-crawl.php';
require __DIR__ . '/test-member-access.php';

Harness::finish();
