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

	/**
	 * Компания, которую пользователь добавил на сайте: { company, user: { ...профиль, companies, access } }.
	 * ID создаёт её на проверку; 422 — ошибки в данных, 404 — пользователь не входил на сайт, 403 — доступ закрыт.
	 */
	public function createCompany(string $artaidId, array $attributes): Response
	{
		return $this->request()->post('/api/v1/sso/users/'.rawurlencode($artaidId).'/companies', $attributes);
	}

	/**
	 * Реквизиты организации или ИП по ИНН: { company: { legal_form, name, inn, kpp, ogrn, legal_address, active } }.
	 * 404 — не найдена, 503 — поиск в ID не настроен или провайдеры не ответили, 422 — неверный ИНН.
	 */
	public function lookupCompany(string $inn): Response
	{
		return $this->request()->get('/api/v1/sso/companies/lookup', ['inn' => $inn]);
	}

	private function request(): PendingRequest
	{
		return Http::baseUrl(rtrim(config('artaid.url'), '/'))
			->withToken((string) config('artaid.service_key'))
			->acceptJson()
			->timeout(config('artaid.timeout', 10));
	}
}
