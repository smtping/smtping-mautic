<?php

declare(strict_types=1);

namespace MauticPlugin\SmtpingBundle\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Minimal client for the SMTPing API, built on the Guzzle copy that ships with Mautic.
 */
class SmtpingClient
{
    public const BASE_URL = 'https://api.smtping.com/api/v1';
    public const BULK_MAX = 100000;

    // valid_catchall is retired; it is kept here only so older results stay in the safe band.
    private const SAFE = ['valid', 'alias', 'valid_catchall'];
    private const AVOID = ['invalid', 'spamtrap', 'disposable', 'blacklisted', 'complainer', 'spambot', 'inbox_full', 'no_reply'];

    private Client $http;

    public function __construct(private string $apiKey, float $timeout = 60.0, private int $maxRetries = 3)
    {
        $this->http = new Client([
            'base_uri'    => self::BASE_URL.'/',
            'timeout'     => $timeout,
            'http_errors' => false,
            'headers'     => [
                'X-API-Key'  => $apiKey,
                'Accept'     => 'application/json',
                'User-Agent' => 'smtping-mautic/1.2.1',
            ],
        ]);
    }

    public static function band(?string $status): string
    {
        if (in_array($status, self::SAFE, true)) {
            return 'safe';
        }
        if (in_array($status, self::AVOID, true)) {
            return 'avoid';
        }

        // catch_all, risky, risky_legacy, unknown, and any verdict added to the API later.
        return 'judgement';
    }

    /** The band the API returned; the local map only when it is missing. */
    public static function bandOf(array $row): string
    {
        $band = $row['band'] ?? null;

        return in_array($band, ['safe', 'avoid', 'judgement'], true) ? $band : self::band(isset($row['status']) ? (string) $row['status'] : null);
    }

    /**
     * "Catch-all resolved: 168 valid, 850 invalid" from a bulk job, or '' when the API gives no counts (older jobs).
     *
     * @param array<string, mixed> $state
     */
    public static function catchallResolved(array $state): string
    {
        $s = is_array($state['summary'] ?? null) ? $state['summary'] : [];
        if (!isset($s['catchAllResolvedValid'], $s['catchAllResolvedInvalid'])) {
            return '';
        }

        return sprintf('Catch-all resolved: %d valid, %d invalid', (int) $s['catchAllResolvedValid'], (int) $s['catchAllResolvedInvalid']);
    }

    /** @return array<string, mixed> */
    public function verify(string $email): array
    {
        $r = $this->request('POST', 'verify/single', ['email' => trim($email)]);
        $r['band'] = self::bandOf($r);

        return $r;
    }

    /**
     * Offline check, without any SMTP probe: lists and earlier verdicts only.
     * 1 credit for a reject or an earlier verdict, free when unknown.
     *
     * @return array<string, mixed>
     */
    public function offlineCheck(string $email): array
    {
        $email = trim($email);
        if ('' === $email) {
            throw new SmtpingException('An email address is required.');
        }

        return $this->request('POST', 'verify/offline', ['email' => $email]);
    }

    /**
     * Catch-all check of a domain. An email address is accepted: only its domain is checked.
     * 1 credit, free when cached or unknown.
     *
     * @return array<string, mixed>
     */
    public function catchallCheck(string $domainOrEmail): array
    {
        $value = trim($domainOrEmail);
        if ('' === $value) {
            throw new SmtpingException('A domain or an email address is required.');
        }

        return $this->request('POST', 'checks/catchall', str_contains($value, '@') ? ['email' => $value] : ['domain' => $value]);
    }

    /**
     * @param string[] $emails
     *
     * @return array<string, mixed>
     */
    public function createBulk(array $emails): array
    {
        return $this->request('POST', 'verify/bulk', ['emails' => array_values($emails)]);
    }

    /** @return array<string, mixed> */
    public function getBulk(string $jobId): array
    {
        return $this->request('GET', 'verify/bulk/'.rawurlencode($jobId));
    }

    /** @return array<int, array<string, mixed>> */
    public function bulkResults(string $jobId): array
    {
        $data = $this->request('GET', 'verify/bulk/'.rawurlencode($jobId).'/result');
        if (isset($data['results']) && is_array($data['results'])) {
            $data = $data['results'];
        }

        return array_values(array_filter($data, 'is_array'));
    }

    /** @return array<string, mixed> */
    public function credits(): array
    {
        return $this->request('GET', 'credits');
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $options = null === $body ? [] : ['json' => $body];
        // Only a GET is sent again after a lost answer: a second POST could start, and charge, the same list twice.
        // 429 and 503 are safe: nothing was done.
        $read = 'GET' === $method;
        for ($attempt = 0; ; ++$attempt) {
            try {
                $res = $this->http->request($method, $path, $options);
            } catch (GuzzleException $e) {
                if ($read && $attempt < $this->maxRetries) {
                    usleep($this->backoff($attempt + 1));
                    continue;
                }
                throw new SmtpingException('Network error: '.$e->getMessage(), 0);
            }

            $status = $res->getStatusCode();
            $text   = (string) $res->getBody();
            if ($status >= 200 && $status < 300) {
                $data = json_decode($text, true);

                return is_array($data) ? $data : [];
            }
            if ((429 === $status || 503 === $status || ($read && $status >= 500)) && $attempt < $this->maxRetries) {
                $retry = (int) $res->getHeaderLine('Retry-After');
                usleep($retry > 0 ? $retry * 1000000 : $this->backoff($attempt + 1));
                continue;
            }
            $data    = json_decode($text, true);
            $message = is_array($data) ? ($data['error'] ?? $data['message'] ?? null) : null;
            throw new SmtpingException(is_string($message) ? $message : 'SMTPing API returned HTTP '.$status, $status);
        }
    }

    private function backoff(int $attempt): int
    {
        return (int) (min(1000 * 2 ** ($attempt - 1), 15000) + random_int(0, 250)) * 1000;
    }
}
