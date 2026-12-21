<?php

namespace Tests\Feature;

use OpenApi\Generator;
use Tests\TestCase;

/**
 * Swagger 文件契約（swagger-auth-supplement 規格）。
 *
 * 在記憶體中以與 l5-swagger 相同的掃描路徑產生 OpenAPI，不寫入 storage/api-docs。
 * 文件是前端與外部整合者的唯一契約，欄位或說明寫錯時要能被測試擋下。
 */
class SwaggerDocTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $spec = null;

    /** @return array<string, mixed> */
    private function spec(): array
    {
        if (self::$spec === null) {
            // 與 l5-swagger 產生文件時相同：註解內引用的常數必須先定義
            foreach (config('l5-swagger.defaults.constants', []) as $name => $value) {
                defined($name) || define($name, $value);
            }
            $paths = config('l5-swagger.documentations.default.paths.annotations');
            $openApi = (new Generator)->generate($paths);
            $this->assertNotNull($openApi);
            self::$spec = json_decode($openApi->toJson(), true, 512, JSON_THROW_ON_ERROR);
        }

        return self::$spec;
    }

    /** @return array<string, mixed> */
    private function operation(string $path, string $method): array
    {
        $operation = $this->spec()['paths'][$path][$method] ?? null;
        $this->assertIsArray($operation, "文件缺少 {$method} {$path}");

        return $operation;
    }

    /** @return array<string, mixed> */
    private function jsonSchema(array $response): array
    {
        return $response['content']['application/json']['schema'];
    }

    public function test_google_callback_documents_all_error_codes(): void
    {
        $response = $this->operation('/auth/google/callback', 'get')['responses']['302'];

        foreach (['oauth_failed', 'oauth_email_exists', 'oauth_email_unverified', 'account_disabled'] as $code) {
            $this->assertStringContainsString($code, $response['description'], "callback 的 302 說明缺少 {$code}");
        }
        $this->assertStringContainsString('#code=', $response['description']);
        $this->assertStringContainsString('/login?error=', $response['description']);
    }

    public function test_google_redirect_contract(): void
    {
        $operation = $this->operation('/auth/google/redirect', 'get');

        $nonce = collect($operation['parameters'])->firstWhere('name', 'nonce');
        $this->assertNotNull($nonce);
        $this->assertSame('query', $nonce['in']);
        $this->assertTrue($nonce['required']);
        $this->assertSame('^[0-9a-f]{64}$', $nonce['schema']['pattern']);

        $this->assertArrayHasKey('302', $operation['responses']);
        $this->assertStringContainsString('oauth_failed', $operation['responses']['302']['description']);
        $this->assertStringContainsString('瀏覽器直接導航', $operation['description']);
        $this->assertStringContainsString('不是 XHR', $operation['description']);
    }

    public function test_google_exchange_contract(): void
    {
        $operation = $this->operation('/auth/google/exchange', 'post');

        $body = $operation['requestBody'];
        $this->assertEqualsCanonicalizing(['code', 'nonce'], $body['content']['application/json']['schema']['required']);
        // 不需要登入
        $this->assertEmpty($operation['security'] ?? []);

        $responses = $operation['responses'];

        $ok = $this->jsonSchema($responses['200'])['properties'];
        $this->assertSame('boolean', $ok['status']['type']);
        $this->assertSame('string', $ok['data']['properties']['token']['type']);

        $unauthorized = $this->jsonSchema($responses['401'])['properties'];
        $this->assertSame('boolean', $unauthorized['status']['type']);
        $this->assertSame('登入代碼無效或已過期', $unauthorized['message']['example']);
        $this->assertStringContainsString('已停用', $responses['401']['description']);

        $invalid = $this->jsonSchema($responses['422'])['properties'];
        foreach (['status', 'message', 'errors'] as $field) {
            $this->assertArrayHasKey($field, $invalid);
        }

        $this->assertArrayHasKey('429', $responses);
        $this->assertStringContainsString('頻率限制', $responses['429']['description']);
    }

    public function test_change_password_is_documented_for_all_three_roles(): void
    {
        foreach (['member', 'provider', 'admin'] as $role) {
            $operation = $this->operation("/{$role}/change-password", 'put');

            $this->assertContains(['bearerAuth' => []], $operation['security'], "{$role} change-password 需要 bearerAuth");
            $this->assertEqualsCanonicalizing(
                ['current_password', 'password', 'password_confirmation'],
                $operation['requestBody']['content']['application/json']['schema']['required'],
                "{$role} change-password 的必填欄位"
            );
            $this->assertArrayHasKey('422', $operation['responses'], "{$role} change-password 缺少 422");
        }
    }
}
