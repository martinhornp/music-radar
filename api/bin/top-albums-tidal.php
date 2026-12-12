<?php

declare(strict_types=1);

/**
 * CLI: TIDAL links for the top albums, for the "Import top albums" workflow.
 * Reads {"albums": [...]} (GET /api/internal/top-albums/tidal) on stdin and
 * prints {"results": [{id, album}]} for POST /api/internal/top-albums/tidal;
 * album null = no link found. An album whose lookup failed is left out, so the
 * next run tries it again. Stops after --max-seconds (default 4200), so what
 * was found is still uploaded within the workflow's time limit.
 *
 *   php api/bin/top-albums-tidal.php [--max-seconds=4200] < unchecked.json > tidal.json
 *
 * One MusicBrainz request per album (1 per second) and one TIDAL request when
 * it has barcodes. Progress to stderr; never prints a secret. Not reachable over HTTP.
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
$maxSeconds = 4200;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--max-seconds=')) {
        $maxSeconds = max(60, (int) substr($arg, 14));
    }
}
$albums = json_decode((string) stream_get_contents(STDIN), true)['albums'] ?? null;
if (!is_array($albums)) {
    $log('Error: no album list on stdin');
    exit(1);
}
$mb = new MusicBrainzClient();
$tidal = TidalClient::fromConfig($app->config);
if ($tidal === null) {
    $log('No TIDAL credentials: MusicBrainz relations only');
}
$started = time();
$results = [];
$found = 0;
$failed = 0;
foreach ($albums as $i => $album) {
    if (time() - $started > $maxSeconds) {
        $log(sprintf('Time is up: %d albums left for the next run', count($albums) - $i));
        break;
    }
    $link = TopAlbums::findTidal($mb, $tidal, $album);
    if ($link === null) {
        $failed++;
        $log(sprintf('%d/%d lookup failed (next run): %s', $i + 1, count($albums), $album['title']));
        continue;
    }
    $results[] = ['id' => $album['id'], 'album' => $link === '' ? null : $link];
    $found += $link === '' ? 0 : 1;
    $log(sprintf('%d/%d %s: %s', $i + 1, count($albums), $album['title'], $link === '' ? 'no link' : "TIDAL $link"));
}
$log(sprintf('TIDAL links: %d of %d albums looked up, %d found, %d failed', count($results), count($albums), $found, $failed));
echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
