<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Models\ArtaidAccount;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Забирает из ID свежие данные связанных пользователей: профиль, компании и доступ. То же, что приносят
 * вход и уведомления ID; нужно после обновления пакета, когда у сайта появились новые поля (например, компании),
 * а пользователи давно не входили.
 */
class ArtaidRefreshCommand extends Command
{
	protected $signature = 'artaid:refresh {--user=* : ID локальных пользователей; без него — все, кто связан с ID}';

	protected $description = 'Обновляет данные пользователей из ARTA SKYnet ID: профиль, компании и доступ';

	/** Дольше этого не ждём, когда ID просит подождать (429). */
	private const MAX_WAIT = 60;

	public function handle(ArtaidClient $client, ArtaidUserSync $sync): int
	{
		$updated = 0;
		$failed = 0;

		ArtaidAccount::query()
			->when($this->option('user'), fn ($query, array $ids) => $query->whereIn('user_id', $ids))
			->chunkById(100, function ($accounts) use ($client, $sync, &$updated, &$failed) {
				foreach ($accounts as $account) {
					$error = $this->refresh($client, $sync, $account);
					if ($error === null) {
						$updated++;
					} else {
						$failed++;
						$this->warn("Пользователь {$account->user_id} ({$account->artaid_id}): {$error}");
					}
				}
			});

		$this->info("Обновлено: {$updated}, не удалось: {$failed}.");

		return $failed ? self::FAILURE : self::SUCCESS;
	}

	/**
	 * @return string|null почему не удалось или null
	 */
	private function refresh(ArtaidClient $client, ArtaidUserSync $sync, ArtaidAccount $account): ?string
	{
		try {
			$response = $this->fetch($client, $account->artaid_id);
		} catch (ConnectionException $exception) {
			return 'ID недоступен: '.$exception->getMessage();
		}

		if ($response->notFound()) {
			return 'ID не знает этого пользователя на сайте';
		}
		$remote = $response->json('user');
		if ($response->failed() || ! ArtaidUserSync::valid($remote)) {
			return "ID ответил {$response->status()}";
		}

		try {
			$sync->update($remote, ArtaidUserSync::denial($remote['access'] ?? null));
		} catch (ConflictHttpException $exception) {
			return $exception->getMessage();
		}

		return null;
	}

	/**
	 * Запрос к ID; на 429 ждёт, сколько ID попросил, и пробует ещё раз.
	 */
	private function fetch(ArtaidClient $client, string $artaidId): Response
	{
		$response = $client->user($artaidId);

		if ($response->status() === 429) {
			sleep(min(self::MAX_WAIT, max(1, (int) $response->header('Retry-After'))));
			$response = $client->user($artaidId);
		}

		return $response;
	}
}
