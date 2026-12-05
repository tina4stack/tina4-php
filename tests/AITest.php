<?php

/*
 * Copyright (c) 2026 Code Infinity
 * SPDX-License-Identifier: MPL-2.0
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */


/**
 * Tina4 — The Intelligent Native Application 4ramework
 * Copyright (c) 2026 Code Infinity
 * License: MPL-2.0 https://mozilla.org/MPL/2.0/
 */

use PHPUnit\Framework\TestCase;
use Tina4\AITools;

class AITest extends TestCase
{
    private string $tempDir;

    /** @var array<string, string|false> the real HOME / USERPROFILE, restored in tearDown() */
    private array $savedHome = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/tina4_ai_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);

        // installAll() installs skills to the project AND to ~/.claude/skills.
        // Point the home directory at a scratch folder, or every run of this
        // suite overwrites the developer's real global skills with whatever ref
        // this checkout pins.
        mkdir($this->tempDir . '/home', 0755, true);
        foreach (['HOME', 'USERPROFILE'] as $var) {
            $this->savedHome[$var] = getenv($var);
            putenv($var . '=' . $this->tempDir . '/home');
        }
        // installAll() also runs `pip install --upgrade tina4-ai`. PIP_TARGET
        // (pip's own env form of --target) lands that in the scratch dir
        // instead of upgrading a package in the developer's real Python.
        $this->savedHome['PIP_TARGET'] = getenv('PIP_TARGET');
        putenv('PIP_TARGET=' . $this->tempDir . '/pip-target');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedHome as $var => $value) {
            putenv($value === false ? $var : $var . '=' . $value);
        }
        $this->removeDir($this->tempDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    // ── AI_TOOLS constant ──

    public function testAiToolsIsArray(): void
    {
        $this->assertIsArray(AITools::$AI_TOOLS);
        $this->assertNotEmpty(AITools::$AI_TOOLS);
    }

    public function testAiToolsHasSevenTools(): void
    {
        $this->assertCount(7, AITools::$AI_TOOLS);
    }

    public function testAiToolsHaveRequiredKeys(): void
    {
        foreach (AITools::$AI_TOOLS as $tool) {
            $this->assertArrayHasKey('name', $tool);
            $this->assertArrayHasKey('description', $tool);
            $this->assertArrayHasKey('context_file', $tool);
        }
    }

    public function testAiToolsIncludeExpectedTools(): void
    {
        $names = array_column(AITools::$AI_TOOLS, 'name');
        $this->assertContains('claude-code', $names);
        $this->assertContains('cursor', $names);
        $this->assertContains('copilot', $names);
        $this->assertContains('windsurf', $names);
        $this->assertContains('aider', $names);
        $this->assertContains('cline', $names);
        $this->assertContains('codex', $names);
    }

    // ── isInstalled() ──

    public function testIsInstalledReturnsFalseWhenContextFileAbsent(): void
    {
        $tool = ['name' => 'cursor', 'context_file' => '.cursorules'];
        $this->assertFalse(AITools::isInstalled($this->tempDir, $tool));
    }

    public function testIsInstalledReturnsTrueWhenContextFilePresent(): void
    {
        $tool = ['name' => 'claude-code', 'context_file' => 'CLAUDE.md'];
        file_put_contents($this->tempDir . '/CLAUDE.md', 'context');
        $this->assertTrue(AITools::isInstalled($this->tempDir, $tool));
    }

    public function testIsInstalledHandlesNestedPath(): void
    {
        $tool = ['name' => 'copilot', 'context_file' => '.github/copilot-instructions.md'];
        mkdir($this->tempDir . '/.github', 0755, true);
        file_put_contents($this->tempDir . '/.github/copilot-instructions.md', 'context');
        $this->assertTrue(AITools::isInstalled($this->tempDir, $tool));
    }

    // ── installSelected() ──

    public function testInstallSelectedSingleToolByNumber(): void
    {
        $created = AITools::installSelected($this->tempDir, '2'); // cursor
        $this->assertNotEmpty($created);
        $this->assertFileExists($this->tempDir . '/.cursorules');
    }

    public function testInstallSelectedMultipleTools(): void
    {
        $created = AITools::installSelected($this->tempDir, '1,2');
        $this->assertFileExists($this->tempDir . '/CLAUDE.md');
        $this->assertFileExists($this->tempDir . '/.cursorules');
    }

    public function testInstallSelectedAll(): void
    {
        AITools::installSelected($this->tempDir, 'all');
        $this->assertFileExists($this->tempDir . '/CLAUDE.md');
        $this->assertFileExists($this->tempDir . '/.cursorules');
        $this->assertFileExists($this->tempDir . '/.windsurfrules');
        $this->assertFileExists($this->tempDir . '/CONVENTIONS.md');
        $this->assertFileExists($this->tempDir . '/.clinerules');
        $this->assertFileExists($this->tempDir . '/AGENTS.md');
    }

    public function testInstallSelectedAlwaysOverwrites(): void
    {
        file_put_contents($this->tempDir . '/CLAUDE.md', 'old content');
        AITools::installSelected($this->tempDir, '1');
        $this->assertNotEquals('old content', file_get_contents($this->tempDir . '/CLAUDE.md'));
    }

    public function testInstallSelectedCreatesParentDirectories(): void
    {
        AITools::installSelected($this->tempDir, '3'); // copilot
        $this->assertFileExists($this->tempDir . '/.github/copilot-instructions.md');
    }

    public function testInstallSelectedReturnsArray(): void
    {
        $result = AITools::installSelected($this->tempDir, '4'); // windsurf
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testInstallSelectedIgnoresInvalidNumbers(): void
    {
        $result = AITools::installSelected($this->tempDir, '99');
        $this->assertIsArray($result);
    }

    public function testInstallSelectedHandlesEmptySelection(): void
    {
        $result = AITools::installSelected($this->tempDir, '');
        $this->assertIsArray($result);
    }

    // ── installAll() ──

    public function testInstallAllCreatesAllContextFiles(): void
    {
        AITools::installAll($this->tempDir);
        $this->assertFileExists($this->tempDir . '/CLAUDE.md');
        $this->assertFileExists($this->tempDir . '/.cursorules');
        $this->assertFileExists($this->tempDir . '/.windsurfrules');
        $this->assertFileExists($this->tempDir . '/CONVENTIONS.md');
        $this->assertFileExists($this->tempDir . '/.clinerules');
        $this->assertFileExists($this->tempDir . '/AGENTS.md');
    }

    public function testInstallAllReturnsArray(): void
    {
        $result = AITools::installAll($this->tempDir);
        $this->assertIsArray($result);
        $this->assertGreaterThanOrEqual(count(AITools::$AI_TOOLS), count($result));
    }

    /**
     * Regression: installAll() also installs skills GLOBALLY (HOME). Running this
     * suite once rewrote 38 files in a developer's real ~/.claude/skills. setUp()
     * points HOME/USERPROFILE at the scratch dir; prove the global copy landed
     * THERE, so the redirect is real and not merely declared.
     */
    public function testInstallAllWritesGlobalSkillsUnderTheScratchHomeNotTheRealOne(): void
    {
        $scratchHome = $this->tempDir . '/home';
        $this->assertSame($scratchHome, getenv('HOME'));
        $this->assertSame($scratchHome, getenv('USERPROFILE'));
        // Skills come from the tag of the running version. On a release branch
        // that tag does not exist until the release is cut, so fetch from v3:
        // this test is about where the global copy lands, not which ref.
        $this->savedHome['TINA4_SKILLS_REF'] = getenv('TINA4_SKILLS_REF');
        putenv('TINA4_SKILLS_REF=v3');

        AITools::installAll($this->tempDir);

        $projectSkills = glob($this->tempDir . '/.claude/skills/*/SKILL.md') ?: [];
        $this->assertNotEmpty($projectSkills, 'installAll() must install at least one skill (network fetch)');
        foreach ($projectSkills as $skillMd) {
            $skill = basename(dirname($skillMd));
            $this->assertFileExists("{$scratchHome}/.claude/skills/{$skill}/SKILL.md",
                "the global copy of {$skill} must land in the scratch HOME");
        }
    }

    public function testInstallAllCreatesSubdirectories(): void
    {
        AITools::installAll($this->tempDir);
        $this->assertDirectoryExists($this->tempDir . '/.claude');
        $this->assertDirectoryExists($this->tempDir . '/.github');
    }

    // ── generateContext() ──

    public function testGenerateContextReturnsNonEmptyString(): void
    {
        $context = AITools::generateContext();
        $this->assertIsString($context);
        $this->assertNotEmpty($context);
    }

    public function testGenerateContextIncludesTina4Reference(): void
    {
        $context = AITools::generateContext();
        $this->assertStringContainsString('Tina4', $context);
        $this->assertStringContainsString('tina4.com', $context);
    }

    public function testGenerateContextIncludesSkillsTable(): void
    {
        $context = AITools::generateContext();
        $this->assertStringContainsString('Skill', $context);
    }

    public function testCursorAndClineContextsAreByteIdentical(): void
    {
        // Cursor and Cline share one body via AITools::cursorStyleContext();
        // lock the dedup so a future edit to one cannot silently diverge them,
        // and confirm the shared body still carries its sections.
        $cursor = AITools::generateContext('cursor');
        $cline = AITools::generateContext('cline');
        $this->assertSame($cursor, $cline);
        $this->assertStringContainsString('## Route Example', $cursor);
        $this->assertStringContainsString('## ORM Example', $cursor);
        $this->assertStringContainsString('## Documentation', $cursor);
    }

    // ── Status report (if present) ──

    public function testStatusReportWithDetectedTools(): void
    {
        // Test that isInstalled correctly reports installed status
        $tool = AITools::$AI_TOOLS[0]; // claude-code
        file_put_contents($this->tempDir . '/' . $tool['context_file'], 'ctx');
        $this->assertTrue(AITools::isInstalled($this->tempDir, $tool));

        // Verify other tools show as not installed
        $otherTool = AITools::$AI_TOOLS[1]; // cursor
        $this->assertFalse(AITools::isInstalled($this->tempDir, $otherTool));
    }
}
