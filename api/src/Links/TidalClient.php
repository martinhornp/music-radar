<?php

declare(strict_types=1);

namespace MusicRadar\Links;

use Closure;
use RuntimeException;

/**
 * TIDAL's official API (openapi.tidal.com/v2), app login only (client
 * credentials, no user): albums by barcode. Free; the credentials are
 * secrets (config.local.php / TIDAL_CLIENT_ID + TIDAL_CLIENT_SECRET).
 */
final class TidalClient
{
    private const TOKEN_URL = 'https://auth.tidal.com/v1/oauth2/token';
    private const API = 'https://openapi.tidal.com/v2/';
    private const USER_AGENT = 'MartinsMusicRadar/0.1 ( https://musik.hornpedersen.dk )';

    private ?string $token = null;
    private int $tokenUntil = 0;
    private int $requests = 0;

    /**
     * @param Closure(string $url, list<string> $headers, ?string $post): array{int, ?string}|null $transport
     *        replaces the HTTP call (tests): status and body
     */
    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $countryCode = 'DK',
        private readonly ?Closure $transport = null,
    ) {
    }

    /** A client from the config, or null when no credentials are set. */
    public static function fromConfig(array $config): ?self
    {
        $id = (string) ($config['tidal']['client_id'] ?? '');
        $secret = (string) ($config['tidal']['client_secret'] ?? '');
        return $id !== '' && $secret !== '' ? new self($id, $secret) : null;
    }

    /**
     * TIDAL albums for up to 20 barcodes, keyed by barcode: id, title and
     * number of tracks. A barcode TIDAL does not have in the country is absent.
     *
     * @param list<string> $barcodes
     * @return array<string, array{id: string, title: string, tracks: int}>
     * @throws RuntimeException  on any failed request (callers fall back)
     */
    public function albumsByBarcode(array $barcodes): array
    {
        $barcodes = array_slice(array_values(array_unique(array_filter($barcodes, static fn ($b) => preg_match('/^\d{8,14}$/', (string) $b)))), 0, 20);
        if ($barcodes === []) {
            return [];
        }
        $query = 'countryCode=' . rawurlencode($this->countryCode) . '&'
            . implode('&', array_map(static fn ($b) => 'filter%5BbarcodeId%5D=' . rawurlencode((string) $b), $barcodes));
        [$status, $body] = $this->http(self::API . 'albums?' . $query, ['Authorization: Bearer ' . $this->token(), 'Accept: application/vnd.api+json']);
        $data = json_decode((string) $body, true);
        if ($status !== 200 || !is_array($data) || !is_array($data['data'] ?? null)) {
            throw new RuntimeException("TIDAL returned HTTP $status for an album lookup");
        }
        $albums = [];
        foreach ($data['data'] as $a) {
            $barcode = (string) ($a['attributes']['barcodeId'] ?? '');
            if ($barcode !== '' && isset($a['id'])) {
                $albums[$barcode] = ['id' => (string) $a['id'], 'title' => (string) ($a['attributes']['title'] ?? ''),
                    'tracks' => (int) ($a['attributes']['numberOfItems'] ?? 0)];
            }
        }
        return $albums;
    }

    /** Requests sent (token + lookups), for the import log. */
    public function requests(): int
    {
        return $this->requests;
    }

    private function token(): string
    {
        if ($this->token !== null && time() < $this->tokenUntil) {
            return $this->token;
        }
        [$status, $body] = $this->http(self::TOKEN_URL, [
            'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
            'Content-Type: application/x-www-form-urlencoded',
        ], 'grant_type=client_credentials');
        $data = json_decode((string) $body, true);
        if ($status !== 200 || !is_string($data['access_token'] ?? null)) {
            // Never include the response: it could echo the client id.
            throw new RuntimeException("TIDAL login failed (HTTP $status)");
        }
        $this->token = $data['access_token'];
        $this->tokenUntil = time() + max(60, (int) ($data['expires_in'] ?? 3600) - 60);
        return $this->token;
    }

    /** @return array{int, ?string} */
    private function http(string $url, array $headers, ?string $post = null): array
    {
        $this->requests++;
        if ($this->transport !== null) {
            return ($this->transport)($url, $headers, $post);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return [$status, $body === false ? null : (string) $body];
    }
}
