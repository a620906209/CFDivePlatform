<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * PHP 執行環境一致性測試（spec: runtime-platform）。
 *
 * 正式 image、GitHub CI、Gitea CI 與 composer.json 的 PHP 主次版本曾經各自漂移
 * （8.2 / 8.2 / 8.4），導致 CI 綠燈不代表正式環境的行為。
 * 任何一處漂移都必須讓測試失敗，而且訊息要指出是哪個檔案。
 */
class RuntimePlatformTest extends TestCase
{
    private const COMPOSER_FILE = 'composer.json';

    private const DOCKERFILE = 'Dockerfile';

    private const GITHUB_WORKFLOW = '.github/workflows/test.yml';

    private const GITEA_WORKFLOW = '.gitea/workflows/test.yml';

    public function test_running_php_is_8_4_or_newer(): void
    {
        $this->assertGreaterThanOrEqual(
            80400,
            PHP_VERSION_ID,
            '測試必須在 PHP 8.4 以上執行，目前為 '.PHP_VERSION
        );
    }

    public function test_composer_requires_php_caret_8_4(): void
    {
        $composer = json_decode($this->readProjectFile(self::COMPOSER_FILE), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('^8.4', $composer['require']['php'], self::COMPOSER_FILE.' 的 require.php 必須是 ^8.4');
    }

    public function test_real_files_declare_versions_that_can_be_extracted(): void
    {
        // 抽不到版本時兩邊都是 null 會被誤判為一致，所以先斷言每一處都抽得到
        foreach ($this->extractVersionsFromProjectFiles() as $file => $version) {
            $this->assertNotNull($version, "{$file} 抽不出 PHP 主次版本");
            $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $version, "{$file} 的版本格式不正確");
        }
    }

    public function test_dockerfile_and_both_ci_workflows_match_composer_php_version(): void
    {
        $versions = $this->extractVersionsFromProjectFiles();
        $composer = json_decode($this->readProjectFile(self::COMPOSER_FILE), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([], $this->findVersionMismatches($versions, $composer['require']['php']), '各檔案的 PHP 主次版本必須與 composer.json 一致');
    }

    public function test_dockerfile_still_on_php_8_2_is_reported_with_its_file_name(): void
    {
        $versions = $this->versionsWith(self::DOCKERFILE, $this->extractDockerfileVersion("FROM php:8.2-fpm AS app\n"));

        $messages = $this->findVersionMismatches($versions);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString(self::DOCKERFILE, $messages[0]);
    }

    public function test_github_workflow_still_on_php_8_2_is_reported_with_its_file_name(): void
    {
        $versions = $this->versionsWith(self::GITHUB_WORKFLOW, $this->extractGithubWorkflowVersion("        with:\n          php-version: '8.2'\n"));

        $messages = $this->findVersionMismatches($versions);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString(self::GITHUB_WORKFLOW, $messages[0]);
    }

    public function test_gitea_workflow_installing_php83_is_reported_with_its_file_name(): void
    {
        $versions = $this->versionsWith(self::GITEA_WORKFLOW, $this->extractGiteaWorkflowVersion("apk add --no-cache php83 php83-phar\n"));

        $messages = $this->findVersionMismatches($versions);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString(self::GITEA_WORKFLOW, $messages[0]);
    }

    public function test_gitea_workflow_with_only_one_extension_on_php83_is_reported(): void
    {
        $versions = $this->versionsWith(self::GITEA_WORKFLOW, $this->extractGiteaWorkflowVersion("apk add --no-cache php84 php84-phar php83-gd\nln -sf /usr/bin/php84 /usr/local/bin/php\n"));

        $messages = $this->findVersionMismatches($versions);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString(self::GITEA_WORKFLOW, $messages[0]);
        $this->assertStringContainsString('8.3', $messages[0]);
    }

    public function test_content_without_a_version_is_a_failure_not_a_pass(): void
    {
        $versions = $this->versionsWith(self::DOCKERFILE, $this->extractDockerfileVersion("FROM scratch\n"));

        $messages = $this->findVersionMismatches($versions);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString(self::DOCKERFILE, $messages[0]);
    }

    public function test_matching_versions_produce_no_failure(): void
    {
        $this->assertSame([], $this->findVersionMismatches($this->versionsWith(self::DOCKERFILE, '8.4')));
    }

    /**
     * @return array<string, string|null>
     */
    private function extractVersionsFromProjectFiles(): array
    {
        return [
            self::DOCKERFILE => $this->extractDockerfileVersion($this->readProjectFile(self::DOCKERFILE)),
            self::GITHUB_WORKFLOW => $this->extractGithubWorkflowVersion($this->readProjectFile(self::GITHUB_WORKFLOW)),
            self::GITEA_WORKFLOW => $this->extractGiteaWorkflowVersion($this->readProjectFile(self::GITEA_WORKFLOW)),
        ];
    }

    /**
     * 其餘檔案先視為與 composer 一致，只讓指定檔案帶入待測版本。
     *
     * @return array<string, string|null>
     */
    private function versionsWith(string $file, ?string $version): array
    {
        $versions = [
            self::DOCKERFILE => '8.4',
            self::GITHUB_WORKFLOW => '8.4',
            self::GITEA_WORKFLOW => '8.4',
        ];
        $versions[$file] = $version;

        return $versions;
    }

    /**
     * @param  array<string, string|null>  $versionsByFile
     * @return list<string>
     */
    private function findVersionMismatches(array $versionsByFile, string $composerPhpConstraint = '^8.4'): array
    {
        $expected = ltrim($composerPhpConstraint, '^~>=v');
        $messages = [];

        foreach ($versionsByFile as $file => $version) {
            if ($version === null) {
                $messages[] = "{$file} 抽不出 PHP 主次版本，無法確認與 composer.json（^{$expected}）一致";
            } elseif ($version !== $expected) {
                $messages[] = "{$file} 的 PHP 版本為 {$version}，與 composer.json 的 ^{$expected} 不一致";
            }
        }

        return $messages;
    }

    private function extractDockerfileVersion(string $content): ?string
    {
        return preg_match('/^FROM\s+php:(\d+\.\d+)\S*\s+AS\s+app\b/mi', $content, $matches) ? $matches[1] : null;
    }

    private function extractGithubWorkflowVersion(string $content): ?string
    {
        return preg_match('/php-version:\s*[\'"]?(\d+\.\d+)/', $content, $matches) ? $matches[1] : null;
    }

    // apk 會安裝多個 phpNN-* 套件，只看第一個會漏掉「主套件 8.4、某個擴充套件漂移成 8.3」；
    // 出現多種版本時回傳全部版本，讓比對判定為不一致並在訊息中列出
    private function extractGiteaWorkflowVersion(string $content): ?string
    {
        preg_match_all('/\bphp(\d)(\d{1,2})\b/', $content, $matches, PREG_SET_ORDER);
        $versions = array_values(array_unique(array_map(fn (array $match) => $match[1].'.'.$match[2], $matches)));

        return $versions === [] ? null : implode(', ', $versions);
    }

    private function readProjectFile(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2).'/'.$relativePath);
        $this->assertNotFalse($content, "{$relativePath} 讀取失敗");

        return $content;
    }
}
