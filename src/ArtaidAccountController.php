<?php

namespace Artaskynet\Id;

use Artaskynet\Id\Models\ArtaidCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Профиль и компании вошедшего пользователя для виджета ID на сайте. Виджет ходит сюда,
 * а сервер сайта — в ID с сервисным ключом: ключ не покидает сервер.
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

		$nameColumn = config('artaid.attributes.name');
		foreach ($data as $field => $value) {
			$value = is_string($value) ? trim($value) : $value;
			$user->setAttribute($field === 'name' && $nameColumn ? $nameColumn : $field, $value === '' ? null : $value);
		}
		$user->save();

		return response()->json($this->account($user->fresh() ?? $user));
	}

	public function storeCompany(Request $request): JsonResponse
	{
		$user = $this->user($request);
		$rules = array_fill_keys(ArtaidCompany::DETAILS, ['nullable', 'string', 'max:255']);
		$rules['name'] = ['required', 'string', 'max:255'];
		$rules['legal_address'] = ['nullable', 'string', 'max:1000'];
		$data = $request->validate($rules, ['name.required' => 'Введите название компании.']);

		$company = $user->createArtaidCompany(array_filter($data, fn ($value) => $value !== null && $value !== ''));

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

	/** Пользователь, связанный с ID; чисто локальной учётке профиль ID не принадлежит. */
	private function user(Request $request): Model
	{
		$user = $request->user();
		abort_unless($user && method_exists($user, 'artaidId'), 401);
		abort_unless($user->artaidId(), 409, 'Учётная запись не связана с ARTA SKYnet ID. Выйдите и войдите снова.');

		return $user;
	}

	private function account(Model $user): array
	{
		$user->loadMissing('artaidAccount.companies');
		$emailColumn = config('artaid.attributes.email', 'email');
		$nameColumn = config('artaid.attributes.name', 'name');

		return [
			'user' => [
				'name' => $nameColumn ? $user->getAttribute($nameColumn) : $user->artaidAccount->name,
				'last_name' => $user->artaidAccount->surname,
				'middle_name' => $user->artaidAccount->patronymic,
				'phone' => $user->artaidAccount->phone,
				'email' => $emailColumn ? $user->getAttribute($emailColumn) : null,
				'avatar' => $user->artaidAccount->avatar,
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
