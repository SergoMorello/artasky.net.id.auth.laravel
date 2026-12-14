<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Models\ArtaidCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * Профиль и компании вошедшего пользователя для виджета ID на сайте. Виджет ходит сюда, а сервер сайта —
 * в ID с сервисным ключом. Менять пользователя ID позволяет только вместе с ключом самого пользователя:
 * его хранит виджет и присылает в заголовке X-Artaid-Session, а сайт передаёт дальше, не сохраняя.
 */
class ArtaidAccountController extends Controller
{
	public const PROFILE_FIELDS = ['name', 'last_name', 'middle_name', 'phone'];

	public function show(Request $request): JsonResponse
	{
		return response()->json($this->account($this->user($request)));
	}

	public function update(Request $request): JsonResponse
	{
		$user = $this->user($request);
		$session = $this->session($request);
		$editable = array_values(array_intersect(self::PROFILE_FIELDS, config('artaid.editable', [])));
		$rules = [
			'name' => ['required', 'string', 'max:255'],
			'last_name' => ['nullable', 'string', 'max:255'],
			'middle_name' => ['nullable', 'string', 'max:255'],
			'phone' => ['nullable', 'string', 'max:64', 'regex:/^\+?[\d\s()\-]{5,}$/'],
		];
		$data = $request->validate(array_intersect_key($rules, array_flip($editable)), [
			'name.required' => 'Введите имя.',
			'phone.regex' => 'Проверьте номер телефона.',
		]);
		$data = array_map(fn ($value) => is_string($value) && trim($value) !== '' ? trim($value) : null, $data);

		$user->updateArtaidProfile($data, $session);

		return response()->json($this->account($user->fresh() ?? $user));
	}

	/**
	 * Новая аватарка: картинка уходит в ID, в ответе — профиль со ссылкой на неё.
	 * Правила те же, что в ID, чтобы ошибку увидеть до отправки.
	 */
	public function updateAvatar(Request $request): JsonResponse
	{
		$user = $this->user($request);
		$session = $this->session($request);
		$avatar = $request->validate([
			'avatar' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:2048', 'dimensions:max_width=2400,max_height=2400'],
		], [
			'avatar.required' => 'Выберите изображение.',
			'avatar.image' => 'Загрузите изображение в формате JPEG, PNG или WebP.',
			'avatar.mimes' => 'Загрузите изображение в формате JPEG, PNG или WebP.',
			'avatar.max' => 'Изображение должно быть не больше 2 МБ.',
			'avatar.dimensions' => 'Изображение должно быть не больше 2400 × 2400 пикселей.',
		])['avatar'];

		$user->updateArtaidAvatar($avatar, $session);

		return response()->json($this->account($user->fresh() ?? $user));
	}

	public function storeCompany(Request $request): JsonResponse
	{
		$user = $this->user($request);
		$session = $this->session($request);
		$rules = array_fill_keys(ArtaidCompany::DETAILS, ['nullable', 'string', 'max:255']);
		$rules['name'] = ['required', 'string', 'max:255'];
		$rules['legal_address'] = ['nullable', 'string', 'max:1000'];
		$data = $request->validate($rules, ['name.required' => 'Введите название компании.']);

		$company = $user->createArtaidCompany(array_filter($data, fn ($value) => $value !== null && $value !== ''), $session);

		return response()->json([
			'company' => $this->company($company),
			...$this->account($user->fresh() ?? $user),
		], 201);
	}

	public function lookup(Request $request, ArtaidClient $client): JsonResponse
	{
		$this->user($request);
		$inn = $request->validate(['inn' => ['required', 'string', 'regex:/^(\d{10}|\d{12})$/']], [
			'inn.required' => 'Введите ИНН.',
			'inn.regex' => 'ИНН состоит из 10 цифр у организации или 12 у ИП.',
		])['inn'];

		try {
			$response = $client->lookupCompany($inn);
		} catch (ConnectionException $exception) {
			report($exception);

			return response()->json(['message' => 'ARTA SKYnet ID не отвечает. Заполните реквизиты вручную.'], 503);
		}

		$company = $response->json('company');
		if ($response->ok() && is_array($company)) {
			return response()->json(['company' => array_intersect_key($company, array_flip([
				'legal_form', 'name', 'inn', 'kpp', 'ogrn', 'legal_address', 'active',
			]))]);
		}
		if ($response->status() === 404) {
			return response()->json(['message' => 'Организация с таким ИНН не найдена. Проверьте номер или заполните реквизиты вручную.'], 404);
		}

		return response()->json(['message' => 'Поиск по ИНН сейчас недоступен. Заполните реквизиты вручную.'], 503);
	}

	/**
	 * Выход на сайте (ArtaId.logout()): ключ пользователя гаснет и в ID. Ответ 204 и без ключа,
	 * и когда ID недоступен: браузер ключ уже стёр, а в ID он истечёт сам.
	 */
	public function closeSession(Request $request, ArtaidClient $client): Response
	{
		$session = $request->header(ArtaidClient::SESSION_HEADER);
		if (is_string($session) && $session !== '') {
			try {
				$client->closeSession($session);
			} catch (ConnectionException $exception) {
				report($exception);
			}
		}

		return response()->noContent();
	}

	/** Пользователь, связанный с ID; чисто локальной учётке профиль ID не принадлежит. */
	private function user(Request $request): Model
	{
		$user = $request->user();
		abort_unless($user && method_exists($user, 'artaidId'), 401);
		abort_unless($user->artaidId(), 409, 'Учётная запись не связана с ARTA SKYnet ID. Выйдите и войдите снова.');

		return $user;
	}

	/**
	 * Ключ пользователя из виджета. Без него ID правку не примет: виджет сразу спросит пароль.
	 */
	private function session(Request $request): string
	{
		$session = $request->header(ArtaidClient::SESSION_HEADER);
		if (! is_string($session) || $session === '') {
			throw new ArtaidSessionRequired();
		}

		return $session;
	}

	private function account(Model $user): array
	{
		$user->loadMissing('artaidAccount.companies');
		$emailColumn = config('artaid.attributes.email', 'email');
		$nameColumn = config('artaid.attributes.name', 'name');

		return [
			'user' => [
				// UUID в ID: виджет просит новый ключ именно для этого аккаунта.
				'id' => $user->artaidAccount->artaid_id,
				'name' => $nameColumn ? $user->getAttribute($nameColumn) : $user->artaidAccount->name,
				'last_name' => $user->artaidAccount->surname,
				'middle_name' => $user->artaidAccount->patronymic,
				'phone' => $user->artaidAccount->phone,
				// Формат телефона в виджете: RU, US или null — международный ввод.
				'region' => $user->artaidAccount->region,
				'email' => $emailColumn ? $user->getAttribute($emailColumn) : null,
				'avatar' => $user->artaidAccount->avatar,
				'avatar_thumbhash' => $user->artaidAccount->avatar_thumbhash,
			],
			'editable' => array_values(array_intersect(self::PROFILE_FIELDS, config('artaid.editable', []))),
			'companies' => $user->artaidAccount->companies
				->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
				->map(fn (ArtaidCompany $company) => [...$this->company($company), 'role' => $company->pivot->role])
				->values()->all(),
		];
	}

	private function company(ArtaidCompany $company): array
	{
		return $company->only(['id', 'name', 'legal_form', 'inn', 'kpp', 'status', 'rejection_reason']);
	}
}
