<?php

namespace Artaskynet\Id\Jobs;

use Artaskynet\Id\ArtaidClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Отправляет в ID текущие значения изменённых полей локального пользователя.
 */
class PushUserToArtaid implements ShouldQueue
{
	use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

	public int $tries = 5;

	public bool $deleteWhenMissingModels = true;

	// null поддерживает задачи, поставленные в очередь до перехода на частичный PATCH.
	public ?array $fields = null;

	public function __construct(public Model $user, ?array $fields = null)
	{
		$this->afterCommit = true;
		$this->fields = $fields;
	}

	public function backoff(): array
	{
		return [10, 60, 300, 900];
	}

	public function middleware(): array
	{
		return [(new WithoutOverlapping($this->user->getKey()))->releaseAfter(30)->expireAfter(60)];
	}

	public function handle(ArtaidClient $client): void
	{
		$user = $this->user->fresh(['artaidAccount']);
		$artaidId = $user?->artaidId();
		if (! $artaidId) {
			return;
		}

		$payload = $user->artaidPayload();
		if ($this->fields !== null) {
			$payload = Arr::only($payload, $this->fields);
		}
		if ($payload === []) {
			return;
		}

		$response = $client->updateUser($artaidId, $payload);

		// 4xx: ID отклонил изменение (не та учётка, неверные данные). Повтор не поможет;
		// локальная копия выровняется при следующем входе.
		if ($response->clientError()) {
			Log::warning('ARTA SKYnet ID отклонил изменение пользователя.', [
				'artaid_id' => $artaidId,
				'status' => $response->status(),
				'errors' => $response->json('errors') ?? $response->json('message'),
			]);

			return;
		}

		$response->throw();
	}
}
