<?php

declare(strict_types=1);

/**
 * CLI: TIDAL links for the top albums, for the "Import top albums" workflow.
 * Reads {"albums": [...]} (GET /api/internal/top-albums/tidal) on stdin and
 * prints {"results": [{id, album}]} for POST /api/internal/top-albums/tidal;
 * album null = no link found. An album whose lookup failed is left out, so the
 * next run tries it again. Stops at --deadline (unix time) and prints what it
 * has, so the workflow can still upload it within its time limit.
 *
 *   php api/bin/top-albums-tidal.php [--deadline=<unix time>] < unchecked.json > tidal.json
 *
 * See TopAlbums::tidalLinks(): one MusicBrainz search per 25 albums for the
 * barcodes, TIDAL's API per album with barcodes, a single MusicBrainz lookup
 * only for the albums still without a link. Progress to stderr; never prints
 * a secret. Not reachable over HTTP.
 */

use MusicRadar\Links\TidalClient;
use MusicRadar\MusicBrainz\MusicBrainzClient;
use MusicRadar\TopAlbums\TopAlbums;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$app = require __DIR__ . '/../bootstrap.php';
$log = static fn (string $m) => fwrite(STDERR, $m . PHP_EOL);
$deadline = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--deadline=')) {
        $deadline = (int) substr($arg, 11);
    }
}
$albums = json_decode((string) stream_get_contents(STDIN), true)['albums'] ?? null;
if (!is_array($albums)) {
    $log('Error: no album list on stdin');
    exit(1);
}
$tidal = TidalClient::fromConfig($app->config);
if ($tidal === null) {
    $log('No TIDAL credentials: MusicBrainz relations only');
}
$results = TopAlbums::tidalLinks(new MusicBrainzClient(), $tidal, $albums, $deadline, $log);
$found = count(array_filter($results, static fn ($r) => $r['album'] !== null));
$log(sprintf('TIDAL links: %d of %d albums looked up, %d links found, %d left for the next run',
    count($results), count($albums), $found, count($albums) - count($results)));
echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
