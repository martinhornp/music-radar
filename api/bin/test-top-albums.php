<?php

declare(strict_types=1);

/**
 * Tests for "Bedøm albums" (your most played albums) against a SEPARATE test
 * database (default music_radar_test). Last.fm and MusicBrainz are simulated.
 *
 *   docker compose exec php php /var/www/api/bin/test-top-albums.php
 */

use MusicRadar\Controllers\TopAlbumsController;
use MusicRadar\Database\Database;
use MusicRadar\Feedback\FeedbackChange;
use MusicRadar\Feedback\FeedbackRepository;
use MusicRadar\Feedback\FeedbackSet;
use MusicRadar\Feedback\Schema;
use MusicRadar\Http\Request;
use MusicRadar\LastFm\LastFmClient;
use MusicRadar\Links\TidalClient;
use MusicRadar\MusicBrainz\MusicBrainzClient;
use MusicRadar\TopAlbums\TopAlbums;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$app = require __DIR__ . '/../bootstrap.php';
$dbCfg = ['name' => getenv('TEST_DB_NAME') ?: 'music_radar_test'] + $app->config['db'];
if (!str_ends_with($dbCfg['name'], '_test')) {
    fwrite(STDERR, "Refusing to run: the test database name must end in _test.\n");
    exit(2);
}
$failures = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : " - $detail") . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

$pdo = Database::connect($dbCfg);
foreach (['top_albums', 'release_feedback', 'release_feedback_log'] as $t) {
    $pdo->exec("DROP TABLE IF EXISTS $t");
}

echo "Resolving your most played albums (simulated Last.fm + MusicBrainz)\n";
$uuid = static fn (int $n) => sprintf('aaaaaaaa-0000-0000-0000-%012d', $n);
$artistId = 'bbbbbbbb-0000-0000-0000-000000000001';
$lastfmAlbums = [
    ['name' => 'Cruel World', 'artist' => ['name' => 'Holly Humberstone'], 'playcount' => '900', 'url' => 'x'],
    ['name' => 'A Single', 'artist' => ['name' => 'Holly Humberstone'], 'playcount' => '800', 'url' => 'x'],
    ['name' => 'Cruel World (Deluxe)', 'artist' => ['name' => 'Holly Humberstone'], 'playcount' => '50', 'url' => 'x'],
    ['name' => 'Old Record (Remastered)', 'artist' => ['name' => 'Holly Humberstone'], 'playcount' => '400', 'url' => 'x'],
];
$lfm = new LastFmClient(str_repeat('ab', 16), 10, static fn (string $url): array => [200, json_encode(['topalbums' => ['album' => $lastfmAlbums]]), '']);
$group = static fn (string $id, string $title, array $tags) => ['id' => $id, 'score' => 100, 'title' => $title, 'primary-type' => 'Album',
    'first-release-date' => '2026-01-23', 'tags' => $tags, 'artist-credit' => [['name' => 'Holly Humberstone', 'artist' => ['id' => $artistId, 'name' => 'Holly Humberstone']]]];
$mb = new MusicBrainzClient(null, 0, 15, 1, static function (string $url) use ($group, $uuid, $artistId): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $query = (string) ($q['query'] ?? '');
    if (str_starts_with($query, 'arid:')) {
        return [200, json_encode(['artists' => [['id' => $artistId, 'name' => 'Holly Humberstone', 'tags' => [['name' => 'indie pop', 'count' => 3]]]]]), ''];
    }
    $hits = match (true) {
        str_contains($query, 'releasegroup:"Cruel World"'), str_contains($query, 'releasegroup:"Cruel World (Deluxe)"')
            => [$group($uuid(1), 'Cruel World', [['name' => 'pop', 'count' => 1], ['name' => 'indie pop', 'count' => 4]])],
        str_contains($query, 'releasegroup:"Old Record"') => [$group($uuid(2), 'Old Record', [])],
        default => [],
    };
    return [200, json_encode(['count' => count($hits), 'release-groups' => $hits]), ''];
});
$log = [];
$albums = TopAlbums::resolve($lfm, $mb, 'me', static function (string $m) use (&$log): void {
    $log[] = $m;
});
check('albums and EPs only - a single is skipped', count($albums) === 2 && str_contains(implode(' ', $log), 'A Single'), json_encode($log));
check('the same album twice counts once (plays added)', $albums[0]['id'] === $uuid(1) && $albums[0]['plays'] === 950, json_encode($albums[0]));
check('most played first', $albums[0]['plays'] >= $albums[1]['plays']);
check('genre tags, strongest first', $albums[0]['tags'] === ['indie pop', 'pop'], json_encode($albums[0]['tags']));
check('an edition in the Last.fm name is tried without it (Old Record (Remastered))', ($albums[1]['title'] ?? '') === 'Old Record');
check('an album without tags gets the tags of its artist', $albums[1]['tags'] === ['indie pop'], json_encode($albums[1]['tags']));

echo "Import: adds what is missing, never changes what is there\n";
$top = new TopAlbums($pdo);
check('stored', $top->addMissing([$albums[0]], date(DATE_ATOM)) === 1 && $top->count() === 1);
$changed = ['plays' => 1] + $albums[0];
check('a new run adds only the missing album (e.g. after a MusicBrainz error)', $top->addMissing([$changed, $albums[1]], date(DATE_ATOM)) === 1 && $top->count() === 2);
check('...and leaves an album already in the list as it was', $top->all()[0]['plays'] === 950);
check('the same list again adds nothing', $top->addMissing($albums, date(DATE_ATOM)) === 0 && $top->count() === 2);
check('resolve stops at the chosen number (top N)', count(TopAlbums::resolve($lfm, $mb, 'me', static fn () => null, 1)) === 1);
$bad = null;
try {
    (new TopAlbums($pdo))->addMissing([['id' => 'not-an-id'] + $albums[0]], date(DATE_ATOM));
} catch (InvalidArgumentException $e) {
    $bad = $e;
}
check('invalid entries are refused', $bad !== null);

echo "List and ratings\n";
$list = json_decode(json_encode((new TopAlbumsController(static fn () => $pdo))->index(new Request('GET', '/top-albums'))->data), true);
check('GET /api/top-albums: most played first, with plays', $list['total'] === 2 && $list['albums'][0]['plays'] === 950
    && $list['albums'][0]['release']['id'] === $uuid(1), json_encode($list));
$entry = $top->entry($uuid(1));
check('an old album is a release like any other (artist, tags, date)', $entry['artistMbid'] === $artistId && $entry['tags'] !== []
    && $entry['releaseDate'] === '2026-01-23' && $entry['title'] === 'Cruel World' && $entry['genre'] !== null, json_encode($entry));
check('an album not in the list has no entry', $top->entry($uuid(9)) === null);
Schema::ensure($pdo);
$repo = new FeedbackRepository($pdo);
$repo->apply($uuid(1), FeedbackChange::fromInput(['rating' => 5]), $entry);
$engine = FeedbackSet::fromRepository($repo)->forEngine();
check('a rating is ordinary feedback the engine learns from (artist and tags)', ($engine['ratings'][0]['stars'] ?? null) === 5
    && $engine['ratings'][0]['artist_mbid'] === $artistId && $engine['ratings'][0]['tags'] !== [], json_encode($engine));

echo "Last 12 months and TIDAL links\n";
$lfmUrl = '';
$lfm12 = new LastFmClient(str_repeat('ab', 16), 10, static function (string $url) use (&$lfmUrl, $lastfmAlbums): array {
    $lfmUrl = $url;
    return [200, json_encode(['topalbums' => ['album' => $lastfmAlbums]]), ''];
});
TopAlbums::resolve($lfm12, $mb, 'me', static fn () => null, 1);
check('the import asks Last.fm for the last 12 months', str_contains($lfmUrl, 'period=12month'), $lfmUrl);
check('every album starts without a TIDAL lookup', array_column($top->tidalUnchecked(), 'id') === [$uuid(1), $uuid(2)]);
echo "Search in batches, never again for stored albums, within a deadline\n";
$searches = [];
$batchMb = new MusicBrainzClient(null, 0, 15, 1, static function (string $url) use (&$searches, $group, $uuid): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $query = (string) ($q['query'] ?? '');
    $searches[] = $query;
    $hits = [];
    if (str_contains($query, 'releasegroup:"Cruel World"')) {
        $hits[] = $group($uuid(1), 'Cruel World', [['name' => 'pop', 'count' => 1]]);
    }
    if (str_contains($query, 'releasegroup:"Old Record"')) {
        $hits[] = $group($uuid(2), 'Old Record', [['name' => 'rock', 'count' => 1]]);
    }
    return [200, json_encode(['count' => count($hits), 'release-groups' => $hits]), ''];
});
$found = TopAlbums::resolve($lfm, $batchMb, 'me', static fn () => null);
check('one search for the whole batch, a single search only for the album without a match (2, not 5)',
    count($searches) === 2 && str_contains($searches[1], 'releasegroup:"A Single"') && !str_contains($searches[1], 'Cruel World'), json_encode($searches));
check('...with the same albums as one by one (edition dropped, two spellings counted once)',
    array_column($found, 'id') === [$uuid(1), $uuid(2)] && $found[0]['plays'] === 950, json_encode($found));
$searches = [];
$stored = [['id' => $uuid(1), 'title' => 'Cruel World', 'artist_name' => 'Holly Humberstone']];
$found = TopAlbums::resolve($lfm, $batchMb, 'me', static fn () => null, 10, $stored);
check('an album already stored is not searched and not sent again', array_column($found, 'id') === [$uuid(2)]
    && !str_contains(implode(' ', $searches), 'Cruel World"') , json_encode($searches));
check('...but it counts towards the top N', TopAlbums::resolve($lfm, $batchMb, 'me', static fn () => null, 1, $stored) === []);
$searches = [];
$lines = [];
$found = TopAlbums::resolve($lfm, $batchMb, 'me', static function (string $m) use (&$lines): void {
    $lines[] = $m;
}, 10, [], time() - 1);
check('at the deadline it stops searching and returns what it has', $found === [] && $searches === []
    && str_contains(implode(' ', $lines), 'Time is up'), json_encode($lines));

echo "TIDAL links: barcodes for many albums at once, single lookups only for the rest\n";
$albums = $top->tidalUnchecked();
$mbCalls = [];
$fakeMb = static function (array $search, array $browse, int $status = 200) use (&$mbCalls): MusicBrainzClient {
    return new MusicBrainzClient(null, 0, 15, 1, static function (string $url) use ($search, $browse, $status, &$mbCalls): array {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $mbCalls[] = isset($q['query']) ? 'search' : 'lookup';
        if ($status !== 200) {
            return [$status, '{}', ''];
        }
        return isset($q['query']) ? [200, json_encode(['count' => count($search), 'releases' => $search]), '']
            : [200, json_encode(['release-count' => count($browse), 'releases' => $browse]), ''];
    });
};
$edition = static fn (array $extra) => $extra + ['id' => 'cccccccc-0000-0000-0000-000000000001', 'status' => 'Official', 'title' => 'Cruel World',
    'media' => [['format' => 'Digital Media', 'track-count' => 10]], 'artist-credit' => [['artist' => ['id' => $artistId]]], 'relations' => []];
$withBarcode = [['id' => 'cccccccc-0000-0000-0000-000000000001', 'release-group' => ['id' => $uuid(1)], 'barcode' => '0000000000017', 'track-count' => 10]];
$relation = [$edition(['relations' => [['type' => 'streaming', 'url' => ['resource' => 'https://tidal.com/album/555']]]])];
$tidalApi = static fn (int $tracks) => new TidalClient('id', 'secret', transport: static fn (string $url): array => str_contains($url, '/oauth2/token')
    ? [200, json_encode(['access_token' => 't', 'expires_in' => 14400])]
    : [200, json_encode(['data' => [['id' => '9001', 'attributes' => ['barcodeId' => '0000000000017', 'numberOfItems' => $tracks]]]])]);
$links = static fn (array $results) => array_column($results, 'album', 'id');
$quiet = static fn () => null;
$r = TopAlbums::tidalLinks($fakeMb($withBarcode, $relation), $tidalApi(10), $albums, null, $quiet);
check('a barcode on TIDAL with the same number of tracks gives the link; one search for both albums, a lookup only for the other',
    $links($r) === [$uuid(1) => '9001', $uuid(2) => null] && $mbCalls === ['search', 'lookup'], json_encode([$r, $mbCalls]));
$mbCalls = [];
$r = TopAlbums::tidalLinks($fakeMb($withBarcode, $relation), $tidalApi(12), $albums, null, $quiet);
check('another number of tracks: the TIDAL relation on MusicBrainz decides (same rules as the daily import)',
    $links($r) === [$uuid(1) => '555', $uuid(2) => null] && $mbCalls === ['search', 'lookup', 'lookup'], json_encode([$r, $mbCalls]));
$mbCalls = [];
$r = TopAlbums::tidalLinks($fakeMb([], $relation), null, $albums, null, $quiet);
check('without TIDAL credentials: MusicBrainz relations only', $links($r) === [$uuid(1) => '555', $uuid(2) => null] && $mbCalls === ['lookup', 'lookup']);
$r = TopAlbums::tidalLinks($fakeMb([], [], 500), $tidalApi(10), $albums, null, $quiet);
check('a failed lookup is not a result (tried again next run)', $r === []);
$mbCalls = [];
$r = TopAlbums::tidalLinks($fakeMb($withBarcode, $relation), $tidalApi(10), $albums, time() - 1, $quiet);
check('at the deadline it stops and returns what it has', $r === [] && $mbCalls === []);
check('links are stored, "none found" too', $top->saveTidal([['id' => $uuid(1), 'album' => '555'], ['id' => $uuid(2), 'album' => null]], date(DATE_ATOM)) === 2
    && $top->tidalUnchecked() === []);
$list = json_decode(json_encode((new TopAlbumsController(static fn () => $pdo))->index(new Request('GET', '/top-albums'))->data), true);
check('the "Bedøm albums" list carries the TIDAL link', $list['albums'][0]['release']['tidalAlbumId'] === '555'
    && $list['albums'][1]['release']['tidalAlbumId'] === null, json_encode(array_column(array_column($list['albums'], 'release'), 'tidalAlbumId')));
$bad = null;
try {
    $top->saveTidal([['id' => $uuid(1), 'album' => 'https://evil.example']], date(DATE_ATOM));
} catch (InvalidArgumentException $e) {
    $bad = $e;
}
check('an invalid TIDAL id is refused', $bad !== null && $top->entry($uuid(1))['tidalAlbumId'] === '555');

echo $failures === 0 ? "All tests passed.\n" : "$failures test(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
