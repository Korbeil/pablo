<?php

declare(strict_types=1);

namespace Pablo\Tests\Config;

use Pablo\Config\TrackerConfig;
use Pablo\Support\PabloError;
use PHPUnit\Framework\TestCase;

final class TrackerConfigTest extends TestCase
{
    public function testReadsTheIssueTrackerSection(): void
    {
        $tracker = TrackerConfig::fromYaml(['issue_tracker' => [
            'provider' => 'jira', 'identity' => 'me', 'project_key' => 'ACME', 'site' => 'acme.atlassian.net',
        ]], 'p.yaml');
        $this->assertNotNull($tracker);

        $this->assertSame('jira', $tracker->provider);
        $this->assertSame('me', $tracker->identity);
        $this->assertSame('ACME', $tracker->projectKey);
        $this->assertSame('acme.atlassian.net', $tracker->site);
    }

    public function testProviderNoneMeansNoTracker(): void
    {
        $this->assertNull(TrackerConfig::fromYaml(['issue_tracker' => ['provider' => 'none']], 'p.yaml'));
    }

    public function testMissingProviderSuggestsNone(): void
    {
        $this->expectException(PabloError::class);
        $this->expectExceptionMessage("p.yaml: missing required key 'issue_tracker.provider' (set it to 'none' for a project without an issue tracker)");

        TrackerConfig::fromYaml(['issue_tracker' => ['identity' => 'me']], 'p.yaml');
    }

    public function testMissingSectionSuggestsNone(): void
    {
        $this->expectException(PabloError::class);
        $this->expectExceptionMessage("missing required key 'issue_tracker.provider' (set it to 'none'");

        TrackerConfig::fromYaml([], 'p.yaml');
    }

    public function testMissingProjectKey(): void
    {
        $this->expectException(PabloError::class);
        $this->expectExceptionMessage("p.yaml: missing required key 'issue_tracker.project_key'");

        TrackerConfig::fromYaml(['issue_tracker' => ['provider' => 'github', 'identity' => 'me']], 'p.yaml');
    }
}
