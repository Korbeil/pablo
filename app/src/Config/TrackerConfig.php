<?php

declare(strict_types=1);

namespace Pablo\Config;

use Pablo\Support\PabloError;

/**
 * issue_tracker.*: where the project's issues live.
 *
 * `issue_tracker.provider: none` (Config::NO_TRACKER) declares a project
 * without one: fromYaml() returns null, and ProjectConfig::$tracker is null.
 */
final class TrackerConfig
{
    public function __construct(
        public readonly string $provider,
        public readonly string $identity,
        public readonly string $projectKey,
        public readonly ?string $site = null,
    ) {
    }

    /**
     * The project's tracker, or null for `provider: none`.
     *
     * @param array<string, mixed> $project already checked by ConfigSchema (see Config)
     */
    public static function fromYaml(array $project, string $file): ?self
    {
        // One of Config::PROVIDERS or Config::NO_TRACKER (checked by the schema), when set.
        $provider = (string) ConfigValues::optional($project, 'issue_tracker.provider');
        if ('' === $provider) {
            throw new PabloError("{$file}: missing required key 'issue_tracker.provider' (set it to '".Config::NO_TRACKER."' for a project without an issue tracker)");
        }
        if (Config::NO_TRACKER === $provider) {
            return null;
        }
        $identity = (string) ConfigValues::required($project, 'issue_tracker.identity', $file);
        $projectKey = $project['issue_tracker']['project_key'] ?? null;
        if (null === $projectKey) {
            throw new PabloError(\sprintf("%s: missing required key 'issue_tracker.project_key'", $file));
        }

        return new self(
            provider: $provider,
            identity: $identity,
            projectKey: (string) $projectKey,
            site: $project['issue_tracker']['site'] ?? null,
        );
    }
}
