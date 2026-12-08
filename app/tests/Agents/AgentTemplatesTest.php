<?php

declare(strict_types=1);

namespace Pablo\Tests\Agents;

use Pablo\Agents\AgentTemplates;
use Pablo\Config\Config;
use Pablo\Config\GlobalConfig;
use Pablo\Tests\TempDir;
use PHPUnit\Framework\TestCase;

final class AgentTemplatesTest extends TestCase
{
    public function testAProjectWithoutTrackerEnablesNoProvider(): void
    {
        $dir = TempDir::create('templates-providers');
        file_put_contents($dir.'/a.yaml', "name: a\nissue_tracker:\n  provider: jira\n");
        file_put_contents($dir.'/b.yaml', "name: b\nissue_tracker:\n  provider: none\n");

        $this->assertSame(['jira'], (new AgentTemplates(new Config(new GlobalConfig())))->enabledProviders($dir));
    }
}
