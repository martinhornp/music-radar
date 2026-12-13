<?php

declare(strict_types=1);

/**
 * CLI: your most played albums on Last.fm (the last 12 months) as MusicBrainz
 * albums/EPs, for the "Import top albums" workflow, which uploads the result
 * (POST /api/internal/top-albums adds the ones not stored yet).
 *
 *   php api/bin/top-albums.php [--limit=250] [--known=stored.json] [--deadline=<unix time>] > top-albums.json
 *
 * Up to 3 x limit Last.fm albums are looked at (singles and unknown albums are
 * skipped). --known ({"albums": [...]}, GET /api/internal/top-albums): albums
 * already stored are not searched again. One MusicBrainz search per 20 albums,
 * a single search only for an album that does not match (1 request per second).
 * --deadline: stop searching then and print what was found. Progress to
 * stderr; never prints the API key. Not reachable over HTTP.
 */

use MusicRadar\LastFm\LastFmClient;
use MusicRadar\LastFm\LastFmException;
use MusicRadar\MusicBrainz\MusicBrainzClient;
use MusicRadar\TopAlbums\TopAlbums;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$app = require __DIR__ . '/../bootstrap.php';
$log = static fn (string $m) => fwrite(STDERR, $m . PHP_EOL);
$limit = TopAlbums::LIMIT;
$known = [];
$deadline = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--known=')) {
        $known = json_decode((string) file_get_contents(substr($arg, 8)), true)['albums'] ?? null;
        if (!is_array($known)) {
            $log('Error: --known is not an album list');
            exit(1);
        }
    }
    if (str_starts_with($arg, '--deadline=')) {
        $deadline = (int) substr($arg, 11);
    }
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int) substr($arg, 8);
        if ($limit < 1 || $limit > TopAlbums::MAX) {
            $log('Error: --limit must be 1-' . TopAlbums::MAX);
            exit(1);
        }
    }
}
try {
    $albums = TopAlbums::resolve(new LastFmClient((string) $app->config['lastfm']['api_key']), new MusicBrainzClient(),
        (string) $app->config['lastfm']['username'], $log, $limit, $known, $deadline);
} catch (LastFmException $e) {
    $log('Error: ' . $e->getMessage());
    exit(1);
}
$log(sprintf('Top albums: %d new albums/EPs to add', count($albums)));
echo json_encode(['albums' => $albums], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
