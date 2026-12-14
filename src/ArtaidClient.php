<?php

namespace Artaskynet\Id;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * Запросы сервера сайта к ARTA SKYnet ID с сервисным ключом сайта. Ключ сайта подтверждает вход и читает данные;
 * менять пользователя ID позволяет только вместе с ключом самого пользователя ($session), который хранит виджет.
 */
class ArtaidClient
{
	/** Заголовок, в котором ID ждёт ключ пользователя. */
	public const SESSION_HEADER = 'X-Artaid-Session';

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

	/**
	 * Правка профиля: { user }. 403 с reason: session — ключ пользователя не подошёл, 422 — неверные данные.
	 */
	public function updateUser(string $artaidId, array $attributes, string $session): Response
	{
		return $this->request($session)->patch('/api/v1/sso/users/'.rawurlencode($artaidId), $attributes);
	}

	/**
	 * Компания, которую пользователь добавил на сайте: { company, user: { ...профиль, companies, access } }.
	 * ID создаёт её на проверку; 422 — ошибки в данных, 404 — пользователь не входил на сайт, 403 — нет ключа или доступа.
	 */
	public function createCompany(string $artaidId, array $attributes, string $session): Response
	{
		return $this->request($session)->post('/api/v1/sso/users/'.rawurlencode($artaidId).'/companies', $attributes);
	}

	/**
	 * Новая аватарка пользователя: { user: { ...профиль } }. 422 — не та картинка, 403 — нет ключа или доступа.
	 */
	public function uploadAvatar(string $artaidId, UploadedFile $avatar, string $session): Response
	{
		return $this->request($session)
			->attach('avatar', $avatar->get(), $avatar->getClientOriginalName() ?: 'avatar', ['Content-Type' => $avatar->getMimeType()])
			->post('/api/v1/sso/users/'.rawurlencode($artaidId).'/avatar');
	}

	/**
	 * Выход на сайте: ключ пользователя гаснет в ID.
	 */
	public function closeSession(string $session): Response
	{
		return $this->request($session)->delete('/api/v1/sso/session');
	}

	/**
	 * Реквизиты организации или ИП по ИНН: { company: { legal_form, name, inn, kpp, ogrn, legal_address, active } }.
	 * 404 — не найдена, 503 — поиск в ID не настроен или провайдеры не ответили, 422 — неверный ИНН.
	 */
	public function lookupCompany(string $inn): Response
	{
		return $this->request()->get('/api/v1/sso/companies/lookup', ['inn' => $inn]);
	}

	private function request(?string $session = null): PendingRequest
	{
		$request = Http::baseUrl(rtrim(config('artaid.url'), '/'))
			->withToken((string) config('artaid.service_key'))
			->acceptJson()
			->timeout(config('artaid.timeout', 10));

		return $session === null ? $request : $request->withHeaders([self::SESSION_HEADER => $session]);
	}
}
