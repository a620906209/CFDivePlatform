#!/usr/bin/env bash
# 在一次性的 MySQL 8.0 容器上驗證 migration。
# 使用獨立的容器與網路、資料放在 tmpfs，結束即刪除；不讀 .env 的 DB 設定、不連開發或正式資料庫。
#
# 用法：bash docker/check-migrations.sh [N] [--seed]
#   N       本次新增的 migration 數量（rollback 步數），預設 1
#   --seed  先退回到本次變更之前的 schema，以 DemoSeeder 塞入資料，再執行新的 migration；
#           用來抓空表上必定成功、有資料才失敗的問題（DemoSeeder 依賴本次新 schema 時無法使用）
#
# 流程：
#   不加 --seed：migrate → rollback N → migrate
#   加 --seed  ：migrate → rollback N → db:seed DemoSeeder → migrate → rollback N → migrate
set -euo pipefail
export MSYS_NO_PATHCONV=1

STEPS=1
SEED=0
for arg in "$@"; do
    case "$arg" in
        --seed) SEED=1 ;;
        *) STEPS="$arg" ;;
    esac
done

NAME=cfdive-migrate-check
# Git Bash 的 pwd 是 /c/... 形式，Docker Desktop 需要 C:/... 形式，因此優先用 pwd -W
PROJECT_DIR="$(cd "$(dirname "$0")/.." && (pwd -W 2>/dev/null || pwd))"

cleanup() {
    docker stop "$NAME-mysql" >/dev/null 2>&1 || true
    docker network rm "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT
cleanup

docker network create "$NAME" >/dev/null
docker run -d --rm --name "$NAME-mysql" --network "$NAME" --tmpfs /var/lib/mysql \
    -e MYSQL_ROOT_PASSWORD=migrate-check -e MYSQL_DATABASE=migrate_check mysql:8.0 >/dev/null

until docker exec "$NAME-mysql" mysql -uroot -pmigrate-check -e "SELECT 1" migrate_check >/dev/null 2>&1; do
    sleep 2
done

SEED_STEPS=""
if [ "$SEED" = 1 ]; then
    SEED_STEPS="php artisan db:seed --class=DemoSeeder --force
        php artisan migrate --force
        php artisan migrate:rollback --step=$STEPS --force"
fi

# 以真實環境變數覆蓋 DB_* 與外部服務設定（Laravel 不會用 .env 蓋掉既有環境變數），
# 確保只連到這個一次性資料庫，seeder 也不會碰到 Redis、郵件或廣播
docker run --rm --entrypoint "" --network "$NAME" \
    -e DB_CONNECTION=mysql -e DB_HOST="$NAME-mysql" -e DB_PORT=3306 \
    -e DB_DATABASE=migrate_check -e DB_USERNAME=root -e DB_PASSWORD=migrate-check \
    -e CACHE_STORE=array -e QUEUE_CONNECTION=sync -e SESSION_DRIVER=array \
    -e BROADCAST_CONNECTION=log -e MAIL_MAILER=log -e FILESYSTEM_DISK=local \
    -v "$PROJECT_DIR:/var/www" -v cfdive-vendor:/var/www/vendor -w /var/www cfdive-test-gd \
    sh -c "set -e
        test \"\$(php artisan tinker --execute='echo DB::connection()->getDatabaseName();')\" = migrate_check
        php artisan migrate --force
        php artisan migrate:rollback --step=$STEPS --force
        $SEED_STEPS
        php artisan migrate --force"

if [ "$SEED" = 1 ]; then
    echo "✅ 在 DemoSeeder 資料上執行最近 $STEPS 個 migration、rollback、再 migrate 全部成功（MySQL 8.0）"
else
    echo "✅ migrate → rollback --step=$STEPS → migrate 全部成功（MySQL 8.0，空資料庫）"
fi
