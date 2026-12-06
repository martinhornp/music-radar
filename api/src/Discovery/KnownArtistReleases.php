<?php

declare(strict_types=1);

namespace MusicRadar\Discovery;

use MusicRadar\MusicBrainz\MusicBrainzClient;
use MusicRadar\MusicBrainz\MusicBrainzException;

/**
 * New albums/EPs from artists the listener already knows (the music profile),
 * found directly per artist - independent of any AI judgement. A release from
 * a "following" artist is always included in the recommendations; releases
 * from "interested" artists are always listed and evaluated.
 */
final class KnownArtistReleases
{
    public function __construct(private readonly MusicBrainzClient $mb, private $log = null)
    {
    }

    /**
     * @param list<array<string, mixed>> $profileArtists  'artists' from the music profile
     * @return array{releases: list<array<string, mixed>>, checked: int, skipped: list<string>, errors: list<string>}
     */
    public function find(array $profileArtists, string $from, string $to): array
    {
        $releases = [];
        $skipped = [];
        $errors = [];
        $checked = 0;
        foreach ($profileArtists as $a) {
            if (!self::watched($a)) {
                if (($a['watch']['level'] ?? null) !== 'ignored') {
                    $skipped[] = $a['name'];
                }
                continue;
            }
            $checked++;
            if ($this->log) {
                ($this->log)("Known artist $checked: {$a['name']}");
            }
            try {
                $releases = [...$releases, ...$this->forArtist($a, $from, $to)];
            } catch (MusicBrainzException $e) {
                $errors[] = "{$a['name']}: {$e->getMessage()}";
            }
        }
        return ['releases' => $releases, 'checked' => $checked, 'skipped' => $skipped, 'errors' => $errors];
    }

    /** An artist from the profile that is monitored (has an MBID, not ignored). */
    public static function watched(array $a): bool
    {
        return ($a['musicbrainz']['mbid'] ?? null) !== null && ($a['watch']['level'] ?? 'interested') !== 'ignored';
    }

    /** Artists per MusicBrainz search request. */
    public const BATCH = 25;

    /** New releases of one known artist in the window - see forArtists(). */
    public function forArtist(array $a, string $from, string $to): array
    {
        return $this->forArtists([$a], $from, $to);
    }

    /**
     * New albums/EPs of known artists in the window, found with one search
     * request per 100 hits: only release groups dated in the window (or with
     * only a month/year that can fall in it), never whole discographies. Also
     * collaborations where an artist is credited second or later.
     *
     * @param list<array<string, mixed>> $artists  watched profile artists (at most BATCH)
     * @throws MusicBrainzException
     * @return list<array<string, mixed>>
     */
    public function forArtists(array $artists, string $from, string $to): array
    {
        $byMbid = [];
        foreach ($artists as $a) {
            $byMbid[$a['musicbrainz']['mbid']] = $a;
        }
        if ($byMbid === []) {
            return [];
        }
        // Dates known only to the month or year are stored as 2026-11 / 2026.
        $partial = [];
        for ($m = substr($from, 0, 7); $m <= substr($to, 0, 7); $m = date('Y-m', strtotime("$m-01 +1 month"))) {
            $partial[] = "firstreleasedate:$m";
            $partial[substr($m, 0, 4)] = 'firstreleasedate:' . substr($m, 0, 4);
        }
        $query = 'arid:(' . implode(' OR ', array_keys($byMbid)) . ")"
            . " AND (firstreleasedate:[$from TO $to] OR " . implode(' OR ', $partial) . ')'
            . ' AND (primarytype:album OR primarytype:ep)';
        $releases = [];
        $offset = 0;
        do {
            $page = $this->mb->searchReleaseGroups($query, 100, $offset);
            foreach ($page['release-groups'] as $rg) {
                $release = $this->release($rg, $byMbid, $from, $to);
                if ($release !== null) {
                    $releases[$release['id']] = $release;
                }
            }
            $offset += 100;
        } while ($page['release-groups'] !== [] && $offset < $page['count']);
        return array_values($releases);
    }

    /** One search hit as a candidate, or null when it is not new music in the window. */
    private function release(array $rg, array $byMbid, string $from, string $to): ?array
    {
        $date = (string) ($rg['first-release-date'] ?? '');
        if ($date === '' || !CandidateFinder::newMusicType($rg) || ($rg['artist-credit'] ?? []) === []) {
            return null;
        }
        // Partial dates (2026-10 / 2026) count if they can fall in the window.
        // 2026 -> 2026-01-01, 2026-10 -> 2026-10-01, full dates unchanged
        $start = substr($date . substr('-01-01', strlen($date) - 4), 0, 10);
        $end = strlen($date) === 4 ? "$date-12-31" : (strlen($date) === 7 ? date('Y-m-t', strtotime("$date-01")) : $date);
        if ($end < $from || $start > $to) {
            return null;
        }
        // The watched artist this release belongs to: the first one credited on it.
        $watched = null;
        foreach ($rg['artist-credit'] as $c) {
            if (isset($byMbid[$c['artist']['id'] ?? ''])) {
                $watched = $byMbid[$c['artist']['id']];
                break;
            }
        }
        if ($watched === null) {
            return null;
        }
        $level = $watched['watch']['level'] ?? 'interested';
        return [
            'id' => (string) $rg['id'],
            'title' => (string) $rg['title'],
            'type' => (string) $rg['primary-type'],
            'first_release_date' => $date,
            'date_note' => match (strlen($date)) {
                10 => null,
                7 => 'only the month is known',
                default => 'only the year is known - may be older than this window',
            },
            // The release's own credit (a collaboration keeps every artist, in
            // MusicBrainz' order) - never replaced by the profile artist.
            'artist' => CandidateFinder::artist($rg['artist-credit']),
            'watch_level' => $level,
            'release_tags' => [],
            'source' => "known_artist:$level",
            'musicbrainz_url' => "https://musicbrainz.org/release-group/{$rg['id']}",
        ];
    }
}
