<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use L5Swagger\GeneratorFactory;
use OpenApi\Analysers\AttributeAnnotationFactory;
use OpenApi\Analysers\DocBlockAnnotationFactory;
use OpenApi\Analysers\ReflectionAnalyser;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerSwaggerDocBlockAnalyser();

        // N+1 在測試與本機開發直接拋例外；正式環境不開啟，避免把效能問題變成 500
        Model::preventLazyLoading(! $this->app->isProduction());
    }

    // l5-swagger 11 預設只讀 PHP attribute，但 app/Docs 仍是 docblock 註解（upgrade-php84-laravel13 design 決定本次不遷移）。
    // analyser 是物件：寫進 config 檔或在 boot 時直接設定，都會讓 config:cache 失敗，
    // 所以延後到 GeneratorFactory 被取用（產生文件）時才注入。
    private function registerSwaggerDocBlockAnalyser(): void
    {
        $this->app->resolving(GeneratorFactory::class, function () {
            config(['l5-swagger.defaults.scanOptions.analyser' => new ReflectionAnalyser([
                new DocBlockAnnotationFactory,
                new AttributeAnnotationFactory,
            ])]);
        });
    }
}
