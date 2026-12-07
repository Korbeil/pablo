<?php

declare(strict_types=1);

namespace Pablo\Provider\Tracker;

use Pablo\Support\Json;
use Pablo\Support\PabloError;

/**
 * Command lines and replies of twg, Atlassian's Teamwork Graph CLI, which
 * PABLO reads Jira (and its agents Confluence) through. The one place that
 * spells a twg call, so every one asks for the same plain JSON.
 *
 * twg answers every call with an envelope on stdout: `{data, pageInfo, meta}`
 * on success, `{ok: false, error: {message, statusCode}}` (exit 1) on
 * failure, human-readable progress and errors going to stderr. Callers run it
 * without the exit-code check and hand the output to decode(), so a failure
 * surfaces as twg's own one-line message rather than its multi-line stderr.
 */
final class Twg
{
    /**
     * twg is a native binary over Atlassian's cloud APIs (about a second a
     * call); a paginated changelog read may take several, hence the headroom.
     */
    public const TIMEOUT_S = 30;

    /**
     * A twg command line: `twg <command…> -o json --output-summary none`,
     * plus `--site <site>` when the project names its Atlassian site (else
     * twg uses its login's default site). `--output-summary none` keeps the
     * JSON plain even when the caller's environment has twg's agent mode on.
     *
     * @param list<string> $command e.g. ['jira', 'workitem', 'get', 'OMS-1']
     *
     * @return list<string>
     */
    public static function argv(array $command, ?string $site = null): array
    {
        $argv = ['twg', ...$command, '-o', 'json', '--output-summary', 'none'];
        if (null !== $site && '' !== $site) {
            array_push($argv, '--site', $site);
        }

        return $argv;
    }

    /**
     * The decoded envelope of a twg reply.
     *
     * @param string $what what was being read, for the error ("twg jira workitem get OMS-1")
     *
     * @return array<mixed>
     *
     * @throws PabloError on unreadable output or twg's own error envelope
     */
    public static function decode(string $out, string $what): array
    {
        $data = Json::decodeArray($out, "{$what} output");
        if (false === ($data['ok'] ?? null)) {
            $error = \is_array($data['error'] ?? null) ? $data['error'] : [];
            $message = \is_string($error['message'] ?? null) && '' !== $error['message'] ? $error['message'] : 'unknown error';
            $status = \is_int($error['statusCode'] ?? null) ? " (HTTP {$error['statusCode']})" : '';

            throw new PabloError("{$what} failed: {$message}{$status}");
        }

        return $data;
    }

    /**
     * The first record of a `get` reply's `data` list.
     *
     * @param array<mixed> $envelope
     *
     * @return array<mixed>
     *
     * @throws PabloError when the reply holds no record
     */
    public static function first(array $envelope, string $what): array
    {
        $records = $envelope['data'] ?? null;
        $first = \is_array($records) ? ($records[0] ?? null) : null;
        if (!\is_array($first)) {
            throw new PabloError("{$what} returned no record");
        }

        return $first;
    }
}
