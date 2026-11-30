<?php

declare(strict_types=1);

/**
 * CLI (temporary measurement): how often MusicBrainz answers "wait" (503) or
 * times out from where this runs, with the same lookup and settings as the
 * TIDAL check on the server (release editions with url relations, 5 s
 * timeout, no retries, at most one request a second). Takes the releases of
 * the public feed.
 *
 *   php api/bin/mb-rate-check.php [--count=60] [--site=https://musik.hornpedersen.dk]
 *
 * Read-only: nothing is stored. Not reachable over HTTP.
 */

use MusicRadar\MusicBrainz\MusicBrainzClient;
use MusicRadar\MusicBrainz\MusicBrainzException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../bootstrap.php';
$count = 60;
$site = 'https://musik.hornpedersen.dk';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--count=')) {
        $count = max(1, min(200, (int) substr($arg, 8)));
    } elseif (str_starts_with($arg, '--site=')) {
        $site = rtrim(substr($arg, 7), '/');
    }
}

$feed = json_decode((string) @file_get_contents("$site/api/recommendations?nc=" . time()), true);
$ids = array_slice(array_column($feed['releases'] ?? [], 'id'), 0, $count);
if ($ids === []) {
    fwrite(STDERR, "Error: no releases in the public feed\n");
    exit(1);
}

// The server's TIDAL client: no cache, 5 s timeout, one attempt.
$mb = new MusicBrainzClient(null, 0, 5, 1);
$result = ['ok' => 0, 'wait (503)' => 0, 'rate limited (429)' => 0, 'timeout/network' => 0, 'other' => 0];
$t0 = microtime(true);
foreach ($ids as $id) {
    try {
        $mb->releaseEditions($id, 0);
        $result['ok']++;
    } catch (MusicBrainzException $e) {
        $key = match (true) {
            $e->httpStatus === 503 => 'wait (503)',
            $e->httpStatus === 429 => 'rate limited (429)',
            $e->httpStatus === 0 => 'timeout/network',
            default => 'other',
        };
        $result[$key]++;
    }
}
$seconds = round(microtime(true) - $t0, 1);
$ip = trim((string) @file_get_contents('https://api.ipify.org'));
printf("MusicBrainz from %s: %d lookups in %.1f s\n", $ip !== '' ? $ip : 'this machine', count($ids), $seconds);
foreach ($result as $k => $n) {
    printf("  %-20s %3d (%d %%)\n", $k, $n, round($n / count($ids) * 100));
}
