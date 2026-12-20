# runtime-platform Specification

## Purpose

定義應用程式的 PHP 執行環境版本，並要求正式環境 image、CI 測試環境與 Composer 相依宣告使用一致的 PHP 版本，確保 CI 綠燈能代表正式環境的行為。

## Requirements

### Requirement: 應用程式執行於 PHP 8.4

應用程式 SHALL 在 PHP 8.4 上執行與測試；Composer 的 PHP 版本限制 MUST 為 `^8.4`，不允許安裝在低於 8.4 的環境。

#### Scenario: 測試執行環境為 PHP 8.4 以上

- **WHEN** 在 CI 或正式 image 的環境中執行測試套件
- **THEN** 執行中的 PHP 版本為 8.4 以上，測試全數通過

#### Scenario: Composer 拒絕低於 8.4 的環境

- **WHEN** 讀取 `composer.json` 的 `require.php`
- **THEN** 值為 `^8.4`

### Requirement: 正式 image 與 CI 的 PHP 主次版本一致

正式環境 image 的 PHP base image、GitHub CI 與 Gitea CI 安裝的 PHP，其主次版本（major.minor）MUST 與 `composer.json` 宣告的版本一致；任一處不一致時，測試套件 MUST 失敗。

#### Scenario: 三處版本一致時通過

- **WHEN** `Dockerfile` 的 app stage 為 `php:8.4-fpm`、`.github/workflows/test.yml` 的 `php-version` 為 `8.4`、`.gitea/workflows/test.yml` 安裝 `php84`
- **THEN** 一致性測試通過

#### Scenario: 任一處版本漂移時失敗

- **WHEN** 上述任一處的 PHP 版本與 `composer.json` 的 `^8.4` 不同（例如 `Dockerfile` 被改回 `php:8.2-fpm`）
- **THEN** 一致性測試失敗，並在訊息中指出是哪個檔案不一致
