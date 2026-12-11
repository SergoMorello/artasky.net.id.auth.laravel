<?php

namespace Artaskynet\Id\Jobs;

use Artaskynet\Id\ArtaidClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Отправляет в ID текущие значения редактируемых полей локального пользователя.
 * Берутся значения на момент выполнения, поэтому несколько изменений подряд
 * дают в итоге последнее состояние, в каком бы порядке ни выполнились задачи.
 */
class PushUserToArtaid implements ShouldQueue
{
	use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

	public int $tries = 5;

	public bool $deleteWhenMissingModels = true;

	public function __construct(public Model $user)
	{
		$this->afterCommit = true;
	}

	public function backoff(): array
	{
		return [10, 60, 300, 900];
	}

	public function handle(ArtaidClient $client): void
	{
		$artaidId = $this->user->artaidId();
		if (! $artaidId) {
			return;
		}

		$response = $client->updateUser($artaidId, $this->user->artaidPayload());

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
