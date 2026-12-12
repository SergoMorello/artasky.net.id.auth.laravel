<?php

namespace Artaskynet\Id;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ArtaidServiceProvider extends ServiceProvider
{
	public function register(): void
	{
		$this->mergeConfigFrom(__DIR__.'/../config/artaid.php', 'artaid');
	}

	public function boot(): void
	{
		$this->loadMigrationsFrom(__DIR__.'/../database/migrations');

		if ($this->app->runningInConsole()) {
			$this->commands([ArtaidRefreshCommand::class]);

			// php artisan vendor:publish --tag=artaid-config
			$this->publishes([
				__DIR__.'/../config/artaid.php' => config_path('artaid.php'),
			], ['artaid', 'artaid-config']);

			// php artisan vendor:publish --tag=artaid-migrations
			$this->publishes([
				__DIR__.'/../database/migrations' => database_path('migrations'),
			], ['artaid', 'artaid-migrations']);
		}

		Route::middleware(config('artaid.middleware', []))
			->post(config('artaid.route', '/auth'), [Artaid::class, 'auth'])
			->name('artaid.auth');

		// Служебные уведомления ID. Без web: запрос приходит от сервера ID и проверяется подписью, а не CSRF.
		if ($webhook = config('artaid.webhook.route')) {
			Route::middleware(config('artaid.webhook.middleware', []))
				->post($webhook, ArtaidWebhook::class)
				->name('artaid.webhook');
		}
	}
}
