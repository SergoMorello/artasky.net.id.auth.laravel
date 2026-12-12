<?php

namespace Artaskynet\Id;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Запросы сервера сайта к ARTA SKYnet ID с сервисным ключом сайта.
 */
class ArtaidClient
{
	public function exchange(string $code): Response
	{
		return $this->request()->post('/api/v1/sso/exchange', ['code' => $code]);
	}

	/**
	 * Свежие данные пользователя, который входил на сайт: { user: { ...профиль, companies, access } }; 404 для остальных.
	 */
	public function user(string $artaidId): Response
	{
		return $this->request()->get('/api/v1/sso/users/'.rawurlencode($artaidId));
	}

	public function updateUser(string $artaidId, array $attributes): Response
	{
		return $this->request()->patch('/api/v1/sso/users/'.rawurlencode($artaidId), $attributes);
	}

	private function request(): PendingRequest
	{
		return Http::baseUrl(rtrim(config('artaid.url'), '/'))
			->withToken((string) config('artaid.service_key'))
			->acceptJson()
			->timeout(config('artaid.timeout', 10));
	}
}
