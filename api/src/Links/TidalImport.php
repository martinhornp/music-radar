<?php

declare(strict_types=1);

namespace MusicRadar\Links;

use DateTimeImmutable;
use MusicRadar\MusicBrainz\MusicBrainzClient;
use MusicRadar\MusicBrainz\MusicBrainzException;
use PDO;
use Throwable;

/** Bounded TIDAL enrichment of stored releases. Never collects music or scores it. */
final class TidalImport
{
    public function __construct(private readonly PDO $db, private readonly MusicBrainzClient $mb, private readonly ?TidalClient $tidal = null)
    {
    }

    /**
     * The release's TIDAL album found by barcode (TIDAL's own API): accepted
     * only when exactly one album matches a barcode of the release with the
     * same number of tracks. Null = not decided here (no barcode, no match,
     * an error): the MusicBrainz lookup decides as before.
     */
    private function byBarcode(TidalLinkStore $store, string $id): ?array
    {
        return self::matchBarcodes($this->tidal, $store->barcodes($id));
    }

    /**
     * The rule of byBarcode() for any list of editions (also the top albums).
     *
     * @param list<array{barcode: string, release_mbid: string, tracks: int}> $editions
     */
    public static function matchBarcodes(?TidalClient $tidal, array $editions): ?array
    {
        if ($tidal === null || $editions === []) {
            return null;
        }
        try {
            $albums = $tidal->albumsByBarcode(array_column($editions, 'barcode'));
        } catch (Throwable) {
            return null;
        }
        $found = [];
        foreach ($editions as $e) {
            $album = $albums[$e['barcode']] ?? null;
            if ($album !== null && $album['tracks'] === $e['tracks']) {
                $found[$album['id']] = $e['release_mbid'];
            }
        }
        return count($found) === 1 ? ['status' => 'verified', 'album' => (string) array_key_first($found), 'edition' => reset($found), 'via' => 'barcode'] : null;
    }

    /** @param array{status: string, since: string}|null $recheck  see TidalLinkStore::due() */
    public function step(string $now, float $budgetSeconds = 7, ?string $from = null, ?array $recheck = null): array
    {
        if ($from !== null) {
            TidalLinkStore::validateFrom($from, $now);
        }
        $started = hrtime(true);
        $mbBefore = $this->mb->counters();
        $deadline = $started + (int) (max(0, $budgetSeconds) * 1_000_000_000);
        $base = new DateTimeImmutable($now);
        $clock = static fn () => $base->modify('+' . (int) ((hrtime(true) - $started) / 1_000_000_000) . ' seconds')->format(DATE_ATOM);
        $store = new TidalLinkStore($this->db);
        $store->install();
        if ($from !== null) {
            $store->enqueueFrom($from, $now);
        } else {
            $store->sync($now);
        }
        $checked = 0;
        $checkedNew = 0;
        $results = ['verified' => 0, 'missing' => 0, 'ambiguous' => 0, 'error' => 0, 'busy' => 0, 'barcode' => 0];
        $status = 'idle';
        $errors = [];
        $ambiguous = []; // release ids, so the log shows which releases the rules could not decide
        $pause = $store->pauseRemaining($now);
        // At most eight lookups per short PHP call. There is no daily quota.
        while ($pause === 0 && $checked < 8 && hrtime(true) + 6_200_000_000 < $deadline && ($row = $store->due($clock(), from: $from, recheck: $recheck)) !== null) {
            $store->reserve($row['id'], $clock());
            // TIDAL by barcode first: no MusicBrainz request when it decides.
            $match = $this->byBarcode($store, $row['id']);
            if ($match !== null) {
                $results['barcode']++;
            } else try {
                // Leave space after the core client's last MusicBrainz request.
                // Subsequent requests also use the client's normal throttle.
                $ready = hrtime(true) + 1_100_000_000;
                while (($remaining = $ready - hrtime(true)) > 0) {
                    usleep((int) ceil($remaining / 1000));
                }
                $unchanged = $row['identity_hash'] === null || $row['identity_hash'] === TidalMatch::identityHash($row, $row['tidal_credits']);
                $maxAge = $row['first_checked_at'] === null && $unchanged ? 86_400 : 0;
                $response = $this->mb->releaseEditions($row['id'], $maxAge);
                $match = TidalMatch::assess($row, $row['tidal_credits'] ?: [['mbid' => $row['artist_mbid']]], $response);
            } catch (Throwable $e) {
                $http = $e instanceof MusicBrainzException ? $e->httpStatus : 0;
                if ($http === 429 || $http === 503) {
                    // MusicBrainz said "wait": pause the service as before, but this is not an
                    // error and not an attempt - the release is tried again next night.
                    $pause = $store->pause($clock(), $e->retryAfterSeconds);
                    $store->deferBusy($row['id'], $clock());
                    $results['busy']++;
                    $checked++;
                    $status = 'busy';
                    continue;
                }
                // Store safe diagnostics, never arbitrary exception messages or URLs.
                $code = $http > 0 && $http !== 200 ? 'http_' . $http
                    : ($http === 200 ? 'invalid_response' : ($e instanceof MusicBrainzException ? 'request_failed' : 'unexpected_error'));
                $match = ['status' => 'error', 'error' => $code];
                $errors[] = ['release_id' => $row['id'], 'code' => $code];
                if ($http === 429 || $http >= 500) {
                    $pause = $store->pause($clock(), $e->retryAfterSeconds);
                    // Yield this release beyond the service pause, so a repeatedly
                    // failing item cannot monopolize other due retries either.
                    $match['retry_after'] = max(TidalLinkStore::ERROR_RETRY_DAYS * 86_400, $pause);
                }
            }
            if ($match['status'] !== 'error') {
                $store->serviceRecovered();
            }
            if ($match['status'] === 'ambiguous') {
                $ambiguous[] = $row['id'];
            }
            $results[$match['status']] = ($results[$match['status']] ?? 0) + 1;
            $checkedNew += $row['tidal_first'] ? 1 : 0;
            $store->save($row, $match, $clock());
            $checked++;
            $status = $match['status'];
        }
        $next = $store->due($clock(), true, $from, $recheck);
        $reserved = $next !== null && $store->due($clock(), from: $from, recheck: $recheck) === null
            ? max(0, strtotime($next['reserved_until'] ?? $now) - strtotime($clock())) : 0;
        $mbNow = $this->mb->counters();
        $result = ['pending' => $next !== null, 'retry_after' => max($pause, $reserved),
            // For the import log: this call's TIDAL work time and MusicBrainz requests.
            'seconds' => round((hrtime(true) - $started) / 1_000_000_000, 1),
            'mb_requests' => $mbNow['requests'] - $mbBefore['requests'], 'mb_busy' => $mbNow['busy'] - $mbBefore['busy'],
            'mb_wait_seconds' => $mbNow['wait_seconds'] - $mbBefore['wait_seconds'],
            'checked' => $checked, 'status' => $pause > 0 ? 'backoff' : $status,
            'errors' => $errors, 'ambiguous' => $ambiguous,
            // For the log: what this call did and what is left now.
            'results' => $results, 'checked_new' => $checkedNew, 'checked_retries' => $checked - $checkedNew - $results['busy'], // a "wait" is neither
            'queue' => $store->dueCounts($clock(), $from, $recheck)];
        return $from !== null ? $result + ['stage' => $store->stageSummary($from, $clock())]
            : $result + ['initial' => $store->summary(), 'backfill' => $store->summary(true)];
    }
}
